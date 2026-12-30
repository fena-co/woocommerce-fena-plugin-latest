<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).

namespace FenaCommerceGateway;

/**
 * Detect shopper presentment currency when multi-currency switchers are active.
 *
 * EU Banks Update: presentment currency drives which receiver bank is used
 * (GBP / EUR / SEK / CZK / RON / PLN / HUF / DKK) — not a single shared account.
 *
 * Many switchers only change displayed prices; this helper prefers the switcher's
 * active currency, falls back to cart / WooCommerce, and can sync the order so
 * payment routing matches what the customer saw.
 */
class PresentmentCurrency
{
    /**
     * Register checkout hooks that keep order currency aligned with the switcher.
     */
    public static function registerHooks(): void
    {
        add_action('woocommerce_checkout_create_order', [self::class, 'syncOrderOnCreate'], 20, 1);
        add_action('woocommerce_checkout_update_order_meta', [self::class, 'syncOrderOnMeta'], 20, 1);
        add_action('woocommerce_store_api_checkout_update_order_meta', [self::class, 'syncOrderOnCreate'], 20, 1);
    }

    /**
     * Active presentment currency (cart / WooCommerce first, then CURCY / WOOCS / Aelia).
     *
     * Cart and store currency win over switcher singletons: installed switchers often
     * report a stale default (e.g. GBP) while checkout totals are already in EUR.
     */
    public static function getActive(): string
    {
        $candidates = self::candidates();

        return $candidates[0] ?? 'GBP';
    }

    /**
     * Unique currency codes from cart, WooCommerce, and known switchers (best-first).
     *
     * @return string[]
     */
    public static function candidates(): array
    {
        $found = [];

        if (function_exists('WC')) {
            $wc = WC();
            if ($wc && isset($wc->cart) && $wc->cart && method_exists($wc->cart, 'get_currency')) {
                $cartCurrency = strtoupper(trim((string) $wc->cart->get_currency()));
                if ($cartCurrency !== '') {
                    $found[] = $cartCurrency;
                }
            }
        }

        if (function_exists('get_woocommerce_currency')) {
            $storeCurrency = strtoupper(trim((string) get_woocommerce_currency()));
            if ($storeCurrency !== '') {
                $found[] = $storeCurrency;
            }
        }

        $switcher = strtoupper(trim(self::fromSwitcher()));
        if ($switcher !== '') {
            $found[] = $switcher;
        }

        $found = array_values(array_unique($found));

        return $found !== [] ? $found : ['GBP'];
    }

    /**
     * Currency to charge / route for an order.
     *
     * Prefers the currency already on the order (what WooCommerce charged), then
     * falls back to getActive(). Only overwrites the order when a switcher reports
     * a different currency AND that currency appears in candidates() (avoid stale defaults).
     *
     * @param \WC_Order $order
     */
    public static function resolveForOrder($order): string
    {
        $onOrder = strtoupper(trim((string) $order->get_currency()));
        if ($onOrder === '') {
            $onOrder = 'GBP';
        }

        $active = self::getActive();
        $switcher = strtoupper(trim(self::fromSwitcher()));

        // Sync only when the switcher explicitly reports a currency that differs from the order.
        if ($switcher !== '' && $switcher !== $onOrder && in_array($switcher, self::candidates(), true)) {
            // Prefer order currency when it already matches cart/store (first candidates).
            $preferred = self::candidates()[0] ?? $active;
            if ($preferred !== $onOrder) {
                self::applyToOrder($order, $preferred);
                return $preferred;
            }
        }

        return $onOrder !== '' ? $onOrder : $active;
    }

