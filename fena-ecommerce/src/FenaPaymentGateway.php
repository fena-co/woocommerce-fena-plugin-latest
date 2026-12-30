<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).

namespace FenaCommerceGateway;

use WC_Payment_Gateway;

/**
 * Classic + Blocks WooCommerce payment gateway for Fena.
 *
 * EU Banks Update: currency-specific bank availability (GBP + EU currencies).
 * TEMP: Pay by Card / Fena Checkout forced off — Pay by Bank only (see constructor + payment_fields).
 */
final class FenaPaymentGateway extends WC_Payment_Gateway
{
    private $terminal_id;
    private $terminal_secret;
    private $bankAccount;
    private $pay_by_bank;
    private $pay_by_card;
    private $fena_checkout;

    public function __construct()
    {
        $this->id = 'fena_payment';
        $this->method_title = 'Fena';
        $this->method_description = 'Flexible Open Banking, Card, and Checkout payment options powered by Fena.';
        $this->order_button_text = 'Proceed to Pay';

        $this->has_fields = true;
        $this->supports = ['products', 'woocommerce_blocks_support'];
        // Available in UK + EU presentment markets (not restricted to GB billing).
        $this->countries = [];

        $this->init_form_fields();
        $this->init_settings();

        $this->enabled = $this->get_option('enabled');
        $this->terminal_id = $this->get_option('terminal_id');
        $this->terminal_secret = $this->get_option('terminal_secret');
        $this->bankAccount = $this->get_option('selected_bankId');

        $this->pay_by_bank = $this->get_option('pay_by_bank') === 'yes';
        // -------------------------------------------------------------------------
        // EU Banks Update — TEMP: card provider unavailable (Pay by Bank only).
        // Restore later: uncomment the two get_option lines and delete the false assigns.
        // -------------------------------------------------------------------------
        // $this->pay_by_card = $this->get_option('pay_by_card') === 'yes';
        // $this->fena_checkout = $this->get_option('fena_checkout') === 'yes';
        $this->pay_by_card = false;
        $this->fena_checkout = false;

        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('woocommerce_api_fena', [$this, 'webhook']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_checkout_assets']);
    }

    /**
     * Hide the gateway unless the active presentment currency is enabled and
     * has its own matching receiver bank.
     */
    public function is_available()
    {
        if (!parent::is_available()) {
            return false;
        }

        return BankAccountHelper::isAvailableForCurrency($this, PresentmentCurrency::getActive());
    }

    public function enqueue_admin_assets($hook)
    {
        if ($hook !== 'woocommerce_page_wc-settings') {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';
        if ($section !== $this->id) {
            return;
        }

        $css_path = dirname(__DIR__) . '/assets/css/admin.css';
        $css_url  = plugin_dir_url(dirname(__FILE__, 1)) . 'assets/css/admin.css';

        wp_enqueue_style(
            'fena-admin',
            $css_url,
            [],
            file_exists($css_path) ? (string) filemtime($css_path) : '1.0.0'
        );
    }

    public function enqueue_checkout_assets()
    {
        if (!function_exists('is_checkout') || !is_checkout() || is_order_received_page()) {
            return;
        }
        if (!AgeVerification::isEnabled($this) || !AgeVerification::isConfigured($this)) {
            return;
        }

        $base = plugin_dir_url(dirname(__FILE__, 1));
        $css_path = dirname(__DIR__) . '/assets/css/age-checkout.css';
        $js_path  = dirname(__DIR__) . '/assets/js/age-checkout.js';

        wp_enqueue_style(
            'fena-age-checkout',
            $base . 'assets/css/age-checkout.css',
            [],
            file_exists($css_path) ? (string) filemtime($css_path) : '1.0.0'
        );
        wp_enqueue_script(
            'fena-age-checkout',
            $base . 'assets/js/age-checkout.js',
            ['jquery'],
            file_exists($js_path) ? (string) filemtime($js_path) : '1.0.0',
            true
        );
        wp_localize_script('fena-age-checkout', 'fenaAgeCheckout', [
            'ajaxUrl'     => admin_url('admin-ajax.php'),
            'nonce'       => wp_create_nonce('fena_age_checkout'),
            'gatewayId'   => $this->id,
            'minimumAge'  => AgeVerification::getMinimumAge($this),
            'i18n'        => [
                'verify'   => __('Verify age', 'fena-ecommerce-toolkit'),
                'verified' => __('Age verified', 'fena-ecommerce-toolkit'),
                'desktop'  => __('Continue on this device', 'fena-ecommerce-toolkit'),
                'qr'       => __('Scan QR code on your phone', 'fena-ecommerce-toolkit'),
                'waiting'  => __('Waiting for verification…', 'fena-ecommerce-toolkit'),
                'declined' => sprintf(
                    /* translators: %d minimum age */
                    __('You do not meet the %d age requirement. Please contact the shop owner for details.', 'fena-ecommerce-toolkit'),
                    AgeVerification::getMinimumAge($this)
                ),
                'error'    => __('Could not start age verification. Please try again.', 'fena-ecommerce-toolkit'),
                'required' => __('Please verify your age before completing payment.', 'fena-ecommerce-toolkit'),
            ],
        ]);
    }

    public function ajax_age_start_session()
    {
        if (!check_ajax_referer('fena_age_checkout', 'nonce', false)) {
            wp_send_json_error(['message' => 'Security check failed. Please refresh the page and try again.'], 403);
        }

        $identity = [
            'email'      => isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '',
            'phone'      => isset($_POST['phone']) ? sanitize_text_field(wp_unslash($_POST['phone'])) : '',
            'first_name' => isset($_POST['first_name']) ? sanitize_text_field(wp_unslash($_POST['first_name'])) : '',
            'last_name'  => isset($_POST['last_name']) ? sanitize_text_field(wp_unslash($_POST['last_name'])) : '',
        ];

        $result = AgeVerification::startSession($this, $identity);
        if (!empty($result['error'])) {
            wp_send_json_error(['message' => (string) $result['error']], 400);
        }
        wp_send_json_success($result);
    }

    public function ajax_age_poll_session()
    {
        if (!check_ajax_referer('fena_age_checkout', 'nonce', false)) {
            wp_send_json_error(['message' => 'Security check failed. Please refresh the page and try again.'], 403);
        }

        $checkId = isset($_POST['check_id']) ? sanitize_text_field(wp_unslash($_POST['check_id'])) : '';
        $token   = isset($_POST['client_token']) ? sanitize_text_field(wp_unslash($_POST['client_token'])) : '';
        if ($checkId === '' || $token === '') {
            wp_send_json_error(['message' => 'Missing age session.'], 400);
        }

        $result = AgeVerification::pollSession($this, $checkId, $token);
        if (!empty($result['error'])) {
            wp_send_json_error(['message' => (string) $result['error']], 400);
        }
        wp_send_json_success($result);
    }

    public function init_form_fields()
    {
        $this->form_fields = AdminPortalOptions::get();
    }

    public function admin_options()
    {
        AdminPortalUI::get($this);
    }

    public function process_admin_options()
    {
        parent::process_admin_options();

        // Re-load settings after save so validation sees new values.
        $this->init_settings();
        $this->terminal_id = $this->get_option('terminal_id');
        $this->terminal_secret = $this->get_option('terminal_secret');
        $this->bankAccount = $this->get_option('selected_bankId');

        return AdminPortalOptions::validateAfterSave($this);
    }

    public function payment_fields()
    {
        wp_nonce_field('fena_payment_nonce_action', 'fena_payment_nonce');

        echo '<fieldset id="fena_payment_options">';
        echo '<p>' . esc_html($this->description) . '</p>';

        if ($this->pay_by_bank) {
            echo '<label><input type="radio" name="fena_payment_type" value="bank" checked /> ' . esc_html__('Pay by Bank', 'fena-ecommerce-toolkit') . '</label><br>';
        }

        // TEMP: card provider unavailable — show notice instead of selectable options.
        // Restore selectable radios by uncommenting the blocks below and removing the unavailable notice.
        /*
        if ($this->pay_by_card) {
            echo '<label><input type="radio" name="fena_payment_type" value="card" /> ' . esc_html__('Pay by Card', 'fena-ecommerce-toolkit') . '</label><br>';
        }

        if ($this->fena_checkout) {
            echo '<label><input type="radio" name="fena_payment_type" value="checkout" /> ' . esc_html__('Fena Checkout', 'fena-ecommerce-toolkit') . '</label>';
        }
        */
        if ($this->get_option('pay_by_card') === 'yes' || $this->get_option('fena_checkout') === 'yes') {
            echo '<p style="margin:8px 0 0;color:#b32d2e;">'
                . esc_html__('Unavailable — please use Pay by Bank.', 'fena-ecommerce-toolkit')
                . '</p>';
        }

        if (AgeVerification::isEnabled($this)) {
            $minAge = AgeVerification::getMinimumAge($this);
            echo '<div class="fena-age-gate" data-fena-age-gate="1">';
            echo '<div class="fena-age-gate__header">';
            echo '<div class="fena-age-gate__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2a5 5 0 0 1 5 5v1h1a3 3 0 0 1 3 3v7a3 3 0 0 1-3 3H6a3 3 0 0 1-3-3v-7a3 3 0 0 1 3-3h1V7a5 5 0 0 1 5-5z"/><circle cx="12" cy="14" r="2"/></svg></div>';
            echo '<div>';
            echo '<p class="fena-age-gate__title">' . esc_html__('Age verification required', 'fena-ecommerce-toolkit') . '</p>';
            echo '<p class="fena-age-gate__text">' . esc_html(
                sprintf(
                    /* translators: %d minimum age */
                    __('You must be at least %d. Verify with a quick selfie to unlock Place order.', 'fena-ecommerce-toolkit'),
                    $minAge
                )
            ) . '</p>';
            echo '</div></div>';
            echo '<button type="button" class="fena-age-btn" id="fena-age-verify-btn">'
                . esc_html__('Verify age', 'fena-ecommerce-toolkit')
                . '</button>';
            echo '<p id="fena-age-status" class="fena-age-gate__status"></p>';
            echo '<input type="hidden" name="fena_age_check_id" id="fena_age_check_id" value="" />';
            echo '<input type="hidden" name="fena_age_result_token" id="fena_age_result_token" value="" />';
            echo '</div>';
        }

        echo '</fieldset>';
    }

    public function process_payment($order_id)
    {
        $logger = FenaLogger::getInstance();

        /**
         * IMPORTANT (Checkout Blocks / Store API):
         * The block-based checkout does not render `payment_fields()` and therefore does not send
         * our custom `fena_payment_nonce`. WooCommerce already protects Store API requests with
         * its own nonces/tokens, so we only enforce our custom nonce when it is actually present
         * (classic/shortcode checkout).
         */
        if (isset($_POST['fena_payment_nonce'])) {
            $nonce = sanitize_text_field(wp_unslash($_POST['fena_payment_nonce']));

            if (!wp_verify_nonce($nonce, 'fena_payment_nonce_action')) {
                $logger->warning('Nonce verification failed during process_payment', [
                    'order_id' => $order_id,
                ]);

                wc_add_notice(
                    esc_html__('Security verification failed. Please try again.', 'fena-ecommerce-toolkit'),
                    'error'
                );

                return [
                    'result'   => 'failure',
                    'messages' => 'Security check failed.',
                ];
            }
        }

        $selected_method = isset($_POST['fena_payment_type']) ?
            sanitize_text_field(wp_unslash($_POST['fena_payment_type'])) :
            'bank';

        // TEMP: reject card/checkout while card provider is unavailable.
        if (in_array($selected_method, ['card', 'checkout'], true)) {
            $logger->warning('Card/checkout rejected — temporarily unavailable', [
                'order_id' => $order_id,
                'method'   => $selected_method,
            ]);
            wc_add_notice(
                esc_html__('Unavailable — please use Pay by Bank.', 'fena-ecommerce-toolkit'),
                'error'
            );
            return [
                'result'   => 'failure',
                'messages' => 'Unavailable — please use Pay by Bank.',
            ];
        }

        $order = wc_get_order($order_id);

        if (!$order) {
            $logger->error('Order not found in process_payment', ['order_id' => $order_id]);
            wc_add_notice(
                esc_html__('Order not found. Please try again.', 'fena-ecommerce-toolkit'),
                'error'
            );

            return [
                'result'   => 'failure',
                'messages' => 'Order not found.',
            ];
        }

        $ageCheck = AgeVerification::validateRequest($this);
        if ($ageCheck !== true) {
            $logger->warning('Age verification failed', [
                'order_id' => $order_id,
                'reason'   => is_string($ageCheck) ? $ageCheck : 'failed',
            ]);
            wc_add_notice(esc_html((string) $ageCheck), 'error');
            return [
                'result'   => 'failure',
                'messages' => is_string($ageCheck) ? $ageCheck : 'Age verification failed.',
            ];
        }
        AgeVerification::attachToOrder($order, $this);

        $order_currency   = PresentmentCurrency::resolveForOrder($order);
        $mode             = BankAccountHelper::getMode($this);
        $payment_currency = BankAccountHelper::resolvePaymentCurrency($mode, $order_currency);
        $enabled_currencies = BankAccountHelper::getEnabledCurrencies($this);

        if ($payment_currency === null || !in_array($payment_currency, $enabled_currencies, true)) {
            $logger->warning('Gateway unavailable for order currency', [
                'order_id'          => $order_id,
                'currency'          => $order_currency,
                'mode'              => $mode,
                'enabled'           => $enabled_currencies,
                'switcher_detected' => PresentmentCurrency::hasSwitcher(),
            ]);
            wc_add_notice(
                sprintf(
                    /* translators: %s currency code */
                    esc_html__('Pay by bank is not available for %s.', 'fena-ecommerce-toolkit'),
                    esc_html($order_currency)
                ),
                'error'
            );
            return [
                'result'   => 'failure',
                'messages' => 'Currency not supported.',
            ];
        }

        $map = BankAccountHelper::getBankAccountsMap($this);
        $bank_currency = BankAccountHelper::resolveBankCurrency($mode, $order_currency);
        $bank_account = $bank_currency !== null
            ? BankAccountHelper::resolveBankAccountId($map, $bank_currency)
            : null;

        if ($bank_account === null) {
            $logger->error('No bank account configured for payment currency', [
                'order_id'      => $order_id,
                'currency'      => $payment_currency,
                'bank_currency' => $bank_currency,
            ]);
            wc_add_notice(
                sprintf(
                    /* translators: %s currency code */
                    esc_html__('No receiver bank is configured for %s. Please contact the store.', 'fena-ecommerce-toolkit'),
                    esc_html($payment_currency)
                ),
                'error'
            );
            return [
                'result'   => 'failure',
                'messages' => 'Missing bank account for currency.',
            ];
        }

        $order->update_meta_data('_fena_selected_method', $selected_method);
        $order->save();

        $logger->debug('Starting PaymentProcess from gateway', [
            'order_id' => $order_id,
            'method'   => $selected_method,
            'currency' => $payment_currency,
            'bank'     => $bank_account,
        ]);

        return PaymentProcess::process(
            $order_id,
            $this->terminal_id,
            $this->terminal_secret,
            $bank_account,
            $selected_method,
            $payment_currency
        );
    }

    public function get_icon()
    {
        return CheckoutIcon::get($this->id);
    }

    public function webhook()
    {
        $map = BankAccountHelper::getBankAccountsMap($this);
        $bank = $this->bankAccount;
        if ($bank === '' || $bank === null) {
            $bank = $map['GBP'] ?? ($map['EUR'] ?? '');
        }
        PaymentNotification::process($this->terminal_id, $this->terminal_secret, $bank);
    }
}
