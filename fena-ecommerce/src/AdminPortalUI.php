<?php
// EU Banks Update 1.5.7 — TortoiseSVN touch (no webhook RSA in this package).

namespace FenaCommerceGateway;

/**
 * Admin settings UI for the Fena gateway.
 *
 * EU Banks Update: bank-account selectors / mode for per-currency EU + UK banks.
 * TEMP: Card / Checkout may still appear as settings but are forced off at checkout.
 */
class AdminPortalUI
{
    /**
     * Render the Fena gateway settings screen.
     *
     * @param \WC_Payment_Gateway $gateway
     */
    public static function get($gateway)
    {
        $plugin_url   = plugin_dir_url(dirname(__FILE__, 1));
        $webhook_url  = home_url('/wc-api/fena', 'https');
        $redirect_url = wc_get_endpoint_url('order-received', '', wc_get_checkout_url());
        $logo_url     = $plugin_url . 'assets/bank-payment.svg';
        $support_mail = 'mailto:support@fena.co?subject=' . rawurlencode('WooCommerce Plugin Support Request') . '&body=' . rawurlencode("Hi Fena Support,\n\nI need help with the WooCommerce Fena plugin.\n\nStore URL: " . home_url('/') . "\n\n");

        $enabled             = $gateway->get_option('enabled', 'no') === 'yes';
        $terminal_id         = (string) $gateway->get_option('terminal_id', '');
        $terminal_secret     = (string) $gateway->get_option('terminal_secret', '');
        $title               = (string) $gateway->get_option('title', 'Pay with Fena');
        $description         = (string) $gateway->get_option('description', 'Pay via Fena using your bank, card, or all-in-one checkout.');
        $pay_by_bank         = $gateway->get_option('pay_by_bank', 'yes') === 'yes';
        $pay_by_card         = $gateway->get_option('pay_by_card', 'no') === 'yes';
        $fena_checkout       = $gateway->get_option('fena_checkout', 'no') === 'yes';
        $enable_logging      = $gateway->get_option('enable_logging', 'no') === 'yes';
        $age_verification_enabled = $gateway->get_option('age_verification_enabled', 'no') === 'yes';
        $age_verification_minimum = (int) $gateway->get_option('age_verification_minimum', '18');
        if ($age_verification_minimum < 1) {
            $age_verification_minimum = 18;
        }
        $currency_mode       = BankAccountHelper::getMode($gateway);
        $bank_accounts_json  = (string) $gateway->get_option('bank_accounts', '');
        $enabled_json        = (string) $gateway->get_option('enabled_currencies', '');
        $legacy_bank_id      = (string) $gateway->get_option('selected_bankId', '');
        $legacy_bank_name    = (string) $gateway->get_option('selected_bank', '');
        $bank_ids            = [];
        $bank_names          = [];
        $currency_meta       = [
            'GBP' => ['name' => 'British Pound', 'region' => 'United Kingdom'],
            'EUR' => ['name' => 'Euro', 'region' => 'Eurozone'],
            'SEK' => ['name' => 'Swedish Krona', 'region' => 'Sweden'],
            'CZK' => ['name' => 'Czech Koruna', 'region' => 'Czech Republic'],
            'RON' => ['name' => 'Romanian Leu', 'region' => 'Romania'],
            'PLN' => ['name' => 'Polish Złoty', 'region' => 'Poland'],
            'HUF' => ['name' => 'Hungarian Forint', 'region' => 'Hungary'],
            'DKK' => ['name' => 'Danish Krone', 'region' => 'Denmark'],
        ];

        foreach (BankAccountHelper::ADMIN_CURRENCIES as $currency) {
            $key = strtolower($currency);
            $bank_ids[$currency] = (string) $gateway->get_option('bank_account_' . $key, '');
            $bank_names[$currency] = (string) $gateway->get_option('bank_account_' . $key . '_name', '');
        }

        $saved_map = json_decode($bank_accounts_json, true);
        if (is_array($saved_map)) {
            foreach (BankAccountHelper::ADMIN_CURRENCIES as $currency) {
                if ($bank_ids[$currency] === '' && !empty($saved_map[$currency])) {
                    $bank_ids[$currency] = (string) $saved_map[$currency];
                }
            }
        }

        // Migrate display defaults from legacy single bank.
        if ($bank_ids['GBP'] === '' && $legacy_bank_id !== '') {
            $bank_ids['GBP'] = $legacy_bank_id;
            $bank_names['GBP'] = $legacy_bank_name !== '' ? $legacy_bank_name : $legacy_bank_id;
        }
        if ($bank_accounts_json === '') {
            $bank_accounts_json = BankAccountHelper::buildMapJson($bank_ids);
        }

        $enabled_currencies = BankAccountHelper::getEnabledCurrencies($gateway);
        if ($enabled_currencies === []) {
            $enabled_currencies = $currency_mode === BankAccountHelper::MODE_EUR ? ['EUR'] : ['GBP'];
        }
        if ($enabled_json === '') {
            $enabled_json = wp_json_encode($enabled_currencies);
        }

        $field = static function ($key) use ($gateway) {
            return esc_attr($gateway->get_field_key($key));
        };
        ?>
        <div class="fena-admin" id="fena-admin-settings">
            <div class="fena-admin-hero">
                <div class="fena-admin-hero__brand">
                    <div class="fena-admin-hero__mark">
                        <img src="<?php echo esc_url($logo_url); ?>" alt="Fena" />
                    </div>
                    <div>
                        <h2 class="fena-admin-hero__title"><?php echo esc_html__('Fena Payments', 'fena'); ?></h2>
                        <p class="fena-admin-hero__sub"><?php echo esc_html__('Connect your Fena terminal and assign a receiver bank to every currency you want to accept.', 'fena'); ?></p>
                    </div>
                </div>
                <div class="fena-admin-hero__actions">
                    <a class="fena-btn fena-btn--ghost" href="<?php echo esc_url($support_mail); ?>">
                        <?php echo esc_html__('Need help? Create a support ticket', 'fena'); ?>
                    </a>
                </div>
            </div>

            <div class="fena-card">
                <div class="fena-card__header">
                    <div>
                        <h3 class="fena-card__title"><?php echo esc_html__('Store endpoints', 'fena'); ?></h3>
                        <p class="fena-card__desc"><?php echo esc_html__('Add these URLs in your Fena dashboard. Copy them exactly as shown.', 'fena'); ?></p>
                    </div>
                </div>
                <div class="fena-card__body">
                    <div class="fena-url-grid">
                        <div class="fena-url-item">
                            <div class="fena-url-item__label">
                                <span><?php echo esc_html__('Webhook URL', 'fena'); ?></span>
                                <button type="button" class="fena-btn fena-btn--outline fena-btn--sm fena-copy-btn" data-copy="<?php echo esc_attr($webhook_url); ?>">
                                    <?php echo esc_html__('Copy', 'fena'); ?>
                                </button>
                            </div>
                            <pre class="fena-url-item__value"><?php echo esc_html($webhook_url); ?></pre>
                        </div>
                        <div class="fena-url-item">
                            <div class="fena-url-item__label">
                                <span><?php echo esc_html__('Redirect URL', 'fena'); ?></span>
                                <button type="button" class="fena-btn fena-btn--outline fena-btn--sm fena-copy-btn" data-copy="<?php echo esc_attr($redirect_url); ?>">
                                    <?php echo esc_html__('Copy', 'fena'); ?>
                                </button>
                            </div>
                            <pre class="fena-url-item__value"><?php echo esc_html($redirect_url); ?></pre>
                        </div>
                    </div>
                </div>
            </div>

            <div class="fena-card">
                <div class="fena-card__header">
                    <div>
                        <h3 class="fena-card__title"><?php echo esc_html__('Terminal credentials', 'fena'); ?></h3>
                        <p class="fena-card__desc"><?php echo esc_html__('Validate your Integration ID and Secret to load verified receiver bank accounts (including Sandbox).', 'fena'); ?></p>
                    </div>
                </div>
                <div class="fena-card__body">
                    <div class="fena-field-grid">
                        <div class="fena-field">
                            <label for="<?php echo $field('terminal_id'); ?>"><?php echo esc_html__('Integration ID', 'fena'); ?></label>
                            <input type="text" name="<?php echo $field('terminal_id'); ?>" id="<?php echo $field('terminal_id'); ?>" value="<?php echo esc_attr($terminal_id); ?>" autocomplete="off" />
                        </div>
                        <div class="fena-field">
                            <label for="<?php echo $field('terminal_secret'); ?>"><?php echo esc_html__('Integration Secret', 'fena'); ?></label>
                            <input type="password" name="<?php echo $field('terminal_secret'); ?>" id="<?php echo $field('terminal_secret'); ?>" value="<?php echo esc_attr($terminal_secret); ?>" autocomplete="off" />
                        </div>
                        <div class="fena-field fena-field--full">
                            <div class="fena-validate-row">
                                <button type="button" class="fena-btn fena-btn--primary" id="fena-validate-terminals">
                                    <span class="fena-btn__spinner" aria-hidden="true"></span>
                                    <span class="fena-btn__label"><?php echo esc_html__('Validate terminals & fetch banks', 'fena'); ?></span>
                                </button>
                                <div class="fena-status" id="fena-validate-status" role="status" aria-live="polite"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="fena-card">
                <div class="fena-card__header">
                    <div>
                        <h3 class="fena-card__title"><?php echo esc_html__('Currency & receiver banks', 'fena'); ?></h3>
                        <p class="fena-card__desc"><?php echo esc_html__('Enable each currency you accept and assign its matching receiver bank. Checkout uses the order currency to select the exact bank.', 'fena'); ?></p>
                    </div>
                </div>
                <div class="fena-card__body">
                    <div class="fena-modes" role="radiogroup" aria-label="<?php echo esc_attr__('Currency mode', 'fena'); ?>">
                        <label class="fena-mode">
                            <input type="radio" name="<?php echo $field('currency_mode'); ?>" id="fena_mode_uk" value="uk" <?php checked($currency_mode, 'uk'); ?> />
                            <span class="fena-mode__body">
                                <strong><?php echo esc_html__('UK only (GBP)', 'fena'); ?></strong>
                                <span><?php echo esc_html__('Accept enabled GBP payments only.', 'fena'); ?></span>
                            </span>
                        </label>
                        <label class="fena-mode">
                            <input type="radio" name="<?php echo $field('currency_mode'); ?>" id="fena_mode_eur" value="eur" <?php checked($currency_mode, 'eur'); ?> />
                            <span class="fena-mode__body">
                                <strong><?php echo esc_html__('European currencies', 'fena'); ?></strong>
                                <span><?php echo esc_html__('Accept the enabled European currencies below.', 'fena'); ?></span>
                            </span>
                        </label>
                        <label class="fena-mode">
                            <input type="radio" name="<?php echo $field('currency_mode'); ?>" id="fena_mode_auto" value="auto" <?php checked($currency_mode, 'auto'); ?> />
                            <span class="fena-mode__body">
                                <strong><?php echo esc_html__('Auto (order currency)', 'fena'); ?></strong>
                                <span><?php echo esc_html__('Match every order currency to its own receiver bank.', 'fena'); ?></span>
                            </span>
                        </label>
                    </div>

                    <div class="fena-currency-groups">
                        <section class="fena-currency-group" id="fena-group-gbp">
                            <div class="fena-currency-group__header">
                                <strong><?php echo esc_html__('UK bank', 'fena'); ?></strong>
                            </div>
                            <div class="fena-currency-grid fena-currency-grid--gbp">
                                <?php self::renderCurrencyCard('GBP', $currency_meta['GBP'], $bank_ids, $bank_names, $enabled_currencies); ?>
                            </div>
                        </section>

                        <section class="fena-currency-group" id="fena-group-eu">
                            <div class="fena-currency-group__header">
                                <strong><?php echo esc_html__('European banks', 'fena'); ?></strong>
                            </div>
                            <div class="fena-currency-grid">
                                <?php foreach (BankAccountHelper::EU_CURRENCIES as $currency) : ?>
                                    <?php self::renderCurrencyCard($currency, $currency_meta[$currency], $bank_ids, $bank_names, $enabled_currencies); ?>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    </div>

                    <input type="hidden" name="<?php echo $field('enabled_currencies'); ?>" id="<?php echo $field('enabled_currencies'); ?>" value="<?php echo esc_attr($enabled_json); ?>" />
                    <?php foreach (BankAccountHelper::ADMIN_CURRENCIES as $currency) : ?>
                        <?php $key = strtolower($currency); ?>
                        <input type="hidden" name="<?php echo $field('bank_account_' . $key); ?>" id="<?php echo $field('bank_account_' . $key); ?>" value="<?php echo esc_attr($bank_ids[$currency]); ?>" />
                        <input type="hidden" name="<?php echo $field('bank_account_' . $key . '_name'); ?>" id="<?php echo $field('bank_account_' . $key . '_name'); ?>" value="<?php echo esc_attr($bank_names[$currency]); ?>" />
                    <?php endforeach; ?>
                    <input type="hidden" name="<?php echo $field('bank_accounts'); ?>" id="<?php echo $field('bank_accounts'); ?>" value="<?php echo esc_attr($bank_accounts_json); ?>" />
                    <input type="hidden" name="<?php echo $field('selected_bank'); ?>" id="<?php echo $field('selected_bank'); ?>" value="<?php echo esc_attr($legacy_bank_name); ?>" />
                    <input type="hidden" name="<?php echo $field('selected_bankId'); ?>" id="<?php echo $field('selected_bankId'); ?>" value="<?php echo esc_attr($legacy_bank_id); ?>" />
                    <input type="hidden" name="<?php echo $field('dropdown'); ?>" id="<?php echo $field('dropdown'); ?>" value="" />
                </div>
            </div>

            <div class="fena-card">
                <div class="fena-card__header">
                    <div>
                        <h3 class="fena-card__title"><?php echo esc_html__('Checkout display', 'fena'); ?></h3>
                        <p class="fena-card__desc"><?php echo esc_html__('How Fena appears to customers at checkout.', 'fena'); ?></p>
                    </div>
                </div>
                <div class="fena-card__body">
                    <div class="fena-toggles" style="margin-bottom: 14px;">
                        <label class="fena-toggle" for="<?php echo $field('enabled'); ?>">
                            <input type="checkbox" name="<?php echo $field('enabled'); ?>" id="<?php echo $field('enabled'); ?>" value="1" <?php checked($enabled); ?> />
                            <span class="fena-toggle__text">
                                <strong><?php echo esc_html__('Enable Fena Gateway', 'fena'); ?></strong>
                                <span><?php echo esc_html__('Turn Fena on as a payment method. Requires at least one payment option below.', 'fena'); ?></span>
                            </span>
                        </label>
                    </div>
                    <div class="fena-field-grid">
                        <div class="fena-field">
                            <label for="<?php echo $field('title'); ?>"><?php echo esc_html__('Title', 'fena'); ?></label>
                            <input type="text" name="<?php echo $field('title'); ?>" id="<?php echo $field('title'); ?>" value="<?php echo esc_attr($title); ?>" />
                        </div>
                        <div class="fena-field">
                            <label for="<?php echo $field('description'); ?>"><?php echo esc_html__('Description', 'fena'); ?></label>
                            <input type="text" name="<?php echo $field('description'); ?>" id="<?php echo $field('description'); ?>" value="<?php echo esc_attr($description); ?>" />
                        </div>
                    </div>
                </div>
            </div>

            <div class="fena-card">
                <div class="fena-card__header">
                    <div>
                        <h3 class="fena-card__title"><?php echo esc_html__('Payment methods', 'fena'); ?></h3>
                        <p class="fena-card__desc"><?php echo esc_html__('Choose which Fena options shoppers can use.', 'fena'); ?></p>
                    </div>
                </div>
                <div class="fena-card__body">
                    <div class="fena-methods">
                        <label class="fena-method" for="<?php echo $field('pay_by_bank'); ?>">
                            <input type="checkbox" name="<?php echo $field('pay_by_bank'); ?>" id="<?php echo $field('pay_by_bank'); ?>" value="1" <?php checked($pay_by_bank); ?> />
                            <strong><?php echo esc_html__('Pay by Bank', 'fena'); ?></strong>
                            <span><?php echo esc_html__('Open Banking bank transfer.', 'fena'); ?></span>
                        </label>
                        <label class="fena-method" for="<?php echo $field('pay_by_card'); ?>">
                            <input type="checkbox" name="<?php echo $field('pay_by_card'); ?>" id="<?php echo $field('pay_by_card'); ?>" value="1" <?php checked($pay_by_card); ?> />
                            <strong><?php echo esc_html__('Pay by Card', 'fena'); ?></strong>
                            <span><?php echo esc_html__('Card payments via Fena.', 'fena'); ?></span>
                        </label>
                        <label class="fena-method" for="<?php echo $field('fena_checkout'); ?>">
                            <input type="checkbox" name="<?php echo $field('fena_checkout'); ?>" id="<?php echo $field('fena_checkout'); ?>" value="1" <?php checked($fena_checkout); ?> />
                            <strong><?php echo esc_html__('Fena Checkout', 'fena'); ?></strong>
                            <span><?php echo esc_html__('Combined bank + card checkout.', 'fena'); ?></span>
                        </label>
                    </div>
                </div>
            </div>


            <div class="fena-card">
                <div class="fena-card__header">
                    <div>
                        <h3 class="fena-card__title"><?php echo esc_html__('Age verification', 'fena'); ?></h3>
                        <p class="fena-card__desc"><?php echo esc_html__('Facial age check via Fena middleware (Didit). Place Order stays disabled until verified.', 'fena'); ?></p>
                    </div>
                </div>
                <div class="fena-card__body">
                    <div class="fena-toggles">
                        <label class="fena-toggle" for="<?php echo $field('age_verification_enabled'); ?>">
                            <input type="checkbox" name="<?php echo $field('age_verification_enabled'); ?>" id="<?php echo $field('age_verification_enabled'); ?>" value="1" <?php checked($age_verification_enabled); ?> />
                            <span class="fena-toggle__text">
                                <strong><?php echo esc_html__('Enable facial age verification', 'fena'); ?></strong>
                                <span><?php echo esc_html__('Shoppers must verify age before completing Pay by Bank.', 'fena'); ?></span>
                            </span>
                        </label>
                    </div>
                    <div class="fena-field-grid" style="margin-top:16px;">
                        <div class="fena-field">
                            <label for="<?php echo $field('age_verification_minimum'); ?>"><?php echo esc_html__('Minimum age', 'fena'); ?></label>
                            <input type="number" min="1" max="120" step="1" name="<?php echo $field('age_verification_minimum'); ?>" id="<?php echo $field('age_verification_minimum'); ?>" value="<?php echo esc_attr((string) $age_verification_minimum); ?>" />
                        </div>
                    </div>
                </div>
            </div>

            <div class="fena-card">
                <div class="fena-card__header">
                    <div>
                        <h3 class="fena-card__title"><?php echo esc_html__('Debugging', 'fena'); ?></h3>
                        <p class="fena-card__desc"><?php echo esc_html__('Logs appear under WooCommerce → Status → Logs (fena-payment-*.log).', 'fena'); ?></p>
                    </div>
                </div>
                <div class="fena-card__body">
                    <div class="fena-toggles">
                        <label class="fena-toggle" for="<?php echo $field('enable_logging'); ?>">
                            <input type="checkbox" name="<?php echo $field('enable_logging'); ?>" id="<?php echo $field('enable_logging'); ?>" value="1" <?php checked($enable_logging); ?> />
                            <span class="fena-toggle__text">
                                <strong><?php echo esc_html__('Enable debug logging', 'fena'); ?></strong>
                                <span><?php echo esc_html__('Record payment and webhook events to help diagnose issues.', 'fena'); ?></span>
                            </span>
                        </label>
                    </div>
                </div>
            </div>
        </div>

        <script>
        (function () {
            const terminalIdField = document.getElementById('<?php echo $field('terminal_id'); ?>');
            const terminalSecretField = document.getElementById('<?php echo $field('terminal_secret'); ?>');
            const validateBtn = document.getElementById('fena-validate-terminals');
            const statusEl = document.getElementById('fena-validate-status');
            const enableField = document.getElementById('<?php echo $field('enabled'); ?>');
            const bank = document.getElementById('<?php echo $field('pay_by_bank'); ?>');
            const card = document.getElementById('<?php echo $field('pay_by_card'); ?>');
            const checkout = document.getElementById('<?php echo $field('fena_checkout'); ?>');

            const currencyCodes = <?php echo wp_json_encode(BankAccountHelper::ADMIN_CURRENCIES); ?>;
            const supportedCurrencies = new Set(currencyCodes);
            const groupGbp = document.getElementById('fena-group-gbp');
            const groupEu = document.getElementById('fena-group-eu');
            const fieldEnabled = document.getElementById('<?php echo $field('enabled_currencies'); ?>');
            const fieldMap = document.getElementById('<?php echo $field('bank_accounts'); ?>');
            const fieldLegacyId = document.getElementById('<?php echo $field('selected_bankId'); ?>');
            const fieldLegacyName = document.getElementById('<?php echo $field('selected_bank'); ?>');
            const currencyControls = {};
            <?php foreach (BankAccountHelper::ADMIN_CURRENCIES as $currency) : ?>
                <?php $key = strtolower($currency); ?>
                currencyControls.<?php echo esc_js($currency); ?> = {
                    card: document.querySelector('[data-fena-currency="<?php echo esc_js($currency); ?>"]'),
                    checkbox: document.querySelector('[data-fena-currency-enable="<?php echo esc_js($currency); ?>"]'),
                    bank: document.querySelector('[data-fena-currency="<?php echo esc_js($currency); ?>"] [data-fena-currency-bank]'),
                    select: document.querySelector('[data-fena-currency-select="<?php echo esc_js($currency); ?>"]'),
                    fieldId: document.getElementById('<?php echo $field('bank_account_' . $key); ?>'),
                    fieldName: document.getElementById('<?php echo $field('bank_account_' . $key . '_name'); ?>')
                };
            <?php endforeach; ?>

            const modeInputs = document.querySelectorAll('input[name="<?php echo $field('currency_mode'); ?>"]');

            let allBanks = [];

            function setStatus(type, message) {
                if (!statusEl) return;
                statusEl.className = 'fena-status is-visible fena-status--' + type;
                statusEl.textContent = message;
            }

            function clearStatus() {
                if (!statusEl) return;
                statusEl.className = 'fena-status';
                statusEl.textContent = '';
            }

            function normalizeCurrency(account) {
                const raw = account && account.currency != null ? String(account.currency).trim().toUpperCase() : '';
                return raw !== '' ? raw : 'GBP';
            }

            function isSelectableBankAccount(account) {
                const currency = normalizeCurrency(account);
                if (currency === 'GBP') {
                    return true;
                }
                                const consentId = account && account.consentID != null ? String(account.consentID).trim() : '';
                const manuallyWhitelisted = Boolean(
                    account && (account.isManuallyWhitelisted === true || account.isManuallyWhitelisted === 'true')
                );
                const createdManually = Boolean(
                    account && String(account.creationType || '').toLowerCase() === 'manual'
                );
                const satisfied = Boolean(account && account.satisfiedFieldsForInternationalPayments === true);
                return (consentId !== '' || manuallyWhitelisted || createdManually) && satisfied;
            }

            function formatBankLabel(account) {
                const name = (account && account.name) ? String(account.name) : 'Unnamed account';
                const currency = normalizeCurrency(account);
                const type = account && account.identificationType ? String(account.identificationType) : '';
                const parts = [name];

                if (type === 'SORT_CODE_ACCOUNT_NUMBER') {
                    let sort = account.sortCode ? String(account.sortCode).replace(/\D+/g, '') : '';
                    if (sort.length === 6) {
                        parts.push(sort.slice(0, 2) + '-' + sort.slice(2, 4) + '-' + sort.slice(4, 6));
                    }
                    const acct = account.accountNumber ? String(account.accountNumber) : '';
                    if (acct) {
                        parts.push('····' + acct.slice(-4));
                    }
                } else {
                    const country = account && account.countryCode ? String(account.countryCode).toUpperCase() : '';
                    if (country) parts.push(country);
                    parts.push(currency);
                }

                let label = parts.filter(Boolean).join(' · ');
                if (account && (account.isSandbox || name.toLowerCase() === 'sandbox')) {
                    label += ' (Sandbox)';
                }
                return label;
            }

            function getMode() {
                const checked = document.querySelector('input[name="<?php echo $field('currency_mode'); ?>"]:checked');
                return checked ? checked.value : 'uk';
            }

            function updatePanels() {
                const mode = getMode();
                if (groupGbp) groupGbp.hidden = mode === 'eur';
                if (groupEu) groupEu.hidden = mode === 'uk';
                currencyCodes.forEach(function (currency) {
                    const control = currencyControls[currency];
                    if (!control || !control.checkbox || !control.bank || !control.card) return;
                    const modeAllows = mode === 'auto'
                        || (mode === 'uk' && currency === 'GBP')
                        || (mode === 'eur' && currency !== 'GBP');
                    const enabled = modeAllows && control.checkbox.checked;
                    control.bank.hidden = !enabled;
                    control.card.classList.toggle('is-enabled', enabled);
                });
                syncHiddenFields();
            }

            function fillSelect(selectEl, accounts, selectedId) {
                if (!selectEl) return;
                selectEl.innerHTML = '';
                const placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.text = accounts.length ? 'Select a bank account…' : 'No verified accounts for this currency';
                selectEl.appendChild(placeholder);

                accounts.forEach(function (item) {
                    const id = item.id || item._id || '';
                    if (!id) return;
                    const opt = document.createElement('option');
                    opt.value = id;
                    opt.text = formatBankLabel(item);
                    opt.dataset.name = item.name || '';
                    if (selectedId && selectedId === id) {
                        opt.selected = true;
                    }
                    selectEl.appendChild(opt);
                });
            }

            function populateDropdowns() {
                currencyCodes.forEach(function (currency) {
                    const control = currencyControls[currency];
                    if (!control || !control.select) return;
                    const accounts = allBanks.filter(function (account) {
                        return normalizeCurrency(account) === currency;
                    });
                    const selected = control.fieldId ? control.fieldId.value : '';
                    fillSelect(control.select, accounts, selected);
                    if (accounts.length === 1 && !selected) {
                        control.select.value = accounts[0].id || accounts[0]._id || '';
                    }
                });

                syncHiddenFields();
            }

            function syncHiddenFields() {
                const mode = getMode();
                const map = {};
                const enabled = [];
                const names = {};

                currencyCodes.forEach(function (currency) {
                    const control = currencyControls[currency];
                    if (!control) return;
                    const modeAllows = mode === 'auto'
                        || (mode === 'uk' && currency === 'GBP')
                        || (mode === 'eur' && currency !== 'GBP');
                    const isEnabled = Boolean(modeAllows && control.checkbox && control.checkbox.checked);
                    const selected = control.select && control.select.options
                        ? control.select.options[control.select.selectedIndex]
                        : null;
                    const id = isEnabled && control.select ? (control.select.value || '') : '';
                    const name = selected && selected.dataset
                        ? (selected.dataset.name || selected.text || '')
                        : '';

                    if (control.fieldId) control.fieldId.value = id;
                    if (control.fieldName) control.fieldName.value = id ? name : '';
                    if (isEnabled) enabled.push(currency);
                    if (id) {
                        map[currency] = id;
                        names[currency] = name;
                    }
                });

                if (fieldEnabled) fieldEnabled.value = JSON.stringify(enabled);
                if (fieldMap) fieldMap.value = JSON.stringify(map);

                // Legacy single-id fields for older paths / webhook helper.
                const legacyCurrency = mode === 'eur'
                    ? enabled.find(function (currency) { return currency !== 'GBP' && map[currency]; })
                    : (map.GBP ? 'GBP' : enabled.find(function (currency) { return map[currency]; }));
                if (fieldLegacyId) fieldLegacyId.value = legacyCurrency ? map[legacyCurrency] : '';
                if (fieldLegacyName) fieldLegacyName.value = legacyCurrency ? (names[legacyCurrency] || '') : '';
            }

            async function fetchAllBankPages(id, secret) {
                const docs = [];
                let page = 1;

                while (true) {
                    const url = 'https://epos.api.dev-gcp.fena.co/open/company/bank-accounts/list?page=' + page + '&limit=25';
                    const response = await fetch(url, {
                        headers: {
                            'integration-id': id,
                            'secret-key': secret
                        }
                    });

                    if (!response.ok) {
                        throw new Error('Invalid credentials or unable to reach Fena. Check your Integration ID and Secret.');
                    }

                    const result = await response.json();
                    const batch = (result && result.data && Array.isArray(result.data.docs)) ? result.data.docs : [];
                    if (batch.length === 0) {
                        break;
                    }
                    docs.push.apply(docs, batch);
                    if (batch.length < 25) {
                        break;
                    }
                    page += 1;
                    if (page > 50) {
                        break;
                    }
                }

                return docs;
            }

            async function validateAndFetchBanks() {
                if (!terminalIdField || !terminalSecretField) return;

                const id = (terminalIdField.value || '').trim();
                const secret = (terminalSecretField.value || '').trim();

                if (!id || !secret) {
                    setStatus('err', 'Please enter both Integration ID and Secret.');
                    return;
                }

                validateBtn.classList.add('is-loading');
                validateBtn.disabled = true;
                clearStatus();

                try {
                    const docs = await fetchAllBankPages(id, secret);
                    const verified = docs.filter(function (item) {
                        return item && item.status === 'verified';
                    });

                    // Only expose receiver banks whose currency this integration supports.
                    allBanks = verified.filter(function (item) {
                        return supportedCurrencies.has(normalizeCurrency(item)) && isSelectableBankAccount(item);
                    });

                    populateDropdowns();
                    updatePanels();

                    if (allBanks.length === 0) {
                        setStatus('err', 'Terminals validated, but no verified accounts for the supported currencies were returned.');
                        return;
                    }

                    const summary = currencyCodes.map(function (currency) {
                        const count = allBanks.filter(function (account) {
                            return normalizeCurrency(account) === currency;
                        }).length;
                        return count ? (count + ' ' + currency) : '';
                    }).filter(Boolean);

                    setStatus(
                        'ok',
                        'Terminals validated. Loaded ' + allBanks.length + ' account(s): ' + summary.join(', ') + '.'
                    );
                } catch (error) {
                    setStatus('err', error.message || 'Failed to validate terminals.');
                } finally {
                    validateBtn.classList.remove('is-loading');
                    validateBtn.disabled = false;
                }
            }

            if (validateBtn) {
                validateBtn.addEventListener('click', validateAndFetchBanks);
            }

            modeInputs.forEach(function (input) {
                input.addEventListener('change', updatePanels);
            });

            currencyCodes.forEach(function (currency) {
                const control = currencyControls[currency];
                if (control && control.checkbox) {
                    control.checkbox.addEventListener('change', updatePanels);
                }
                if (control && control.select) {
                    control.select.addEventListener('change', syncHiddenFields);
                }
            });

            document.querySelectorAll('.fena-copy-btn').forEach(function (btn) {
                btn.addEventListener('click', async function () {
                    const value = btn.getAttribute('data-copy') || '';
                    const original = btn.textContent;
                    try {
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            await navigator.clipboard.writeText(value);
                        } else {
                            const ta = document.createElement('textarea');
                            ta.value = value;
                            document.body.appendChild(ta);
                            ta.select();
                            document.execCommand('copy');
                            document.body.removeChild(ta);
                        }
                        btn.textContent = 'Copied';
                        setTimeout(function () { btn.textContent = original; }, 1400);
                    } catch (e) {
                        btn.textContent = 'Failed';
                        setTimeout(function () { btn.textContent = original; }, 1400);
                    }
                });
            });

            function updateEnableCheckbox() {
                if (!bank || !card || !checkout || !enableField) return;
                const anyChecked = bank.checked || card.checked || checkout.checked;
                if (!anyChecked) {
                    enableField.checked = false;
                }
                enableField.disabled = !anyChecked;
            }

            updateEnableCheckbox();
            updatePanels();
            [bank, card, checkout].forEach(function (el) {
                if (el) el.addEventListener('change', updateEnableCheckbox);
            });
        })();
        </script>
        <?php
    }

    /**
     * @param array{name:string,region:string} $meta
     * @param array<string,string> $bankIds
     * @param array<string,string> $bankNames
     * @param string[] $enabledCurrencies
     */
    private static function renderCurrencyCard(
        string $currency,
        array $meta,
        array $bankIds,
        array $bankNames,
        array $enabledCurrencies
    ): void {
        $key = strtolower($currency);
        $enabled = in_array($currency, $enabledCurrencies, true);
        $bankId = $bankIds[$currency] ?? '';
        $bankName = $bankNames[$currency] ?? '';
        ?>
        <article class="fena-currency-card<?php echo $enabled ? ' is-enabled' : ''; ?>" data-fena-currency="<?php echo esc_attr($currency); ?>">
            <label class="fena-currency-card__toggle" for="fena_enable_<?php echo esc_attr($key); ?>">
                <input type="checkbox" id="fena_enable_<?php echo esc_attr($key); ?>" data-fena-currency-enable="<?php echo esc_attr($currency); ?>" value="1" <?php checked($enabled); ?> />
                <span class="fena-currency-card__identity">
                    <strong><?php echo esc_html($currency); ?></strong>
                    <span><?php echo esc_html($meta['name']); ?></span>
                </span>
                <span class="fena-currency-card__region"><?php echo esc_html($meta['region']); ?></span>
            </label>
            <div class="fena-currency-card__bank" data-fena-currency-bank <?php echo $enabled ? '' : 'hidden'; ?>>
                <label for="fena_dropdown_<?php echo esc_attr($key); ?>">
                    <?php echo esc_html(sprintf('%s receiver bank', $currency)); ?>
                </label>
                <select id="fena_dropdown_<?php echo esc_attr($key); ?>" data-fena-currency-select="<?php echo esc_attr($currency); ?>">
                    <?php if ($bankId !== '') : ?>
                        <option value="<?php echo esc_attr($bankId); ?>" data-name="<?php echo esc_attr($bankName); ?>" selected>
                            <?php echo esc_html($bankName !== '' ? $bankName : $bankId); ?>
                        </option>
                    <?php else : ?>
                        <option value=""><?php echo esc_html(sprintf('Validate terminals to load %s banks…', $currency)); ?></option>
                    <?php endif; ?>
                </select>
                <p class="fena-field__hint">
                    <?php
                    echo esc_html(
                        $currency === 'GBP'
                            ? 'Verified GBP accounts; accounts without a currency are treated as GBP.'
                            : sprintf('Verified receiver accounts with currency %s.', $currency)
                    );
                    ?>
                </p>
            </div>
        </article>
        <?php
    }
}
