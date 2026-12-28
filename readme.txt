=== CryptoDAX Payment Gateway for WooCommerce ===
Contributors: cryptodax874
Tags: crypto, bitcoin, usdt, payment gateway, woocommerce
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept BTC, ETH, USDT, TRX, BNB, LTC and other crypto payments in WooCommerce with the CryptoDAX payment gateway.

== Description ==

CryptoDAX lets your WooCommerce store accept cryptocurrency. At checkout the buyer is sent to the CryptoDAX payment page and pays to the invoice's dedicated address or with WalletConnect. CryptoDAX notifies your store with a signed webhook, and the order is marked paid only after the plugin verifies the invoice and its transaction hash against the CryptoDAX API.

* Coins: BTC, ETH, USDT (TRC-20, ERC-20, BEP-20), TRX, BNB, LTC, DOGE, DASH and more
* Invoices priced in USD
* No KYC required
* Classic and block-based checkout
* HPOS (custom order tables) compatible
* Background check every 5 minutes for buyers who close the tab after paying

== External services ==

This plugin connects to the CryptoDAX payment gateway API at https://pay.cryptodax.io. It needs this service to create crypto invoices, show the payment page and confirm payments. A free CryptoDAX merchant account and API key are required.

What is sent, and when:

* When a buyer chooses CryptoDAX and places an order: the order total in USD, an order reference, a description (order number and store name), and the webhook, success and cancel URLs of your store, authorized with your API key. The buyer is then redirected to the hosted payment page on pay.cryptodax.io. The plugin does not send the buyer's name, email or address.
* When CryptoDAX sends a webhook, when the thank-you page of an unpaid order is opened, and every 5 minutes for unpaid CryptoDAX orders from the last 2 days: the invoice ID, to read its payment status.
* When you save the gateway settings, run the API check or create a test invoice: your API key, to check that it is accepted. The test invoice also sends a 10 USD test amount and your store URLs.

This service is provided by CryptoDAX: [website](https://cryptodax.io), [documentation](https://pay.cryptodax.io/docs/), [privacy policy](https://cryptodax.io/privacy-policy/), [AML policy](https://cryptodax.io/aml-policy/).

== Installation ==

1. Upload the plugin and activate it.
2. Set your store currency to USD.
3. Go to WooCommerce → Settings → Payments → CryptoDAX, paste your API key and enable it.

== Frequently Asked Questions ==

= How do I get an API key? =
1. Create a free merchant account at https://pay.cryptodax.io/register (no KYC).
2. In the CryptoDAX dashboard, open Profile → API Key and create a key (it is shown only once).
3. In the CryptoDAX dashboard, open Profile and set Storefront Website to your shop address (for example https://shop.example.com). Payment callbacks are only sent to that domain.
4. Paste the key in WooCommerce → Settings → Payments → CryptoDAX and save. The plugin checks the key on save and shows whether it is valid.

= The plugin says my key is invalid =
Make sure you copied the whole key. The gateway stays hidden at checkout until a valid key is saved.

= When is the order marked as paid? =
When the invoice status is paid or overpaid and a transaction hash belonging to that invoice is found.

== Upgrade Notice ==

= 1.2.0 =
Adds webhook signature checking. Paste your webhook secret in the gateway settings after updating.

= 1.1.0 =
Adds API key verification and the CryptoDAX logo at checkout.

== Changelog ==

= 1.3.2 =
* Debug log no longer contains webhook bodies, payment details or raw API responses; it keeps the event, order number, status and error reason.
* Stricter validation of transaction hashes, invoice IDs, the API and checkout URLs, and secrets.
* API error texts are sanitized before they are saved in order notes or settings.
* Admin notices appear only on the Payments settings page (and on the Plugins page when WooCommerce is missing) and can be dismissed.
* Fix: translations could be loaded too early by the background check schedule.

= 1.3.1 =
* Test invoice raised to 10 USD, the minimum invoice amount.
* Admin scripts and styles are now loaded as separate files, only on the CryptoDAX settings screen.
* Text domain now matches the plugin slug; missing translator comments added.
* The readme now describes the external service in detail.

= 1.3.0 =
* New "API check" section on the settings page: server reachable, key accepted and allowed to create invoices, store currency, checkout visibility, webhook URL, webhook secret, background check.
* "Create test invoice (1 USD)" button for a definite end-to-end test.
* Fix: the key check sent an empty invoice body, which the API rejects with 422 before checking the key, so a key without the "invoices" permission was shown as valid. It now reads a non-existent invoice instead (404 = key OK, 401/403 = rejected).
* If a real checkout is refused with 401/403, the gateway is hidden and the admin notice shows the reason.
* API error messages in Huma format (errors[].message) are now shown in full.

= 1.2.1 =
* API key and webhook secret are no longer printed into the settings page HTML; leave the field empty to keep the saved value.
* Webhook secret is optional, with a Generate and Copy button.
* Clear warning that the site address must be saved as Storefront Website in the CryptoDAX dashboard.

= 1.2.0 =
* Signed webhooks: X-Webhook-Signature (HMAC-SHA256) is checked with the webhook secret from your dashboard.
* API key check no longer relies on an undocumented endpoint; 401/403 reasons are shown.
* Order note now includes the payment page link.

= 1.1.1 =
* Fix: invoice order_id is now alphanumeric only (e.g. WC14A1), as the API requires.
* Clearer error notes when the API rejects a request.

= 1.1.0 =
* CryptoDAX logo at checkout (classic and block checkout).
* API key is verified when settings are saved; the gateway is hidden while the key is rejected.
* "Get an API key" link and admin notice when the key is missing or invalid.

= 1.0.0 =
* First release.
