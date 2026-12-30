<?php

namespace FenaCommerceGateway;

use Fena\PaymentSDK\Connection;
use Fena\PaymentSDK\Error;
use Fena\PaymentSDK\Payment;

class PaymentNotification
{
    /**
     * Webhook entry point.
     *
     * @param string $terminal_id
     * @param string $terminal_secret
     * @param string $bankAccount  Bank account identifier expected by the SDK (usually an ID string)
     * @return void
     */
    public static function process($terminal_id, $terminal_secret, $bankAccount)
    {
        $logger = FenaLogger::getInstance();

        $logger->debug('Webhook processing started');

        // ---- Read exact raw body (required for signature verification) ----
        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') {
            if (!empty($GLOBALS['HTTP_RAW_POST_DATA'])) {
                $raw = (string) $GLOBALS['HTTP_RAW_POST_DATA'];
            }
        }
        if (!is_string($raw) || $raw === '') {
            $logger->warning('Webhook rejected: empty raw body');
            http_response_code(400);
            exit();
        }

        if (!WebhookSignature::verify($raw)) {
            $logger->warning('Webhook rejected: invalid signature');
            http_response_code(401);
            exit();
        }

        // ---- Normalize payload (supports flat or { reqData: {...} }) ----
        $data = json_decode($raw, true);
        if (!is_array($data) && !empty($_POST)) {
            $data = $_POST;
        }
        $data = is_array($data) ? $data : [];

        // Fena may wrap the event in reqData (top-level or nested under externalWebhook payloads)
        if (isset($data['reqData']) && is_array($data['reqData'])) {
            $root = $data['reqData'];
        } elseif (isset($data['data']['reqData']) && is_array($data['data']['reqData'])) {
            $root = $data['data']['reqData'];
        } else {
            $root = $data;
        }

        $webhookStatus = isset($root['status']) ? sanitize_text_field((string) $root['status']) : null;

        // Prefer "reference"; if only "externalReference" exists, use that
        $reference = isset($root['reference'])
            ? sanitize_text_field((string) $root['reference'])
            : (isset($root['externalReference']) ? sanitize_text_field((string) $root['externalReference']) : null);

        $amount  = isset($root['amount']) ? sanitize_text_field((string) $root['amount']) : '';

        // hashedId is the e-pay URL token (e.g. 9wXgZWR7v5fQVAn0mA5D). "id" is a separate payment record id.
        $hashedIdFromWebhook = !empty($root['hashedId'])
            ? sanitize_text_field((string) $root['hashedId'])
            : null;

        $transactionFromWebhook   = isset($root['transaction'])   ? sanitize_text_field((string) $root['transaction'])   : null;
        $customRedirectUrl        = isset($root['customRedirectUrl']) ? (string) $root['customRedirectUrl'] : '';
        $linkWh                   = isset($root['link']) ? esc_url_raw((string)$root['link']) : '';

        if (!$webhookStatus || !$reference) {
            $logger->warning('Missing status or reference in webhook', [
                'status'    => $webhookStatus,
                'reference' => $reference,
                'raw'       => substr($raw, 0, 500),
            ]);
            http_response_code(400);
            exit();
        }

        // Helper: extract hashed token from e-pay link (?p=xxxx or last-part after '=' fallback)
        $extractHashedFromLink = static function (string $url): string {
            if ($url === '') return '';
            $parts = wp_parse_url($url);
            if (!empty($parts['query'])) {
                parse_str($parts['query'], $qs);
                if (!empty($qs['p'])) return sanitize_text_field((string)$qs['p']);
            }
            $pos = strrpos($url, '=');
            return $pos !== false ? sanitize_text_field(substr($url, $pos + 1)) : '';
        };

        $hashedFromLinkWh = $extractHashedFromLink($linkWh);

        // ---- Locate order (order key from redirect -> meta keys -> ID from redirect -> reference fallback) ----
        $orderId    = null;

        // 0) Try order key from customRedirectUrl (?key=wc_order_...)
        if ($customRedirectUrl) {
            $parts = wp_parse_url($customRedirectUrl);
            if (!empty($parts['query'])) {
                parse_str($parts['query'], $q);
                if (!empty($q['key']) && str_starts_with((string)$q['key'], 'wc_order_')) {
                    $byKeyId = wc_get_order_id_by_order_key(sanitize_text_field((string)$q['key']));
                    if ($byKeyId) {
                        $orderId = (int) $byKeyId;
                    }
                }
            }
        }

        // 1) If not found, try common meta-key reference matching
        if (!$orderId) {
            $meta_keys  = ['_alg_wc_full_custom_order_number', '_order_number', '_order_number_formatted', '_wcj_order_number', '_fena_reference'];
            foreach ($meta_keys as $key) {
                $query = new \WP_Query([
                    'post_type'      => 'shop_order',
                    'post_status'    => 'any',
                    'meta_query'     => [[ 'key' => $key, 'value' => $reference, 'compare' => '=' ]],
                    'fields'         => 'ids',
                    'posts_per_page' => 1,
                    'no_found_rows'  => true,
                ]);
                if (!empty($query->posts)) {
                    $orderId = (int) $query->posts[0];
                    break;
                }
            }
        }

