<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).

namespace FenaCommerceGateway;

/**
 * Gateway admin option field definitions.
 *
 * EU Banks Update: includes per-currency bank account fields and bank mode (uk / eur / auto).
 */
class AdminPortalOptions
{
    public static function get()
    {
        $fields = array(
            'enabled' => array(
                'title' => 'Enable/Disable',
                'type' => 'checkbox',
                'label' => 'Enable Fena Gateway',
                'default' => 'yes',
            ),
            'terminal_id' => array(
                'title' => 'Integration ID',
                'type' => 'text',
                'description' => 'Enter your Fena Terminal ID.',
                'default' => '',
                'desc_tip' => true,
            ),
            'terminal_secret' => array(
                'title' => 'Integration Secret',
                'type' => 'text',
                'description' => 'Enter your Fena Terminal Secret.',
                'default' => '',
                'desc_tip' => true,
            ),
            'currency_mode' => array(
                'title' => 'Currency mode',
                'type' => 'select',
                'options' => array(
                    BankAccountHelper::MODE_UK   => 'UK only (GBP)',
                    BankAccountHelper::MODE_EUR  => 'European currencies',
                    BankAccountHelper::MODE_AUTO => 'Auto (order currency)',
                ),
                'default' => BankAccountHelper::MODE_UK,
            ),
            'title' => array(
                'title' => 'Title',
                'type' => 'text',
                'description' => 'The payment method title shown at checkout.',
                'default' => 'Pay with Fena',
                'desc_tip' => true,
            ),
            'description' => array(
                'title' => 'Description',
                'type' => 'text',
                'description' => 'Description shown to customers at checkout.',
                'default' => 'Pay via Fena using your bank, card, or all-in-one checkout.',
                'desc_tip' => true,
            ),
            'pay_by_bank' => array(
                'title' => 'Pay by Bank',
                'type' => 'checkbox',
                'label' => 'Enable Pay by Bank',
                'default' => 'yes',
            ),
            'pay_by_card' => array(
                'title' => 'Pay by Card',
                'type' => 'checkbox',
                'label' => 'Enable Pay by Card',
                'default' => 'no',
            ),
            'fena_checkout' => array(
                'title' => 'Fena Checkout',
                'type' => 'checkbox',
                'label' => 'Enable Fena Combined Checkout (Bank + Card)',
                'default' => 'no',
            ),
            'enabled_currencies' => array(
                'title' => 'Enabled currencies (JSON)',
                'type' => 'text',
                'default' => '',
            ),
            'bank_accounts' => array(
                'title' => 'Bank accounts map (JSON)',
                'type' => 'text',
                'default' => '',
            ),
            // Legacy fields — readable for migration; still written for older paths/webhook fallback.
            'dropdown' => array(
                'title' => 'Select Bank',
                'type' => 'select',
                'options' => array('' => ''),
                'default' => '',
            ),
            'selected_bank' => array(
                'title' => 'Selected Bank Name',
                'type' => 'text',
                'default' => '',
            ),
            'selected_bankId' => array(
                'title' => 'Selected Bank ID',
                'type' => 'text',
                'default' => '',
            ),
            'logging_section' => array(
                'title'       => 'Debugging',
                'type'        => 'title',
                'description' => 'Enable logging to help diagnose payment issues.',
            ),
            'enable_logging' => array(
                'title'       => 'Enable Debug Logging',
                'type'        => 'checkbox',
                'label'       => 'Log Fena payment events for debugging',
                'description' => 'When enabled, logs are written to WooCommerce → Status → Logs (look for fena-payment-*.log files).',
                'default'     => 'no',
                'desc_tip'    => false,
            ),

            'age_verification_enabled' => array(
                'title'       => 'Age verification',
                'type'        => 'checkbox',
                'label'       => 'Require facial age verification at checkout',
                'description' => 'Shoppers must pass a selfie age check (via Fena Age API / Didit) before Pay by Bank.',
                'default'     => 'no',
                'desc_tip'    => false,
            ),
            'age_verification_minimum' => array(
                'title'       => 'Minimum age',
                'type'        => 'number',
                'description' => 'Minimum age in years required when age verification is enabled.',
                'default'     => '18',
                'desc_tip'    => true,
                'custom_attributes' => array(
                    'min'  => '1',
                    'max'  => '120',
                    'step' => '1',
                ),
            ),
        );

        foreach (BankAccountHelper::ADMIN_CURRENCIES as $currency) {
            $key = strtolower($currency);
            $fields['bank_account_' . $key] = array(
                'title' => $currency . ' bank account ID',
                'type' => 'text',
                'default' => '',
            );
            $fields['bank_account_' . $key . '_name'] = array(
                'title' => $currency . ' bank account name',
                'type' => 'text',
                'default' => '',
            );
        }

        return $fields;
    }

    /**
     * @param \WC_Payment_Gateway $gateway
     */
    public static function validateAfterSave($gateway)
    {
        $terminal_id     = trim((string) $gateway->get_option('terminal_id', ''));
        $terminal_secret = trim((string) $gateway->get_option('terminal_secret', ''));

        if ($terminal_secret === '') {
            \WC_Admin_Settings::add_error('Missing Terminal Secret.');
            return false;
        }

        if ($terminal_id === '') {
            \WC_Admin_Settings::add_error('Missing Terminal ID.');
            return false;
        }

        $mode      = BankAccountHelper::getMode($gateway);
        $map       = BankAccountHelper::getBankAccountsMap($gateway);
        $enabled   = BankAccountHelper::getEnabledCurrencies($gateway);
        $required  = [];

        if ($mode === BankAccountHelper::MODE_UK) {
            $required = array_values(array_intersect(['GBP'], $enabled));
            if ($required === []) {
                \WC_Admin_Settings::add_error('UK only mode requires GBP to be enabled.');
                return false;
            }
        } elseif ($mode === BankAccountHelper::MODE_EUR) {
            $required = array_values(array_intersect(BankAccountHelper::EU_CURRENCIES, $enabled));
            if ($required === []) {
                \WC_Admin_Settings::add_error('European mode requires at least one European currency to be enabled.');
                return false;
            }
        } else {
            $required = $enabled;
            if ($required === []) {
                \WC_Admin_Settings::add_error('Auto currency mode requires at least one currency to be enabled.');
                return false;
            }
        }

        foreach ($required as $currency) {
            if (empty($map[$currency])) {
                \WC_Admin_Settings::add_error(
                    sprintf('%s is enabled but has no receiver bank account.', $currency)
                );
                return false;
            }
        }

        return true;
    }
}
