<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).
/*
Plugin Name:       Fena ECommerce
Plugin URI:        https://github.com/fena-co/fena-woocommerce-gateway
Description:       Accept instant payments using the Fena Toolkit in WooCommerce – Pay by Bank, Card, or Checkout.
Version:           1.6.9
Author:            Fena
Author URI:        https://www.fena.co
Text Domain:       fena
Tested up to:      10.4.3
License:           GPLv3
*/

/*
This plugin is distributed under the GNU General Public License v3.0.
See https://www.gnu.org/licenses/gpl-3.0.html for details.

Age Verification pack (1.6.1) — EU Banks + Webhooks (dev):
- Webhook RSA signature verification.
- Per-currency receiver banks (GBP, EUR, SEK, CZK, RON, PLN, HUF, DKK).
- Optional self-declared DOB age verification (admin enable + minimum age).
- Order cart backup / restore (customer item-wipe fix) + fena_ob normalize.
- BBL-safe PaymentProcess (method_exists for setCurrency/setPaymentType).
- TEMP: Pay by Card / Fena Checkout disabled — Pay by Bank only.
*/

// Ensure Composer autoloader exists
if (!file_exists(plugin_dir_path(__FILE__) . 'vendor/autoload.php')) {
    die('Missing Composer dependencies. Please run "composer install".');
}
require_once plugin_dir_path(__FILE__) . 'vendor/autoload.php';

// Show WooCommerce missing notice
function fena_woocommerce_missing_wc_notice()
{
    echo '<div class="error"><p><strong>Fena Payment Gateway requires WooCommerce to be installed and active. <a href="https://woocommerce.com/" target="_blank">Download WooCommerce here</a>.</strong></p></div>';
}

// Init plugin when WooCommerce is loaded
function woocommerce_gateway_fena_init()
{
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', 'fena_woocommerce_missing_wc_notice');
        return;
    }

    // Register payment gateway class
    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'FenaCommerceGateway\FenaPaymentGateway';
        return $gateways;
    });

    // Include main gateway logic
    require_once plugin_dir_path(__FILE__) . 'src/BankAccountHelper.php';
    require_once plugin_dir_path(__FILE__) . 'src/PresentmentCurrency.php';
    require_once plugin_dir_path(__FILE__) . 'src/FenaPaymentGateway.php';

    // Optionally preload other files
    require_once plugin_dir_path(__FILE__) . 'src/WebhookSignature.php';
    require_once plugin_dir_path(__FILE__) . 'src/OrderCartBackup.php';
    require_once plugin_dir_path(__FILE__) . 'src/AgeVerification.php';
    require_once plugin_dir_path(__FILE__) . 'src/PaymentProcess.php';
    require_once plugin_dir_path(__FILE__) . 'src/PaymentNotification.php';
    require_once plugin_dir_path(__FILE__) . 'src/OrderComplete.php';
    require_once plugin_dir_path(__FILE__) . 'src/AdminPortalOptions.php';
    require_once plugin_dir_path(__FILE__) . 'src/AdminPortalUI.php';
    require_once plugin_dir_path(__FILE__) . 'src/CheckoutIcon.php';

    // Align order currency with multi-currency switchers (CURCY / WOOCS / Aelia).
    \FenaCommerceGateway\PresentmentCurrency::registerHooks();

    // Age AJAX must be registered even when payment gateways are lazy-loaded.
    add_action('wp_ajax_fena_age_start_session', 'fena_ajax_age_start_session');
    add_action('wp_ajax_nopriv_fena_age_start_session', 'fena_ajax_age_start_session');
    add_action('wp_ajax_fena_age_poll_session', 'fena_ajax_age_poll_session');
    add_action('wp_ajax_nopriv_fena_age_poll_session', 'fena_ajax_age_poll_session');

    // Safety net: restore wiped line items after payment_complete for Fena orders.
    add_action('woocommerce_payment_complete', function ($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }
        $method = (string) $order->get_payment_method();
        if ($method !== 'fena_payment' && $method !== 'fena_ob') {
            return;
        }
        \FenaCommerceGateway\OrderCartBackup::restoreIfNeeded($order);
    }, 20);
}

/**
 * @return \FenaCommerceGateway\FenaPaymentGateway|null
 */
function fena_age_gateway()
{
    if (!function_exists('WC') || !WC()->payment_gateways()) {
        return null;
    }
    $gateways = WC()->payment_gateways()->payment_gateways();
    $gateway  = isset($gateways['fena_payment']) ? $gateways['fena_payment'] : null;
    return ($gateway instanceof \FenaCommerceGateway\FenaPaymentGateway) ? $gateway : null;
}

/**
 * Start facial age session (classic + Blocks checkout).
 */
function fena_ajax_age_start_session()
{
    $gateway = fena_age_gateway();
    if (!$gateway) {
        wp_send_json_error(['message' => 'Fena payment gateway is not available.'], 500);
    }
    $gateway->ajax_age_start_session();
}

/**
 * Poll age session via Woo server (avoids browser→ngrok CORS).
 */
function fena_ajax_age_poll_session()
{
    $gateway = fena_age_gateway();
    if (!$gateway) {
        wp_send_json_error(['message' => 'Fena payment gateway is not available.'], 500);
    }
    $gateway->ajax_age_poll_session();
}

// Hook into WooCommerce init
add_action('plugins_loaded', 'woocommerce_gateway_fena_init');

add_action('woocommerce_blocks_loaded', function () {
    if (class_exists('\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
        require_once plugin_dir_path(__FILE__) . 'src/FenaGatewayBlocks.php';

        add_action(
            'woocommerce_blocks_payment_method_type_registration',
            function (\Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry) {
                $registry->register(new \FenaCommerceGateway\FenaGatewayBlocks());
            }
        );
    }
});