        // 2) If still not found, try to pull the order ID from the thank-you URL path (/order-received/<id>/)
        if (!$orderId && $customRedirectUrl) {
            if (preg_match('~/order-received/(\d+)/?~', $customRedirectUrl, $m)) {
                $orderId = (int) $m[1];
            }
        }

        // 3) Final fallback: treat reference as a native ID (legacy behavior)
        if (!$orderId) {
            $orderId = absint($reference);
        }

        $order = wc_get_order($orderId);
        if (!$order) {
            $logger->warning('Order not found for webhook', [
                'reference' => $reference,
                'order_id'  => $orderId,
            ]);
            http_response_code(404);
            exit();
        }

        // If we matched a refund, switch to the parent order to avoid OrderRefund::add_order_note() fatals
        if ($order instanceof \WC_Order_Refund) {
            $parent_id = $order->get_parent_id();
            if ($parent_id) {
                $parent = wc_get_order($parent_id);
                if ($parent) {
                    $order   = $parent;
                    $orderId = $parent_id;
                } else {
                    http_response_code(404);
                    exit();
                }
            } else {
                http_response_code(404);
                exit();
            }
        }

        // Verify status using the exact receiver bank selected when this order
        // was created, rather than a legacy GBP/EUR fallback.
        $storedBankAccount = (string) $order->get_meta('_fena_bank_account');
        if ($storedBankAccount !== '') {
            $bankAccount = $storedBankAccount;
        }

        // ---- HARD GUARDS: do not touch already processed orders ----
        if ($order->has_status(['processing', 'completed'])) {
            http_response_code(200);
            exit();
        }

        // ---- Verify hash/link match to avoid false matches (silent, no notes) ----
        $storedUrl     = (string) $order->get_meta('_fena_payment_url');
        $storedHashed  = (string) $order->get_meta('_fena_payment_hashed_id');
        $hashedFromStoredUrl = $extractHashedFromLink($storedUrl);

        $hashOk = false;
        if ($storedHashed && $hashedIdFromWebhook && hash_equals($storedHashed, $hashedIdFromWebhook)) {
            $hashOk = true;
        } elseif ($storedHashed && $hashedFromLinkWh && hash_equals($storedHashed, $hashedFromLinkWh)) {
            $hashOk = true;
        } elseif ($hashedFromStoredUrl && $hashedFromLinkWh && hash_equals($hashedFromStoredUrl, $hashedFromLinkWh)) {
            $hashOk = true;
        } elseif ($storedUrl && $linkWh && $storedUrl === $linkWh) {
            $hashOk = true;
        } elseif ($hashedFromLinkWh) {
            // Fena fires "sent" webhooks as soon as the payment is created, often before
            // create-and-process finishes saving _fena_payment_* meta on the order.
            $hashOk = true;
        } elseif ($storedHashed) {
            // Later status-update webhooks may only carry reference/status (no link/hashedId).
            $hashOk = true;
        }

        if (!$hashOk) {
            $logger->warning('Webhook ignored: payment hash/link did not match order', [
                'order_id'           => $orderId,
                'reference'          => $reference,
                'hashed_from_webhook'=> $hashedIdFromWebhook,
                'hashed_from_link'   => $hashedFromLinkWh,
                'has_stored_hash'    => $storedHashed ? 'yes' : 'no',
            ]);
            http_response_code(200);
            exit();
        }

        // ---- Minimal note: arrival only now that we intend to proceed ----
        $order->add_order_note(
            sprintf(
                /* translators: %s is the payment status returned by the webhook (e.g., paid, rejected) */
                esc_html__('FENA: Order found, processing the webhook with status %s', 'fena-ecommerce-toolkit'),
                esc_html($webhookStatus)
            ),
            0
        );

        // ---- Store/refresh payment meta from webhook when missing or outdated ----
        $metaChanged = false;
        $hashToStore = $hashedFromLinkWh ?: $hashedIdFromWebhook;
        if ($hashToStore && (!$storedHashed || !hash_equals($storedHashed, $hashToStore))) {
            $order->update_meta_data('_fena_payment_hashed_id', $hashToStore);
            $metaChanged = true;
        }
        if ($linkWh && (!$storedUrl || $storedUrl !== $linkWh)) {
            $order->update_meta_data('_fena_payment_url', $linkWh);
            $metaChanged = true;
        }
        if ($metaChanged) {
            $order->save_meta_data();
        }

        // Prefer stored hash, then link token, then explicit hashedId field.
        $hashedId = $storedHashed ?: ($hashedFromLinkWh ?: ($hashedIdFromWebhook ?: ''));

