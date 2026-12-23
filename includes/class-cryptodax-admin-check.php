<?php
/**
 * "API check" panel on the CryptoDAX settings page.
 *
 * Two AJAX actions, both admin-only (manage_woocommerce + nonce):
 *   cryptodax_api_check     -> runs the read-only checks (no invoice created)
 *   cryptodax_test_invoice  -> creates a real 10 USD test invoice and reads it back
 *
 * Checks use the SAVED settings, so save first after changing the key.
 *
 * @package CryptoDAX_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CryptoDAX_Admin_Check {

	const NONCE = 'cryptodax_api_check';

	public static function init() {
		add_action( 'wp_ajax_cryptodax_api_check', array( __CLASS__, 'ajax_check' ) );
		add_action( 'wp_ajax_cryptodax_test_invoice', array( __CLASS__, 'ajax_test_invoice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Load the panel script and styles on the CryptoDAX settings screen only.
	 */
	public static function enqueue( $hook ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current settings screen.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		if ( 'woocommerce_page_wc-settings' !== $hook || 'cryptodax' !== $section || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		wp_enqueue_style( 'cryptodax-admin', CRYPTODAX_WC_URL . 'assets/css/admin.css', array(), CRYPTODAX_WC_VERSION );
		wp_enqueue_script( 'cryptodax-admin', CRYPTODAX_WC_URL . 'assets/js/admin.js', array(), CRYPTODAX_WC_VERSION, true );
		wp_localize_script(
			'cryptodax-admin',
			'cryptodaxAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'i18n'    => array(
						'failed'   => __( 'Request failed', 'cryptodax-payment-gateway-for-woocommerce' ),
						/* translators: 1: number passed, 2: number of warnings, 3: number failed */
						'summary'  => __( '%1$s passed, %2$s warnings, %3$s failed.', 'cryptodax-payment-gateway-for-woocommerce' ),
						'created'  => __( 'Test invoice created — the key works for checkout.', 'cryptodax-payment-gateway-for-woocommerce' ),
						'invoice'  => __( 'Invoice', 'cryptodax-payment-gateway-for-woocommerce' ),
						'page'     => __( 'Payment page', 'cryptodax-payment-gateway-for-woocommerce' ),
						'status'   => __( 'Status read back', 'cryptodax-payment-gateway-for-woocommerce' ),
						'notread'  => __( 'Created, but reading it back failed:', 'cryptodax-payment-gateway-for-woocommerce' ),
						'refused'  => __( 'CryptoDAX refused the test invoice', 'cryptodax-payment-gateway-for-woocommerce' ),
						'confirm'  => __( 'Create a real 10 USD test invoice on CryptoDAX? It expires in 5 minutes.', 'cryptodax-payment-gateway-for-woocommerce' ),
						'copied'   => __( 'Copied ✓', 'cryptodax-payment-gateway-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * @return WC_Gateway_CryptoDAX|null
	 */
	private static function gateway() {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$gateway  = $gateways['cryptodax'] ?? null;
		return $gateway instanceof WC_Gateway_CryptoDAX ? $gateway : null;
	}

	private static function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'cryptodax-payment-gateway-for-woocommerce' ) ), 403 );
		}
		$gateway = self::gateway();
		if ( ! $gateway ) {
			wp_send_json_error( array( 'message' => __( 'CryptoDAX gateway is not loaded.', 'cryptodax-payment-gateway-for-woocommerce' ) ), 500 );
		}
		return $gateway;
	}

	private static function row( $label, $status, $detail = '' ) {
		return array(
			'label'  => $label,
			'status' => $status, // ok | warn | fail | info
			'detail' => $detail,
		);
	}

	/* ------------------------------------------------------------------ *
	 * Read-only checks
	 * ------------------------------------------------------------------ */

	public static function ajax_check() {
		$gateway = self::guard();
		wp_send_json_success( array( 'checks' => self::run_checks( $gateway ) ) );
	}

	public static function run_checks( WC_Gateway_CryptoDAX $gateway ) {
		$checks = array();
		$api    = $gateway->api();
		$key    = trim( (string) $gateway->get_option( 'api_key' ) );
		$url    = (string) $gateway->get_option( 'api_url', 'https://pay.cryptodax.io/api' );

		// 1. Key present / format.
		if ( '' === $key ) {
			$checks[] = self::row( __( 'API key', 'cryptodax-payment-gateway-for-woocommerce' ), 'fail', __( 'No key saved. Paste the key from your CryptoDAX dashboard and save.', 'cryptodax-payment-gateway-for-woocommerce' ) );
		} elseif ( 0 !== strpos( $key, 'CD' ) ) {
			$checks[] = self::row( __( 'API key', 'cryptodax-payment-gateway-for-woocommerce' ), 'fail', __( 'CryptoDAX keys start with "CD". The saved value looks incomplete or wrong.', 'cryptodax-payment-gateway-for-woocommerce' ) );
		} else {
			/* translators: 1: first 4 chars, 2: last 4 chars, 3: length */
			$checks[] = self::row( __( 'API key', 'cryptodax-payment-gateway-for-woocommerce' ), 'ok', sprintf( __( 'Saved: %1$s…%2$s (%3$d characters)', 'cryptodax-payment-gateway-for-woocommerce' ), substr( $key, 0, 4 ), substr( $key, -4 ), strlen( $key ) ) );
		}

		// 2. API URL reachable.
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$ping   = $api->ping();
		if ( $ping['error'] ) {
			/* translators: 1: URL, 2: error */
			$checks[] = self::row( __( 'API server', 'cryptodax-payment-gateway-for-woocommerce' ), 'fail', sprintf( __( 'Cannot reach %1$s from this server: %2$s', 'cryptodax-payment-gateway-for-woocommerce' ), $url, $ping['error'] ) );
		} elseif ( $ping['code'] >= 500 ) {
			/* translators: 1: URL, 2: HTTP code */
			$checks[] = self::row( __( 'API server', 'cryptodax-payment-gateway-for-woocommerce' ), 'warn', sprintf( __( '%1$s answered HTTP %2$d (server error). Try again in a few minutes.', 'cryptodax-payment-gateway-for-woocommerce' ), $url, $ping['code'] ) );
		} else {
			/* translators: 1: URL, 2: milliseconds */
			$detail = sprintf( __( '%1$s reachable (%2$d ms).', 'cryptodax-payment-gateway-for-woocommerce' ), $url, $ping['ms'] );
			if ( 'https' !== $scheme ) {
				$detail .= ' ' . __( 'Warning: not HTTPS — the key is sent unencrypted.', 'cryptodax-payment-gateway-for-woocommerce' );
			}
			$checks[] = self::row( __( 'API server', 'cryptodax-payment-gateway-for-woocommerce' ), 'https' === $scheme ? 'ok' : 'warn', $detail );
		}

		// 3. Key accepted + invoices scope.
		if ( '' !== $key && ! $ping['error'] ) {
			$result = $api->check_key();
			$gateway->store_key_status( $result['state'], $result['code'], $result['message'] );

			if ( 'valid' === $result['state'] ) {
				$checks[] = self::row( __( 'Key permissions', 'cryptodax-payment-gateway-for-woocommerce' ), 'ok', __( 'Key accepted and allowed to use invoices.', 'cryptodax-payment-gateway-for-woocommerce' ) );
			} elseif ( 'invalid' === $result['state'] ) {
				if ( 403 === $result['code'] ) {
					$hint = __( 'The key is recognised but may not create invoices. In the CryptoDAX dashboard (Profile → API Key) create a new key with the "invoices" permission, or check that the merchant account is active. Then paste the new key here and save.', 'cryptodax-payment-gateway-for-woocommerce' );
				} elseif ( 401 === $result['code'] ) {
					$hint = __( 'The key is not known to this API. Copy the whole key again, and make sure it belongs to the same environment as the API URL (live vs sandbox).', 'cryptodax-payment-gateway-for-woocommerce' );
				} else {
					$hint = '';
				}
				/* translators: 1: HTTP code, 2: API message */
				$checks[] = self::row( __( 'Key permissions', 'cryptodax-payment-gateway-for-woocommerce' ), 'fail', trim( sprintf( __( 'HTTP %1$d: %2$s.', 'cryptodax-payment-gateway-for-woocommerce' ), $result['code'], $result['message'] ) . ' ' . $hint ) );
			} else {
				/* translators: %s: error */
				$checks[] = self::row( __( 'Key permissions', 'cryptodax-payment-gateway-for-woocommerce' ), 'warn', sprintf( __( 'Could not confirm (%s). Use "Create test invoice" below for a definite answer.', 'cryptodax-payment-gateway-for-woocommerce' ), $result['message'] ) );
			}
		}

		// 4. Store currency.
		$currency = get_woocommerce_currency();
		$checks[] = 'USD' === $currency
			? self::row( __( 'Store currency', 'cryptodax-payment-gateway-for-woocommerce' ), 'ok', 'USD' )
			/* translators: %s: currency code */
			: self::row( __( 'Store currency', 'cryptodax-payment-gateway-for-woocommerce' ), 'fail', sprintf( __( '%s — invoices are priced in USD, so the gateway is hidden at checkout. Change it in WooCommerce → Settings → General.', 'cryptodax-payment-gateway-for-woocommerce' ), $currency ) );

		// 5. Shown at checkout?
		$gateway->api_key = $key; // Make sure is_available() sees the saved key.
		if ( 'yes' !== $gateway->enabled ) {
			$checks[] = self::row( __( 'Checkout', 'cryptodax-payment-gateway-for-woocommerce' ), 'warn', __( 'Gateway is disabled. Tick "Enable CryptoDAX payments" and save.', 'cryptodax-payment-gateway-for-woocommerce' ) );
		} elseif ( $gateway->is_available() ) {
			$checks[] = self::row( __( 'Checkout', 'cryptodax-payment-gateway-for-woocommerce' ), 'ok', __( 'Gateway is shown to buyers.', 'cryptodax-payment-gateway-for-woocommerce' ) );
		} else {
			$checks[] = self::row( __( 'Checkout', 'cryptodax-payment-gateway-for-woocommerce' ), 'fail', __( 'Gateway is enabled but hidden from buyers — fix the failed items above.', 'cryptodax-payment-gateway-for-woocommerce' ) );
		}

		// 6. Webhook endpoint answers (loopback).
		$hook_url = WC()->api_request_url( 'WC_Gateway_CryptoDAX' );
		$loop     = wp_remote_post(
			$hook_url,
			array(
				'timeout' => 10,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => '{}',
			)
		);
		if ( is_wp_error( $loop ) ) {
			/* translators: 1: URL, 2: error */
			$checks[] = self::row( __( 'Webhook URL', 'cryptodax-payment-gateway-for-woocommerce' ), 'warn', sprintf( __( 'This server could not call its own webhook URL %1$s (%2$s). Many hosts block such loopback calls, so CryptoDAX may still reach it — but check firewall / security plugins if orders do not update.', 'cryptodax-payment-gateway-for-woocommerce' ), $hook_url, $loop->get_error_message() ) );
		} else {
			$code = (int) wp_remote_retrieve_response_code( $loop );
			$body = json_decode( wp_remote_retrieve_body( $loop ), true );
			if ( is_array( $body ) && array_key_exists( 'ok', $body ) ) {
				/* translators: %s: URL */
				$checks[] = self::row( __( 'Webhook URL', 'cryptodax-payment-gateway-for-woocommerce' ), 'ok', sprintf( __( '%s answers correctly.', 'cryptodax-payment-gateway-for-woocommerce' ), $hook_url ) );
			} else {
				/* translators: 1: URL, 2: HTTP code */
				$checks[] = self::row( __( 'Webhook URL', 'cryptodax-payment-gateway-for-woocommerce' ), 'fail', sprintf( __( '%1$s returned HTTP %2$d without the expected JSON. A cache, firewall or security plugin is probably intercepting it; exclude this URL.', 'cryptodax-payment-gateway-for-woocommerce' ), $hook_url, $code ) );
			}
		}

		// 7. Webhook secret.
		$checks[] = '' !== trim( (string) $gateway->get_option( 'webhook_secret' ) )
			? self::row( __( 'Webhook secret', 'cryptodax-payment-gateway-for-woocommerce' ), 'ok', __( 'Set — forged webhooks are rejected immediately.', 'cryptodax-payment-gateway-for-woocommerce' ) )
			: self::row( __( 'Webhook secret', 'cryptodax-payment-gateway-for-woocommerce' ), 'info', __( 'Not set (optional). Webhooks are still re-checked against the API.', 'cryptodax-payment-gateway-for-woocommerce' ) );

		// 8. Background check (WP-Cron).
		$next = wp_next_scheduled( CRYPTODAX_WC_CRON_HOOK );
		if ( ! $next ) {
			$checks[] = self::row( __( 'Background check', 'cryptodax-payment-gateway-for-woocommerce' ), 'fail', __( 'The 5-minute order check is not scheduled. Deactivate and reactivate the plugin.', 'cryptodax-payment-gateway-for-woocommerce' ) );
		} elseif ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$checks[] = self::row( __( 'Background check', 'cryptodax-payment-gateway-for-woocommerce' ), 'warn', __( 'Scheduled, but DISABLE_WP_CRON is on — make sure a real cron job calls wp-cron.php.', 'cryptodax-payment-gateway-for-woocommerce' ) );
		} elseif ( $next < time() - 15 * MINUTE_IN_SECONDS ) {
			/* translators: %s: human time diff */
			$checks[] = self::row( __( 'Background check', 'cryptodax-payment-gateway-for-woocommerce' ), 'warn', sprintf( __( 'Overdue by %s — WP-Cron is not running. Visit the site or set up a real cron job.', 'cryptodax-payment-gateway-for-woocommerce' ), human_time_diff( $next ) ) );
		} else {
			/* translators: %s: human time diff */
			$checks[] = self::row( __( 'Background check', 'cryptodax-payment-gateway-for-woocommerce' ), 'ok', sprintf( __( 'Next run in %s.', 'cryptodax-payment-gateway-for-woocommerce' ), human_time_diff( $next ) ) );
		}

		// 9. Storefront domain reminder.
		/* translators: %s: site address */
		$checks[] = self::row( __( 'Storefront Website', 'cryptodax-payment-gateway-for-woocommerce' ), 'info', sprintf( __( 'Must be saved in the CryptoDAX dashboard as %s, or webhooks are refused.', 'cryptodax-payment-gateway-for-woocommerce' ), untrailingslashit( home_url() ) ) );

		return $checks;
	}

	/* ------------------------------------------------------------------ *
	 * Test invoice (creates a real invoice)
	 * ------------------------------------------------------------------ */

	public static function ajax_test_invoice() {
		$gateway = self::guard();
		$api     = $gateway->api();
		$ref     = 'WCTEST' . time();

		$result = $api->request(
			'10.00',
			$ref,
			__( 'Test invoice from WooCommerce settings (safe to ignore)', 'cryptodax-payment-gateway-for-woocommerce' ),
			WC()->api_request_url( 'WC_Gateway_CryptoDAX' ),
			home_url( '/' ),
			wc_get_cart_url(),
			5
		);

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$code = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			if ( 401 === $code || 403 === $code ) {
				$gateway->store_key_status( 'invalid', $code, $result->get_error_message() );
			}
			wp_send_json_error(
				array(
					'code'    => $code,
					'message' => $result->get_error_message(),
					'hint'    => 403 === $code
						? __( 'The key may not create invoices. Create a key with the "invoices" permission in the CryptoDAX dashboard (Profile → API Key), paste it above and save.', 'cryptodax-payment-gateway-for-woocommerce' )
						: ( 401 === $code ? __( 'Key not recognised. Copy the full key again and check live vs sandbox API URL.', 'cryptodax-payment-gateway-for-woocommerce' ) : '' ),
				)
			);
		}

		$gateway->store_key_status( 'valid', 201 );

		$invoice_id = sanitize_text_field( (string) $result['invoice_id'] );
		$read       = $api->get_invoice( $invoice_id );
		$gateway->log( 'Test invoice ' . $invoice_id . ' created from the settings page (ref ' . $ref . ').', 'info' );

		wp_send_json_success(
			array(
				'invoice_id' => $invoice_id,
				'reference'  => $ref,
				'checkout'   => $api->checkout_url( $invoice_id ),
				'read_ok'    => ! is_wp_error( $read ),
				'status'     => is_wp_error( $read ) ? $read->get_error_message() : (string) ( $read['status'] ?? '' ),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Panel HTML + script
	 * ------------------------------------------------------------------ */

	public static function render() {
		$saved   = get_option( 'cryptodax_wc_key_status', array() );
		$checked = ! empty( $saved['checked'] ) ? (int) $saved['checked'] : 0;
		?>
		<h2 id="cryptodax-api-check"><?php esc_html_e( 'API check', 'cryptodax-payment-gateway-for-woocommerce' ); ?></h2>
		<p class="description" style="max-width:780px;">
			<?php esc_html_e( 'Tests the saved settings against the CryptoDAX API: server reachable, key accepted and allowed to create invoices, currency, webhook URL and background check. Save first if you changed anything.', 'cryptodax-payment-gateway-for-woocommerce' ); ?>
			<?php if ( $checked ) : ?>
				<br>
				<?php
				/* translators: 1: time ago, 2: state */
				printf( esc_html__( 'Last key check: %1$s ago — %2$s.', 'cryptodax-payment-gateway-for-woocommerce' ), esc_html( human_time_diff( $checked ) ), '<strong>' . esc_html( (string) ( $saved['state'] ?? '' ) ) . '</strong>' );
				?>
			<?php endif; ?>
		</p>
		<p>
			<button type="button" class="button button-secondary" id="cryptodax-run-check"><?php esc_html_e( 'Run API check', 'cryptodax-payment-gateway-for-woocommerce' ); ?></button>
			<button type="button" class="button" id="cryptodax-test-invoice"><?php esc_html_e( 'Create test invoice (10 USD)', 'cryptodax-payment-gateway-for-woocommerce' ); ?></button>
			<span class="spinner" id="cryptodax-check-spinner" style="float:none;margin-top:0;"></span>
		</p>
		<p class="description"><?php esc_html_e( 'The test invoice is real but expires after 5 minutes; nobody is charged unless they pay it. It is the definite proof that checkout will work.', 'cryptodax-payment-gateway-for-woocommerce' ); ?></p>
		<div id="cryptodax-check-result" style="max-width:900px;"></div>
		<?php
	}
}
