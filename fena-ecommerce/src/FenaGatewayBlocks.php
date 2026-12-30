<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).

namespace FenaCommerceGateway;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * WooCommerce Blocks checkout integration for Fena.
 *
 * EU Banks Update: exposes pay-by-* flags to Blocks.
 * TEMP: pay_by_card / fena_checkout forced false — restore by returning real settings.
 */
final class FenaGatewayBlocks extends AbstractPaymentMethodType
{
    /**
     * The unique name for your payment method (must match your PHP gateway ID)
     *
     * @var string
     */
    protected $name = 'fena_payment';

    /**
     * Stores gateway settings from wp_options (woocommerce_{gateway_id}_settings).
     *
     * @var array
     */
    protected $settings = [];

    /**
     * Initialize method called by WooCommerce Blocks
     */
    public function initialize()
    {
        // Load the gateway settings so we can:
        // 1) Only enqueue scripts if enabled.
        // 2) Pass Pay-by-* toggles to the frontend so the Checkout Block only shows what is enabled.
        $this->settings = get_option('woocommerce_' . $this->name . '_settings', []);
    }

    /**
     * Only load this payment method in blocks if the gateway is enabled.
     */
    public function is_active()
    {
        return filter_var($this->get_setting('enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Return registered script handles to load in the block-based checkout
     */
    public function get_payment_method_script_handles()
    {
        $asset_path = plugin_dir_path(__DIR__) . 'assets/js/block.build.asset.php';

        if (!file_exists($asset_path)) {
            error_log('FENA ERROR: block.build.asset.php not found at ' . $asset_path);
            return [];
        }

        $asset_file = include $asset_path;

        // Register the compiled script
        wp_register_script(
            'fena-blocks',
            plugin_dir_url(__DIR__) . 'assets/js/block.build.js',
            $asset_file['dependencies'],
            $asset_file['version'],
            true
        );

        return ['fena-blocks'];
    }

    /**
     * Provide data to the frontend JS
     */
    public function get_payment_method_data()
    {
        return [
            'title'        => $this->get_setting('title', __('Fena', 'fena-ecommerce')),
            'description'  => $this->get_setting('description', __('Pay by Bank, Card, or Checkout with Fena.', 'fena-ecommerce')),
            'supports'     => $this->get_supported_features(),
            // Expose the admin toggles so Blocks can hide disabled options.
            'pay_by_bank'  => $this->get_setting('pay_by_bank', 'no') === 'yes',
            // EU Banks Update — TEMP: force hide card/checkout in Blocks.
            // Restore: return the real settings instead of false.
            // 'pay_by_card'   => $this->get_setting('pay_by_card', 'no') === 'yes',
            // 'fena_checkout' => $this->get_setting('fena_checkout', 'no') === 'yes',
            'pay_by_card'   => false,
            'fena_checkout' => false,
            'card_checkout_unavailable' => (
                $this->get_setting('pay_by_card', 'no') === 'yes'
                || $this->get_setting('fena_checkout', 'no') === 'yes'
            ),
            'card_checkout_unavailable_message' => __(
                'Unavailable — please use Pay by Bank.',
                'fena-ecommerce'
            ),
            'age_verification_enabled' => $this->get_setting('age_verification_enabled', 'no') === 'yes',
            'age_verification_minimum' => max(1, (int) $this->get_setting('age_verification_minimum', '18')),
            'age_verification_max_date' => gmdate('Y-m-d'),
            'age_verification_label' => __('Date of birth', 'fena-ecommerce'),
            'age_verification_help' => sprintf(
                /* translators: %d minimum age */
                __('You must be at least %d years old. Self-declared only — not an ID check.', 'fena-ecommerce'),
                max(1, (int) $this->get_setting('age_verification_minimum', '18'))
            ),
        ];
    }
}