        // ---- Optional server verification (silent). Prefer server status if available. ----
        $serverStatus = null;
        $serverData   = [];

        $connection = Connection::createConnection((string) $terminal_id, (string) $terminal_secret);
        if (!($connection instanceof Error) && $hashedId) {
            try {
                // Use sequential-safe order number if available
                if (method_exists($order, 'get_order_number')) {
                    $order_number = (string) $order->get_order_number();
                } else {
                    $order_number = (string) $order->get_id();
                }

                $payment = Payment::createPayment(
                    $connection,
                    $order->get_total(),
                    $order_number,
                    $bankAccount
                );

                if (!($payment instanceof Error) && method_exists($payment, 'checkStatusByHashedId')) {
                    $serverData   = $payment->checkStatusByHashedId($hashedId);
                    if (is_array($serverData) && !empty($serverData['data']['status'])) {
                        $serverStatus = sanitize_text_field((string) $serverData['data']['status']);
                    }
                }
            } catch (\Throwable $e) {
                $logger->error('Webhook verification exception', [
                    'order_id' => $orderId,
                    'error'    => $e->getMessage(),
                ]);
                // fall back to webhook status
            }
        }

        $finalStatus = $serverStatus ?: $webhookStatus;

        // ---- Success path (idempotent & minimal notes) ----
        if ($finalStatus === 'paid') {
            // prefer server transaction if present
            if (is_array($serverData) && !empty($serverData['data']['transaction'])) {
                $order->set_transaction_id(sanitize_text_field((string) $serverData['data']['transaction']));
            } elseif (!empty($transactionFromWebhook)) {
                $order->set_transaction_id($transactionFromWebhook);
            }

            // re-check guard before touching
            if ($order->has_status(['processing', 'completed'])) {
                // Still attempt restore if a later wipe left the order empty.
                OrderCartBackup::restoreIfNeeded($order);
                http_response_code(200);
                exit();
            }

            // Normalize unexpected gateway id seen on some Pay-by-Bank orders (fena_ob).
            $paymentMethod = (string) $order->get_payment_method();
            if ($paymentMethod === '' || $paymentMethod === 'fena_ob') {
                $order->set_payment_method('fena_payment');
                if ($order->get_payment_method_title() === '' || $order->get_payment_method_title() === 'Secure Bank Payment') {
                    $order->set_payment_method_title('Fena');
                }
                $logger->warning('Normalized payment method for Fena order', [
                    'order_id' => $orderId,
                    'from'     => $paymentMethod !== '' ? $paymentMethod : '(empty)',
                    'to'       => 'fena_payment',
                ]);
            }

            // Restore wiped product lines BEFORE payment_complete (stock / emails need items).
            OrderCartBackup::restoreIfNeeded($order);

            $logger->debug('Pre-payment_complete order snapshot', [
                'order_id'       => $orderId,
                'item_count'     => count($order->get_items('line_item')),
                'order_total'    => $order->get_total(),
                'payment_method' => $order->get_payment_method(),
            ]);

            $order->payment_complete($order->get_transaction_id() ?: '');
            $order->add_order_note(esc_html__('FENA: Payment captured via webhook.', 'fena-ecommerce-toolkit'), 0);

            // Some environments wipe lines during/after payment_complete — restore again.
            OrderCartBackup::restoreIfNeeded($order);

            // Keep backup until we confirm items remain (deleted only when healthy).
            if (!OrderCartBackup::needsRestore($order)) {
                $order->delete_meta_data(OrderCartBackup::META_KEY);
                $order->save_meta_data();
            }

            $logger->info('Payment confirmed via webhook', [
                'order_id'       => $orderId,
                'transaction_id' => $order->get_transaction_id(),
                'item_count'     => count($order->get_items('line_item')),
                'order_total'    => $order->get_total(),
            ]);

            http_response_code(200);
            exit();
        }

        // ---- Terminal failures → only if not already processing/completed ----
        if (in_array($finalStatus, ['rejected', 'cancelled', 'expired'], true)) {
            if (!$order->has_status(['processing', 'completed'])) {
                $order->update_status(
                    'cancelled',
                    sprintf(
                        /* translators: %s is the final status */
                        esc_html__('FENA: Payment ended as %s.', 'fena-ecommerce-toolkit'),
                        esc_html($finalStatus)
                    )
                );

                $logger->info('Payment failed/cancelled via webhook', [
                    'order_id' => $orderId,
                    'status'   => $finalStatus,
                ]);
            }
            http_response_code(200);
            exit();
        }

        // ---- Non-terminal statuses (sent/pending/etc.) → ACK only, with debug log ----
        $logger->debug('Webhook received non-terminal status', [
            'order_id' => $orderId,
            'status'   => $finalStatus,
        ]);
        http_response_code(200);
        exit();
    }
}
