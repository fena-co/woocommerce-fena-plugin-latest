<?php

namespace FenaCommerceGateway;

/**
 * Facial age verification via Fena Age API (Didit behind the scenes).
 *
 * Merchant API key stays server-side. Checkout uses a short-lived client session
 * + result_token that is consumed before Pay by Bank.
 */
class AgeVerification
{
    public const META_VERIFIED = '_fena_age_verified';
    public const META_CHECK_ID = '_fena_age_check_id';
    public const META_PROVIDER = '_fena_age_provider';
    public const FIELD_CHECK_ID = 'fena_age_check_id';
    public const FIELD_RESULT_TOKEN = 'fena_age_result_token';

    /** Fena Age middleware (ngrok for local/dev). Not merchant-configurable. */
    private const API_BASE_URL = 'https://age-verification.dev-gcp.fena.co';

    /** GCP develop merchant key from Age API seed. */
    private const API_KEY = 'fena_age_LEiFsYc7CTk4x-sgsvtiXYwGQPusqpWK';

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
     * @param \WC_Payment_Gateway|null $gateway
     */
    public static function getApiBaseUrl($gateway = null)
    {
        return rtrim(self::API_BASE_URL, '/');
    }

    /**
     * @param \WC_Payment_Gateway|null $gateway
     */
    public static function getApiKey($gateway = null)
    {
        return self::API_KEY;
    }

    /**
     * @param \WC_Payment_Gateway|null $gateway
     */
    public static function isConfigured($gateway = null)
    {
        return self::getApiBaseUrl($gateway) !== '' && self::getApiKey($gateway) !== '';
    }

    /**
     * Public session poll (server-side) so checkout JS avoids browser CORS to ngrok.
     *
     * @return array{status?:string,check_id?:string,result_token?:string,error?:string}
     */
    public static function pollSession($gateway, $checkId, $clientToken)
    {
        $checkId = trim((string) $checkId);
        $clientToken = trim((string) $clientToken);
        if ($checkId === '' || $clientToken === '') {
            return ['error' => 'Missing age session.'];
        }

        $path = '/v1/age-checks/sessions/' . rawurlencode($checkId) . '?token=' . rawurlencode($clientToken);
        $response = self::request($gateway, 'GET', $path, null);
        if (isset($response['error'])) {
            return $response;
        }

        $check = isset($response['age_check']) && is_array($response['age_check'])
            ? $response['age_check']
            : [];

        return [
            'check_id'     => (string) ($check['id'] ?? $checkId),
            'status'       => (string) ($check['status'] ?? ''),
            'result_token' => (string) ($check['result_token'] ?? ''),
            'minimum_age'  => isset($check['minimum_age']) ? (int) $check['minimum_age'] : self::getMinimumAge($gateway),
            'estimated_age'=> isset($check['estimated_age']) ? $check['estimated_age'] : null,
        ];
    }

    /**
     * @return array{check_id?:string,result_token?:string,client_token?:string,verify_url?:string,status?:string,error?:string}
     */
    public static function startSession($gateway, array $identity = [])
    {
        if (!self::isConfigured($gateway)) {
            return ['error' => 'Age API is not configured in Fena settings.'];
        }

        $payload = array_filter([
            'minimum_age'  => self::getMinimumAge($gateway),
            'email'        => $identity['email'] ?? null,
            'phone'        => $identity['phone'] ?? null,
            'first_name'   => $identity['first_name'] ?? null,
            'last_name'    => $identity['last_name'] ?? null,
            'order_ref'    => $identity['order_ref'] ?? null,
            'external_ref' => $identity['external_ref'] ?? null,
            'customer_ref' => $identity['customer_ref'] ?? null,
        ], static function ($v) {
            return $v !== null && $v !== '';
        });

        $response = self::request($gateway, 'POST', '/v1/age-checks/sessions', $payload);
        if (isset($response['error'])) {
            return $response;
        }

        $check = isset($response['age_check']) && is_array($response['age_check'])
            ? $response['age_check']
            : [];

        return [
            'check_id'     => (string) ($check['id'] ?? ''),
            'status'       => (string) ($check['status'] ?? ''),
            'result_token' => (string) ($response['age_check']['result_token'] ?? $check['result_token'] ?? ''),
            'client_token' => (string) ($response['client_token'] ?? ''),
            'verify_url'   => (string) ($response['verify_url'] ?? ''),
            'reused_prior' => !empty($check['reused_prior']),
            'minimum_age'  => self::getMinimumAge($gateway),
        ];
    }

