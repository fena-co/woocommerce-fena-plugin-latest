<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).

namespace FenaCommerceGateway;

/**
 * Currency / bank-account helpers for EU + UK payments.
 *
 * EU Banks Update: per-currency receiver bank selection and availability checks.
 * See plugin-integration.md: currency map, absent currency = GBP, no GBP fallback at checkout.
 */
class BankAccountHelper
{
    public const MODE_UK   = 'uk';
    public const MODE_EUR  = 'eur';
    public const MODE_AUTO = 'auto';

    /** Currencies configurable in admin. */
    public const ADMIN_CURRENCIES = ['GBP', 'EUR', 'SEK', 'CZK', 'RON', 'PLN', 'HUF', 'DKK'];

    /** European presentment currencies, each with its own receiver bank. */
    public const EU_CURRENCIES = ['EUR', 'SEK', 'CZK', 'RON', 'PLN', 'HUF', 'DKK'];

    /** Supported presentment currencies (allowlist from Fena docs). */
    public const SUPPORTED_CURRENCIES = ['GBP', 'EUR', 'SEK', 'CZK', 'RON', 'PLN', 'HUF', 'DKK'];

    /**
     * Absent currency means GBP (legacy UK accounts omit the key).
     *
     * @param array $account
     */
    public static function normalizeCurrency(array $account): string
    {
        $currency = isset($account['currency']) ? strtoupper(trim((string) $account['currency'])) : '';
        return $currency !== '' ? $currency : 'GBP';
    }

    /**
     * Human-readable bank label for admin dropdowns.
     *
     * @param array $account
     */
    public static function formatLabel(array $account): string
    {
        $name = isset($account['name']) && $account['name'] !== ''
            ? (string) $account['name']
            : 'Unnamed account';

        $currency = self::normalizeCurrency($account);
        $type     = isset($account['identificationType']) ? (string) $account['identificationType'] : '';
        $parts    = [$name];

        if ($type === 'SORT_CODE_ACCOUNT_NUMBER') {
            $sort = isset($account['sortCode']) ? preg_replace('/\D+/', '', (string) $account['sortCode']) : '';
            if (strlen($sort) === 6) {
                $parts[] = substr($sort, 0, 2) . '-' . substr($sort, 2, 2) . '-' . substr($sort, 4, 2);
            }
            $acct = isset($account['accountNumber']) ? (string) $account['accountNumber'] : '';
            if ($acct !== '') {
                $parts[] = '····' . substr($acct, -4);
            }
        } else {
            $country = isset($account['countryCode']) ? strtoupper((string) $account['countryCode']) : '';
            if ($country !== '') {
                $parts[] = $country;
            }
            $parts[] = $currency;
        }

        $label = implode(' · ', array_filter($parts));

        if (!empty($account['isSandbox']) || strtolower($name) === 'sandbox') {
            $label .= ' (Sandbox)';
        }

        return $label;
    }

    /**
     * @param \WC_Payment_Gateway $gateway
     */
    public static function getMode($gateway): string
    {
        $mode = (string) $gateway->get_option('currency_mode', self::MODE_UK);
        if (!in_array($mode, [self::MODE_UK, self::MODE_EUR, self::MODE_AUTO], true)) {
            return self::MODE_UK;
        }
        return $mode;
    }

