<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).

namespace FenaCommerceGateway;

use Fena\PaymentSDK\Connection;
use Fena\PaymentSDK\DeliveryAddress;
use Fena\PaymentSDK\Error;
use Fena\PaymentSDK\Item;
use Fena\PaymentSDK\Payment;
use Fena\PaymentSDK\User;

/**
 * Creates the Fena payment for a WooCommerce order.
 *
 * EU Banks Update: passes presentment currency + currency-specific bank account id.
 * TEMP: card / checkout methods are rejected — only Pay by Bank is processed.
 */
class PaymentProcess
{
    /**
     * @param int    $order_id
     * @param string $terminal_id
     * @param string $terminal_secret
     * @param string $bankAccount   Resolved beneficiary account id for this order's currency
     * @param string $selected_method
     * @param string $currency      Presentment currency (e.g. GBP / EUR)
     */
    public static function process($order_id, $terminal_id, $terminal_secret, $bankAccount, $selected_method = 'bank', $currency = 'GBP')
    {
        $order  = wc_get_order($order_id);
        $logger = FenaLogger::getInstance();
        $currency = strtoupper(trim((string) $currency));
        if ($currency === '') {
            $currency = 'GBP';
        }

        // EU Banks Update — TEMP: card provider unavailable — only Pay by Bank is processed.
        if (in_array($selected_method, ['card', 'checkout'], true)) {
            $logger->warning('Card/checkout blocked in PaymentProcess', [
                'order_id' => $order_id,
                'method'   => $selected_method,
            ]);
            return [
                'result'   => 'failure',
                'messages' => esc_html__('Unavailable — please use Pay by Bank.', 'fena-ecommerce-toolkit'),
            ];
        }

        // Normalize amount to 2 decimals (SDK requires two decimals)
        $amount_raw = (string) $order->get_total();
        $amount     = number_format((float) $amount_raw, 2, '.', '');

        $previousUrl = $order->get_meta('_fena_payment_url');

        $logger->debug('PaymentProcess started', [
            'order_id'        => $order_id,
            'method'          => $selected_method,
            'currency'        => $currency,
            'bank_account'    => $bankAccount,
            'status'          => $order->get_status(),
            'has_previousUrl' => !empty($previousUrl) ? 'yes' : 'no',
        ]);

        if ($bankAccount === '' || $bankAccount === null) {
            $logger->error('No receiver bank configured for order currency', [
                'order_id' => $order_id,
                'currency' => $currency,
            ]);
            return [
                'result'   => 'failure',
                'messages' => sprintf(
                    /* translators: %s currency code */
                    esc_html__('Pay by bank is not available for %s — no receiver bank is configured for this currency.', 'fena-ecommerce-toolkit'),
                    esc_html($currency)
                ),
            ];
        }

        if (!empty($previousUrl) && $selected_method === 'bank') {
            $storedCurrency = strtoupper((string) $order->get_meta('_fena_payment_currency'));
            if ($storedCurrency === '' || $storedCurrency === $currency) {
                $logger->info('Reusing existing payment URL for bank retry', [
                    'order_id' => $order_id,
                ]);

                return [
                    'result'   => 'success',
                    'redirect' => $previousUrl,
                ];
            }
        }

        if (function_exists('wc_seq_order_number_pro')) {
            $order_number = wc_seq_order_number_pro()->find_order_by_order_number($order_id);
        } elseif (method_exists($order, 'get_order_number')) {
            $order_number = $order->get_order_number();
        } else {
            $order_number = $order_id;
        }

        $connection = Connection::createConnection($terminal_id, $terminal_secret);

        if ($connection instanceof Error) {
            $logger->error('Invalid Fena credentials', ['order_id' => $order_id]);
            return [
                'result'   => 'failure',
                'messages' => esc_html__('Invalid Fena credentials.', 'fena-ecommerce-toolkit'),
            ];
        }

        if ((float) $amount < 0.01) {
            $logger->error('Order amount too low', [
                'order_id' => $order_id,
                'amount'   => $amount,
            ]);
            return [
                'result'   => 'failure',
                'messages' => esc_html__('Total amount must be greater than 0.01.', 'fena-ecommerce-toolkit'),
            ];
        }

        $checkoutUrl = $order->get_checkout_order_received_url();

        // SDK requires reference <= 12 chars.
        $reference = (string) $order_number;
        if (strlen($reference) > 12) {
            $reference = substr($reference, -12);
        }

        try {
            $payment = Payment::createPayment(
                $connection,
                $amount,
                $reference,
                (string) $bankAccount,
                $checkoutUrl
            );
        } catch (\Throwable $e) {
            $logger->error('Exception creating payment', [
                'order_id'  => $order_id,
                'error'     => $e->getMessage(),
                'reference' => $reference,
            ]);
            return [
                'result'   => 'failure',
                'messages' => esc_html__('Error creating payment.', 'fena-ecommerce-toolkit'),
            ];
        }

        if ($payment instanceof Error) {
            $error_msg = method_exists($payment, 'getMessage') ? $payment->getMessage() : 'Unknown error';
            $logger->error('Payment creation returned error', [
                'order_id'  => $order_id,
                'error'     => $error_msg,
                'reference' => $reference,
            ]);
            return [
                'result'   => 'failure',
                'messages' => esc_html__('Error connecting to payment service.', 'fena-ecommerce-toolkit'),
            ];
        }

        // Customer hotfix (BBL): old vendor SDKs may lack these methods — never fatal.
        if (method_exists($payment, 'setCurrency')) {
            $payment->setCurrency($currency);
        } else {
            $logger->warning('Payment SDK missing setCurrency(); continuing with SDK default currency', [
                'order_id' => $order_id,
                'currency' => $currency,
            ]);
        }
        if (method_exists($payment, 'setPaymentType')) {
            $payment->setPaymentType($selected_method);
        } else {
            $logger->warning('Payment SDK missing setPaymentType(); continuing as bank/default', [
                'order_id' => $order_id,
                'method'   => $selected_method,
            ]);
        }
        // TEMP: card/checkout disabled while card provider is unavailable.
        /*
        if (in_array($selected_method, ['card', 'checkout'], true)) {
            if (method_exists($payment, 'setDueDate')) {
                $payment->setDueDate((new \DateTime('+1 day'))->format('Y-m-d\TH:i:s\Z'));
            }
        }
        */

        $user = User::createUser(
            $order->get_billing_email(),
            $order->get_billing_first_name(),
            $order->get_billing_last_name(),
            $order->get_billing_phone()
        );

        if ($user instanceof Error) {
            $logger->error('Unable to create user for payment', [
                'order_id' => $order_id,
                'email'    => $order->get_billing_email(),
            ]);
            return [
                'result'   => 'failure',
                'messages' => esc_html__('Unable to set customer info.', 'fena-ecommerce-toolkit'),
            ];
        }

        $payment->setUser($user);

        foreach ($order->get_items() as $line_item) {
            $item = Item::createItem(
                $line_item->get_name(),
                $line_item->get_quantity()
            );
            if ($item instanceof Item) {
                $payment->addItem($item);
            }
        }

        $shippingCountry = $order->get_shipping_country() ?: $order->get_billing_country();
        $shippingCountry = ($shippingCountry === 'GB' || strlen($shippingCountry) !== 2) ? 'UK' : $shippingCountry;

        $deliveryAddress = DeliveryAddress::createDeliveryAddress(
            $order->get_shipping_address_1() ?: $order->get_billing_address_1(),
            $order->get_shipping_address_2() ?: $order->get_billing_address_2(),
            $order->get_shipping_postcode() ?: $order->get_billing_postcode(),
            $order->get_shipping_city() ?: $order->get_billing_city(),
            $shippingCountry
        );

        if ($deliveryAddress instanceof DeliveryAddress) {
            $payment->setDeliveryAddress($deliveryAddress);
        }

        try {
            $logger->debug('Calling Fena API to process payment', [
                'order_id'  => $order_id,
                'method'    => $selected_method,
                'reference' => $reference,
                'amount'    => $amount,
                'currency'  => $currency,
            ]);
            $url = $payment->process();
        } catch (\Throwable $e) {
            $logger->error('Payment process() call failed', [
                'order_id' => $order_id,
                'error'    => $e->getMessage(),
                'method'   => $selected_method,
            ]);
            return [
                'result'   => 'failure',
                'messages' => esc_html__('Payment processing failed.', 'fena-ecommerce-toolkit'),
            ];
        }

        if ($url instanceof Error) {
            $error_msg = method_exists($url, 'getMessage') ? $url->getMessage() : 'Unknown error';
            $logger->error('Fena create-and-process rejected or currency assert failed', [
                'order_id'  => $order_id,
                'error'     => $error_msg,
                'currency'  => $currency,
                'reference' => $reference,
            ]);

            $customer_message = esc_html__('Unable to start payment. Please try again or contact the store.', 'fena-ecommerce-toolkit');
            if (stripos($error_msg, 'currency') !== false || stripos($error_msg, 'EU not') !== false) {
                $customer_message = esc_html__('Pay by bank is not available for this currency in the current environment.', 'fena-ecommerce-toolkit');
            }

            return [
                'result'   => 'failure',
                'messages' => $customer_message,
            ];
        }

        if (empty($url) || !is_string($url)) {
            $logger->error('Missing payment link after create', ['order_id' => $order_id]);
            return [
                'result'   => 'failure',
                'messages' => esc_html__('Payment processing failed.', 'fena-ecommerce-toolkit'),
            ];
        }

        $order->update_status(
            'awaiting_payment',
            esc_html__('Awaiting payment via Fena', 'fena-ecommerce-toolkit')
        );

        $order->update_meta_data('_fena_payment_hashed_id', $payment->getHashedId());
        $order->update_meta_data('_fena_payment_url', $url);
        $order->update_meta_data('_fena_payment_currency', $currency);
        $order->update_meta_data('_fena_bank_account', (string) $bankAccount);

        if (!$order->get_meta('_fena_reference')) {
            $order->update_meta_data('_fena_reference', $order->get_order_number());
        }

        // Snapshot line items so the paid webhook can restore them if they are wiped.
        OrderCartBackup::store($order);

        $order->save_meta_data();

        $logger->info('Payment created successfully, redirecting to Fena', [
            'order_id'  => $order_id,
            'method'    => $selected_method,
            'currency'  => $currency,
            'hashed_id' => $payment->getHashedId(),
        ]);

        return [
            'result'   => 'success',
            'redirect' => $url,
        ];
    }
}