    /**
     * @param \WC_Order $order
     */
    public static function syncOrderOnCreate($order): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }

        if (!self::hasSwitcher()) {
            return;
        }

        $active = self::getActive();
        if ($active === '') {
            return;
        }

        if (strtoupper((string) $order->get_currency()) !== $active) {
            self::applyToOrder($order, $active);
        }
    }

    /**
     * Classic checkout meta update (HPOS-safe via WC_Order API).
     *
     * @param int $order_id
     */
    public static function syncOrderOnMeta($order_id): void
    {
        if (!self::hasSwitcher()) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        $active = self::getActive();
        if ($active === '') {
            return;
        }

        if (strtoupper((string) $order->get_currency()) !== $active) {
            self::applyToOrder($order, $active);
        }
    }

    /**
     * @param \WC_Order $order
     * @param string    $currency
     */
    public static function applyToOrder($order, string $currency): void
    {
        $currency = strtoupper(trim($currency));
        if ($currency === '') {
            return;
        }

        $order->set_currency($currency);
        $order->save();
    }

    public static function hasSwitcher(): bool
    {
        if (class_exists('WOOMULTI_CURRENCY_Data', false)) {
            return true;
        }

        if (class_exists('WOOMULTI_CURRENCY_F_Data', false)) {
            return true;
        }

        if (isset($GLOBALS['WOOCS']) && is_object($GLOBALS['WOOCS'])) {
            return true;
        }

        if (class_exists('Aelia\\WC\\CurrencySwitcher\\WC_Aelia_CurrencySwitcher', false)) {
            return true;
        }

        if (function_exists('wmc_get_currency')) {
            return true;
        }

        return false;
    }

    /**
     * Read currency from known switcher APIs when present.
     */
    private static function fromSwitcher(): string
    {
        // CURCY / VillaTheme Multi Currency (pro).
        if (class_exists('WOOMULTI_CURRENCY_Data', false)) {
            try {
                $wmc = \WOOMULTI_CURRENCY_Data::get_ins();
                if (is_object($wmc) && method_exists($wmc, 'get_current_currency')) {
                    $code = (string) $wmc->get_current_currency();
                    if ($code !== '') {
                        return $code;
                    }
                }
            } catch (\Throwable $e) {
                // Fall through to other detectors.
            }
        }

        // CURCY free variant.
        if (class_exists('WOOMULTI_CURRENCY_F_Data', false)) {
            try {
                $wmc = \WOOMULTI_CURRENCY_F_Data::get_ins();
                if (is_object($wmc) && method_exists($wmc, 'get_current_currency')) {
                    $code = (string) $wmc->get_current_currency();
                    if ($code !== '') {
                        return $code;
                    }
                }
            } catch (\Throwable $e) {
                // Fall through.
            }
        }

        if (function_exists('wmc_get_currency')) {
            $code = (string) wmc_get_currency();
            if ($code !== '') {
                return $code;
            }
        }

        // WOOCS (Realmag777).
        if (isset($GLOBALS['WOOCS']) && is_object($GLOBALS['WOOCS'])) {
            $woocs = $GLOBALS['WOOCS'];
            if (!empty($woocs->current_currency)) {
                return (string) $woocs->current_currency;
            }
            if (method_exists($woocs, 'get_woocommerce_currency')) {
                $code = (string) $woocs->get_woocommerce_currency();
                if ($code !== '') {
                    return $code;
                }
            }
        }

        // Aelia Currency Switcher.
        if (class_exists('Aelia\\WC\\CurrencySwitcher\\WC_Aelia_CurrencySwitcher', false)
            && method_exists('Aelia\\WC\\CurrencySwitcher\\WC_Aelia_CurrencySwitcher', 'instance')
        ) {
            try {
                $aelia = \Aelia\WC\CurrencySwitcher\WC_Aelia_CurrencySwitcher::instance();
                if (is_object($aelia) && method_exists($aelia, 'get_selected_currency')) {
                    $code = (string) $aelia->get_selected_currency();
                    if ($code !== '') {
                        return $code;
                    }
                }
            } catch (\Throwable $e) {
                // Fall through.
            }
        }

        return '';
    }
}
