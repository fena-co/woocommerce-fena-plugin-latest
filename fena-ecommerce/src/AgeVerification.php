<?php

namespace FenaCommerceGateway;

/**
 * Self-declared date-of-birth age gate for Fena checkout (Plan A).
 *
 * Admin can enable verification and set a minimum age (default 18).
 * DOB is validated server-side and stored on the order as meta only.
 */
class AgeVerification
{
    public const META_DOB = '_fena_customer_dob';
    public const META_VERIFIED = '_fena_age_verified';
    public const FIELD_DOB = 'fena_date_of_birth';

    /**
     * @param \WC_Payment_Gateway|null $gateway
     */
    public static function isEnabled($gateway = null)
    {
        $gateway = $gateway ?: self::gateway();
        if (!$gateway) {
            return false;
        }

        return $gateway->get_option('age_verification_enabled', 'no') === 'yes';
    }

    /**
     * @param \WC_Payment_Gateway|null $gateway
     */
    public static function getMinimumAge($gateway = null)
    {
        $gateway = $gateway ?: self::gateway();
        $raw = $gateway ? $gateway->get_option('age_verification_minimum', '18') : '18';
        $age = (int) $raw;
        if ($age < 1) {
            $age = 18;
        }
        if ($age > 120) {
            $age = 120;
        }

        return $age;
    }

    /**
     * Normalize a DOB string to Y-m-d, or null if invalid.
     *
     * @param mixed $raw
     * @return string|null
     */
    public static function parseDob($raw)
    {
        if (!is_string($raw) && !is_numeric($raw)) {
            return null;
        }

        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }

        // Prefer strict Y-m-d from <input type="date">.
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m)) {
            $y = (int) $m[1];
            $mo = (int) $m[2];
            $d = (int) $m[3];
            if (!checkdate($mo, $d, $y)) {
                return null;
            }
            return sprintf('%04d-%02d-%02d', $y, $mo, $d);
        }

        try {
            $tz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);
            if (!$dt) {
                $dt = new \DateTimeImmutable($raw, $tz);
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
                return null;
            }
            return $dt->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @param string $dobYmd Y-m-d
     * @param int $minimumAge
     */
    public static function isOldEnough($dobYmd, $minimumAge)
    {
        $dob = self::parseDob($dobYmd);
        if ($dob === null) {
            return false;
        }

        try {
            $tz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
            $birth = new \DateTimeImmutable($dob, $tz);
            $today = new \DateTimeImmutable('today', $tz);
            if ($birth > $today) {
                return false;
            }
            $age = (int) $birth->diff($today)->y;
            return $age >= (int) $minimumAge;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Read DOB from classic POST or Blocks paymentMethodData.
     *
     * @return string Raw DOB input (may be empty)
     */
    public static function readDobFromRequest()
    {
        // Classic checkout.
        if (isset($_POST[self::FIELD_DOB])) {
            return sanitize_text_field(wp_unslash($_POST[self::FIELD_DOB]));
        }

        // Blocks / Store API often nests payment method data.
        if (isset($_POST['payment_method']) && is_string($_POST['payment_method'])) {
            // no-op; keep scanning
        }

        if (isset($_POST['paymentMethodData']) && is_array($_POST['paymentMethodData']) && isset($_POST['paymentMethodData'][self::FIELD_DOB])) {
            return sanitize_text_field(wp_unslash($_POST['paymentMethodData'][self::FIELD_DOB]));
        }

        // Some WC versions flatten paymentMethodData keys onto POST.
        foreach ([self::FIELD_DOB, 'payment_data'] as $key) {
            if ($key === 'payment_data' && isset($_POST['payment_data']) && is_array($_POST['payment_data'])) {
                foreach ($_POST['payment_data'] as $row) {
                    if (is_array($row) && isset($row['key'], $row['value']) && $row['key'] === self::FIELD_DOB) {
                        return sanitize_text_field(wp_unslash((string) $row['value']));
                    }
                }
            }
        }

        return '';
    }

    /**
     * Validate request DOB when feature enabled.
     *
     * @param \WC_Payment_Gateway|null $gateway
     * @return true|string True on success, or error message for the shopper
     */
    public static function validateRequest($gateway = null)
    {
        $gateway = $gateway ?: self::gateway();
        if (!self::isEnabled($gateway)) {
            return true;
        }

        $minimum = self::getMinimumAge($gateway);
        $raw = self::readDobFromRequest();
        $dob = self::parseDob($raw);

        if ($dob === null) {
            return __('Please enter a valid date of birth.', 'fena-ecommerce-toolkit');
        }

        $tz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
        try {
            $birth = new \DateTimeImmutable($dob, $tz);
            $today = new \DateTimeImmutable('today', $tz);
            if ($birth > $today) {
                return __('Date of birth cannot be in the future.', 'fena-ecommerce-toolkit');
            }
        } catch (\Throwable $e) {
            return __('Please enter a valid date of birth.', 'fena-ecommerce-toolkit');
        }

        if (!self::isOldEnough($dob, $minimum)) {
            return sprintf(
                /* translators: %d minimum age */
                __('You must be at least %d years old to use this payment method.', 'fena-ecommerce-toolkit'),
                $minimum
            );
        }

        return true;
    }

    /**
     * Persist DOB + verified flag on the order (meta only; no DOB in notes).
     *
     * @param \WC_Order $order
     * @param \WC_Payment_Gateway|null $gateway
     */
    public static function attachToOrder($order, $gateway = null)
    {
        if (!$order || !self::isEnabled($gateway)) {
            return;
        }

        $dob = self::parseDob(self::readDobFromRequest());
        if ($dob === null) {
            return;
        }

        $order->update_meta_data(self::META_DOB, $dob);
        $order->update_meta_data(self::META_VERIFIED, 'yes');
        $order->add_order_note(
            esc_html__('FENA: Customer age verified (self-declared date of birth).', 'fena-ecommerce-toolkit'),
            0
        );
        $order->save();
    }

    /**
     * @return \WC_Payment_Gateway|null
     */
    private static function gateway()
    {
        if (!function_exists('WC') || !WC()->payment_gateways()) {
            return null;
        }
        $gateways = WC()->payment_gateways()->payment_gateways();
        return isset($gateways['fena_payment']) ? $gateways['fena_payment'] : null;
    }
}
