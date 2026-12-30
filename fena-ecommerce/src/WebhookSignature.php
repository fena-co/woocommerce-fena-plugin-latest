<?php

namespace FenaCommerceGateway;

/**
 * Verifies Fena webhook RSA-SHA256 signatures.
 *
 * Signature is over: "{timestamp}.{rawBody}"
 * Headers: X-Fena-Webhook-Timestamp, X-Fena-Webhook-Signature (v1=<base64>)
 */
class WebhookSignature
{
    public const TIMESTAMP_TOLERANCE_SECONDS = 300;

    public const PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAl/yrLt+Y57NgK7EgLod9
sz8fu1X4+4IJySLIslPHnuYmFT+UxAT1DD/7REvo6MKL88FbDxJElO22TzIWtk6I
SGr1E8VZIfBRy/2hQOHKevJFCdC/3RkWjInYe4Fqn2TORUZx9mpO2C87ZDhZgnHh
v90kzEHXUWAwWZU71opWJmpGq/QDg8Ghjd+xzAc+B9hQmICPJdUpENt8zPz9en52
8fR489Od19hAOl8kgEgl8V4MqwCRdgsA3O4b5A67mfxto7LyY2gsnqJ9CFszLxsc
o6FdEqrQ/1MPK1EIMv+6kDYkZqpBZWdfbERor5zWsEF5VoVG6OCSEsmMYhX+8lsy
PwIDAQAB
-----END PUBLIC KEY-----
PEM;

    /**
     * @param string               $rawBody Exact raw request body bytes as a string
     * @param array<string,string>|null $headers Optional header map; falls back to $_SERVER / getallheaders()
     */
    public static function verify($rawBody, $headers = null)
    {
        if (!is_string($rawBody) || $rawBody === '') {
            return false;
        }

        $headers = self::normalizeHeaders($headers);
        $timestamp = self::header($headers, 'X-Fena-Webhook-Timestamp');
        $signatureHeader = self::header($headers, 'X-Fena-Webhook-Signature');

        if ($timestamp === '' || !ctype_digit($timestamp)) {
            return false;
        }

        $ts = (int) $timestamp;
        if (abs(time() - $ts) > self::TIMESTAMP_TOLERANCE_SECONDS) {
            return false;
        }

        if (strpos($signatureHeader, 'v1=') !== 0) {
            return false;
        }

        $signature = substr($signatureHeader, 3);
        if ($signature === '') {
            return false;
        }

        $binary = base64_decode($signature, true);
        if ($binary === false || $binary === '') {
            return false;
        }

        $payload = $timestamp . '.' . $rawBody;
        $result = openssl_verify($payload, $binary, self::PUBLIC_KEY, OPENSSL_ALGO_SHA256);

        return $result === 1;
    }

    /**
     * @param array<string,string>|null $headers
     *
     * @return array<string,string>
     */
    private static function normalizeHeaders($headers)
    {
        $out = [];

        if (is_array($headers)) {
            foreach ($headers as $key => $value) {
                if (is_string($key) && (is_string($value) || is_numeric($value))) {
                    $out[strtolower($key)] = (string) $value;
                }
            }
        }

        if (function_exists('getallheaders')) {
            $all = getallheaders();
            if (is_array($all)) {
                foreach ($all as $key => $value) {
                    if (is_string($key) && !isset($out[strtolower($key)])) {
                        $out[strtolower($key)] = (string) $value;
                    }
                }
            }
        }

        foreach ($_SERVER as $key => $value) {
            if (strpos($key, 'HTTP_') !== 0 || !is_string($value)) {
                continue;
            }
            $name = strtolower(str_replace('_', '-', substr($key, 5)));
            if (!isset($out[$name])) {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    /**
     * @param array<string,string> $headers
     * @param string               $name
     *
     * @return string
     */
    private static function header(array $headers, $name)
    {
        $key = strtolower($name);

        return isset($headers[$key]) ? trim((string) $headers[$key]) : '';
    }
}