    /**
     * Currency → bank account id map. Migrates legacy selected_bankId once.
     *
     * @param \WC_Payment_Gateway $gateway
     * @return array<string,string>
     */
    public static function getBankAccountsMap($gateway): array
    {
        $raw = $gateway->get_option('bank_accounts', '');
        $map = [];

        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $currency => $id) {
                    $currency = strtoupper((string) $currency);
                    $id       = trim((string) $id);
                    if ($currency !== '' && $id !== '') {
                        $map[$currency] = $id;
                    }
                }
            }
        }

        // Prefer explicit per-currency fields if present (admin form).
        foreach (self::ADMIN_CURRENCIES as $currency) {
            $id = trim((string) $gateway->get_option('bank_account_' . strtolower($currency), ''));
            if ($id !== '') {
                $map[$currency] = $id;
            }
        }

        // Legacy scalar → GBP (doc migration).
        if ($map === []) {
            $legacy = trim((string) $gateway->get_option('selected_bankId', ''));
            if ($legacy !== '') {
                $map['GBP'] = $legacy;
            }
        }

        return $map;
    }

    /**
     * Build the currency → bank account JSON map for persistence.
     *
     * @param array<string,string> $accounts
     */
    public static function buildMapJson(array $accounts): string
    {
        $map = [];
        foreach (self::ADMIN_CURRENCIES as $currency) {
            $id = isset($accounts[$currency]) ? trim((string) $accounts[$currency]) : '';
            if ($id !== '') {
                $map[$currency] = $id;
            }
        }
        return wp_json_encode($map);
    }

    /**
     * Enabled currencies saved by the checkbox cards. Existing installs fall
     * back to currencies that already have a configured receiver bank.
     *
     * @param \WC_Payment_Gateway $gateway
     * @return string[]
     */
    public static function getEnabledCurrencies($gateway): array
    {
        $raw = $gateway->get_option('enabled_currencies', '');
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return array_values(array_intersect(
                    self::SUPPORTED_CURRENCIES,
                    array_map('strtoupper', array_map('strval', $decoded))
                ));
            }
        }

        return array_values(array_intersect(
            self::SUPPORTED_CURRENCIES,
            array_keys(self::getBankAccountsMap($gateway))
        ));
    }

    /**
     * Presentment currency to send on create-payment, or null if the gateway should not be offered.
     * Each supported currency uses its own receiver bank.
     *
     * @param string $mode
     * @param string $orderCurrency
     */
    public static function resolvePaymentCurrency(string $mode, string $orderCurrency): ?string
    {
        $cur = strtoupper(trim($orderCurrency));
        if ($cur === '') {
            $cur = 'GBP';
        }

        switch ($mode) {
            case self::MODE_UK:
                return $cur === 'GBP' ? 'GBP' : null;
            case self::MODE_EUR:
                return self::isEuPresentmentCurrency($cur) ? $cur : null;
            case self::MODE_AUTO:
                if ($cur === 'GBP' || self::isEuPresentmentCurrency($cur)) {
                    return $cur;
                }
                return null;
            default:
                return $cur === 'GBP' ? 'GBP' : null;
        }
    }

    /**
     * Which configured receiver bank to send as bankAccount.
     *
     * @param string $mode
     * @param string $orderCurrency
     */
    public static function resolveBankCurrency(string $mode, string $orderCurrency): ?string
    {
        $payment = self::resolvePaymentCurrency($mode, $orderCurrency);
        if ($payment === null) {
            return null;
        }

        return $payment;
    }

    public static function isEuPresentmentCurrency(string $currency): bool
    {
        return in_array(strtoupper(trim($currency)), self::EU_CURRENCIES, true);
    }

    /**
     * Bank account id for the exact payment currency. Never falls back to another currency.
     *
     * @param array<string,string> $map
     * @param string               $bankCurrency
     */
    public static function resolveBankAccountId(array $map, string $bankCurrency): ?string
    {
        $cur = strtoupper($bankCurrency);
        if (!isset($map[$cur]) || $map[$cur] === '') {
            return null;
        }
        return (string) $map[$cur];
    }

    /**
     * Whether gateway should show for the given presentment currency.
     *
     * @param \WC_Payment_Gateway $gateway
     * @param string              $orderCurrency
     */
    public static function isAvailableForCurrency($gateway, string $orderCurrency): bool
    {
        $currency = strtoupper(trim($orderCurrency));
        if ($currency === '') {
            $currency = 'GBP';
        }
        if (!in_array($currency, self::getEnabledCurrencies($gateway), true)) {
            return false;
        }

        $mode = self::getMode($gateway);
        $bank = self::resolveBankCurrency($mode, $currency);
        if ($bank === null) {
            return false;
        }

        $map = self::getBankAccountsMap($gateway);
        return self::resolveBankAccountId($map, $bank) !== null;
    }
}