    /**
     * @param \WC_Payment_Gateway|null $gateway
     * @return true|string
     */
    public static function validateRequest($gateway = null)
    {
        $gateway = $gateway ?: self::gateway();
        if (!self::isEnabled($gateway)) {
            return true;
        }

        if (!self::isConfigured($gateway)) {
            return __('Age verification is enabled but not configured. Please contact the store.', 'fena-ecommerce-toolkit');
        }

        $checkId = self::readField(self::FIELD_CHECK_ID);
        $token   = self::readField(self::FIELD_RESULT_TOKEN);
        if ($checkId === '' || $token === '') {
            return __('Please verify your age before completing payment.', 'fena-ecommerce-toolkit');
        }

        $minAge = self::getMinimumAge($gateway);
        $response = self::request(
            $gateway,
            'POST',
            '/v1/age-checks/' . rawurlencode($checkId) . '/consume',
            ['result_token' => $token]
        );

        if (isset($response['error'])) {
            $msg = is_string($response['error']) ? $response['error'] : __('Age verification failed.', 'fena-ecommerce-toolkit');
            return $msg;
        }

        $check = isset($response['age_check']) && is_array($response['age_check'])
            ? $response['age_check']
            : [];
        $status = strtolower((string) ($check['status'] ?? ''));
        if ($status !== 'approved' && empty($response['ok'])) {
            return sprintf(
                /* translators: %d minimum age */
                __('You do not meet the %d age requirement. Please contact the shop owner for details.', 'fena-ecommerce-toolkit'),
                $minAge
            );
        }

        return true;
    }

    /**
     * @param \WC_Order $order
     * @param \WC_Payment_Gateway|null $gateway
     */
    public static function attachToOrder($order, $gateway = null)
    {
        if (!$order || !self::isEnabled($gateway)) {
            return;
        }

        $checkId = self::readField(self::FIELD_CHECK_ID);
        if ($checkId === '') {
            return;
        }

        $order->update_meta_data(self::META_VERIFIED, 'yes');
        $order->update_meta_data(self::META_CHECK_ID, $checkId);
        $order->update_meta_data(self::META_PROVIDER, 'didit');
        $order->add_order_note(
            esc_html__('FENA: Customer age verified (facial age estimation).', 'fena-ecommerce-toolkit'),
            0
        );
        $order->save();
    }

    /**
     * @param \WC_Payment_Gateway $gateway
     * @param string $method
     * @param string $path
     * @param array|null $jsonBody
     * @return array
     */
    private static function request($gateway, $method, $path, $jsonBody = null)
    {
        $base = self::getApiBaseUrl($gateway);
        $key  = self::getApiKey($gateway);
        $url  = $base . $path;

        $args = [
            'method'  => $method,
            'timeout' => 45,
            'headers' => [
                'X-Fena-Api-Key'               => $key,
                'Accept'                      => 'application/json',
                'User-Agent'                  => 'FenaWooAge/1.6.4',
                // ngrok free interstitial otherwise breaks server-to-server JSON calls.
                'ngrok-skip-browser-warning'  => 'true',
            ],
        ];
        if ($jsonBody !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($jsonBody);
        }

        $res = wp_remote_request($url, $args);
        if (is_wp_error($res)) {
            return ['error' => 'Age API unreachable: ' . $res->get_error_message()];
        }

        $code = (int) wp_remote_retrieve_response_code($res);
        $raw  = (string) wp_remote_retrieve_body($res);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $snippet = trim(wp_strip_all_tags(substr($raw, 0, 180)));
            return [
                'error' => sprintf(
                    'Invalid response from Age API (HTTP %d)%s',
                    $code,
                    $snippet !== '' ? ': ' . $snippet : ''
                ),
            ];
        }

        if ($code >= 400) {
            $message = isset($body['error']['message'])
                ? (string) $body['error']['message']
                : 'Age API request failed.';
            return ['error' => $message, 'status' => $code, 'body' => $body];
        }

        return $body;
    }

    private static function readField($key)
    {
        if (isset($_POST[$key])) {
            return sanitize_text_field(wp_unslash($_POST[$key]));
        }
        if (isset($_POST['paymentMethodData']) && is_array($_POST['paymentMethodData']) && isset($_POST['paymentMethodData'][$key])) {
            return sanitize_text_field(wp_unslash($_POST['paymentMethodData'][$key]));
        }
        if (isset($_POST['payment_data']) && is_array($_POST['payment_data'])) {
            foreach ($_POST['payment_data'] as $row) {
                if (is_array($row) && isset($row['key'], $row['value']) && $row['key'] === $key) {
                    return sanitize_text_field(wp_unslash((string) $row['value']));
                }
            }
        }
        return '';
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
