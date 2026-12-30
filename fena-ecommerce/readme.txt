=== Fena Payment Gateway for WooCommerce ===
Contributors: Fena
Tags: fena, woocommerce, payments, open-banking, bank-transfer
Requires at least: 5.0
Requires PHP: 7.4
Tested up to: 6.9
Stable tag: 1.6.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept instant Open Banking payments in WooCommerce — pay by bank with currency-specific EU and UK banks.

== Description ==

**Payments made simple**

Securely accept account-to-account payments and allow customers to pay you directly from their bank account to yours. Plus, save money on payment processing fees.

Once you’ve enabled fena powered Open Banking payments in your WooCommerce checkout, you can take advantage of the following features:

* Instant settlement - receive funds from transactions deposited directly to your account
* Save on fees – process up to £10,000 for only £24.99 per month
* Bank-level security - all payments are processed via banks on the faster payments network
* Currency-specific receiver banks for GBP, EUR, SEK, CZK, RON, PLN, HUF and DKK
* Signed webhook verification (RSA-SHA256)

**Manage transactions comfortably from the Fena Business Portal**

Use our business portal to easily manage all your transactions, WooCommerce or otherwise.

From our *Business Portal,* you can:
* View the details of both ecommerce payments and other transactions.
* Manage bank details for direct transfers for all your orders
* Add new integrations and activate your plug-in and integrations

**Pay as you go**

Fena Payment Gateway is *free to install*, with *no setup costs.* Process up to £2,000 for just £4.99 per month. [Read more about pricing.](https://www.fena.co/pricing "Read more about pricing.")

**Supported by the Fena team**

Our UK-based support team is available to answer any questions you may have about the Fena Payment Gateway installation, setup, or use. For assistance, open a ticket on [our support page](https://help.fena.co "our support page")


**About Fena**

Fena is an alternative payment method to debit and credit cards. It allows businesses to get paid directly and instantly into their bank account from websites, via payment links, invoice payments and QR codes.

Fena is fully regulated by the FCA. Here is a link to the [FCA register](https://register.fca.org.uk/s/firm?id=0014G00002YtfohQAB "FCA register")

**GETTING STARTED**

*REQUIREMENTS*

* WordPress 5.8 or newer.
* WooCommerce 6.6 or newer.
* PHP version 7.0 or newer. PHP 7.2 or newer is recommended.

*TRY IT NOW*

To try Fena Payments Gateway on your store, simply install it and follow the guide here.
Need more support? Please contact us on support@fena.co

== Changelog ==

= 1.6.1 =
* Age Verification pack (dev): EU banks + webhook RSA
* Self-declared DOB age gate (admin enable + min age)
* Cart backup/restore for wiped line items; fena_ob normalize
* BBL-safe SDK method_exists guards for setCurrency/setPaymentType


= 1.6.0 =
* Combined release: EU banks (per-currency receivers) + webhook RSA signature verification
* Temporary: Pay by Card / Fena Checkout unavailable — use Pay by Bank
* Currency-specific EU bank support for GBP, EUR, SEK, CZK, RON, PLN, HUF, DKK
