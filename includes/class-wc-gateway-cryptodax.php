<?php
/**
 * CryptoDAX WooCommerce payment gateway.
 *
 * Flow:
 *  1. process_payment()  -> creates a CryptoDAX invoice and redirects the
 *                           buyer to https://pay.cryptodax.io/invoice/{id}.
 *  2. handle_callback()  -> CryptoDAX POSTs a signed webhook to callback_url
 *                           (HMAC-SHA256 of the raw body, X-Webhook-Signature).
 *                           The order is then re-checked against the API;
 *                           the webhook body itself is never trusted.
 *  3. check_pending_orders() (WP-Cron, every 5 min) -> looks up unpaid
 *                           orders in case a webhook was missed.
 *
 * The CryptoDAX payment page does not send the buyer back to the shop.
 *
 * @package CryptoDAX_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- WC_Gateway_* is the WooCommerce naming convention, and the webhook URL is built from this name.
class WC_Gateway_CryptoDAX extends WC_Payment_Gateway {

	const META_INVOICE_ID  = '_cryptodax_invoice_id';
	const META_ORDER_REF   = '_cryptodax_order_ref';
	const META_CREATED_AT  = '_cryptodax_invoice_created';
	const META_LAST_STATUS = '_cryptodax_last_status';
	const META_ATTEMPT     = '_cryptodax_attempt';

	/** @var string */
	public $api_key;

	/** @var string */
	public $api_url;

	/** @var string */
	public $checkout_base;

	/** @var int */
	public $expire_minutes;

	/** @var bool */
	public $debug;

	public function __construct() {
		$this->id                 = 'cryptodax';
		$this->icon               = apply_filters( 'cryptodax_wc_icon', CRYPTODAX_WC_URL . 'assets/images/cryptodax-icon.png' );
		$this->has_fields         = false;
		$this->method_title       = __( 'CryptoDAX', 'cryptodax-payment-gateway-for-woocommerce' );
		$this->method_description = __( 'Accept crypto payments through the CryptoDAX payment gateway. Buyers are sent to the CryptoDAX checkout page and returned to your shop after paying.', 'cryptodax-payment-gateway-for-woocommerce' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title          = $this->get_option( 'title' );
		$this->description    = $this->get_option( 'description' );
		$this->api_key        = $this->get_option( 'api_key' );
		$this->api_url        = $this->get_option( 'api_url', 'https://pay.cryptodax.io/api' );
		$this->checkout_base  = $this->get_option( 'checkout_url', 'https://pay.cryptodax.io' );
		$this->expire_minutes = max( 5, absint( $this->get_option( 'expire_minutes', 30 ) ) );
		$this->debug          = 'yes' === $this->get_option( 'debug', 'no' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_api_wc_gateway_cryptodax', array( $this, 'handle_callback' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Settings
	 * ------------------------------------------------------------------ */

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable/Disable', 'cryptodax-payment-gateway-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable CryptoDAX payments', 'cryptodax-payment-gateway-for-woocommerce' ),
				'default' => 'no',
			),
			'title'          => array(
				'title'       => __( 'Title', 'cryptodax-payment-gateway-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Shown to the buyer at checkout.', 'cryptodax-payment-gateway-for-woocommerce' ),
				'default'     => __( 'Pay with crypto (CryptoDAX)', 'cryptodax-payment-gateway-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'    => array(
				'title'   => __( 'Description', 'cryptodax-payment-gateway-for-woocommerce' ),
				'type'    => 'textarea',
				'default' => __( 'Pay with BTC, ETH, USDT, TRX, BNB, LTC and more. You will be redirected to the secure CryptoDAX checkout.', 'cryptodax-payment-gateway-for-woocommerce' ),
			),
			'api_key'        => array(
				'title'       => __( 'API key', 'cryptodax-payment-gateway-for-woocommerce' ),
				'type'        => 'secret',
				'description' => $this->api_key_description(),
				'default'     => '',
			),
			'expire_minutes' => array(
				'title'             => __( 'Invoice lifetime (minutes)', 'cryptodax-payment-gateway-for-woocommerce' ),
				'type'              => 'number',
				'default'           => 30,
				'custom_attributes' => array(
					'min'  => 5,
					'step' => 1,
				),
			),
			'webhook_secret' => array(
				'title'       => __( 'Webhook secret (optional)', 'cryptodax-payment-gateway-for-woocommerce' ),
				'type'        => 'secret',
				'generate'    => true,
				'description' => $this->webhook_description(),
				'default'     => '',
			),
			'advanced'       => array(
				'title' => __( 'Advanced', 'cryptodax-payment-gateway-for-woocommerce' ),
				'type'  => 'title',
			),
			'api_url'        => array(
				'title'       => __( 'API URL', 'cryptodax-payment-gateway-for-woocommerce' ),
				'type'        => 'url',
				'default'     => 'https://pay.cryptodax.io/api',
				'description' => __( 'Change only for the sandbox you received from CryptoDAX support.', 'cryptodax-payment-gateway-for-woocommerce' ),
			),
			'checkout_url'   => array(
				'title'   => __( 'Checkout URL', 'cryptodax-payment-gateway-for-woocommerce' ),
				'type'    => 'url',
				'default' => 'https://pay.cryptodax.io',
			),
			'debug'          => array(
				'title'       => __( 'Debug log', 'cryptodax-payment-gateway-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Log API traffic', 'cryptodax-payment-gateway-for-woocommerce' ),
				'default'     => 'no',
				'description' => __( 'Logs go to WooCommerce → Status → Logs (source: cryptodax). Webhook bodies, keys, signatures and payment details are never logged.', 'cryptodax-payment-gateway-for-woocommerce' ),
			),
		);
	}

	/**
	 * Red warning: the shop address must be saved in the CryptoDAX dashboard,
	 * or CryptoDAX refuses the callback_url and no webhook arrives.
	 */
	private function webhook_description() {
		$home = untrailingslashit( home_url() );
		$url  = WC()->api_request_url( 'WC_Gateway_CryptoDAX' );

		$html  = '<span style="display:block;margin:6px 0;padding:10px 12px;border-left:4px solid #d63638;background:#fcf0f1;color:#8a2424;">';
		$html .= '<strong>' . esc_html__( 'Required:', 'cryptodax-payment-gateway-for-woocommerce' ) . '</strong> ';
		$html .= sprintf(
			/* translators: 1: site address, 2: dashboard link */
			esc_html__( 'Save %1$s as “Storefront Website” in your CryptoDAX dashboard (%2$s → Profile → Business Information). If it does not match this site’s domain, CryptoDAX rejects the payment callback and orders will only update through the 5-minute background check.', 'cryptodax-payment-gateway-for-woocommerce' ),
			'<code>' . esc_html( $home ) . '</code>',
			'<a href="' . esc_url( self::dashboard_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'dashboard', 'cryptodax-payment-gateway-for-woocommerce' ) . '</a>'
		);
		$html .= '<br>' . esc_html__( 'Webhooks are sent to:', 'cryptodax-payment-gateway-for-woocommerce' ) . ' <code>' . esc_html( $url ) . '</code>';
		$html .= '</span>';

		$html .= esc_html__( 'Optional. Without it, every webhook is still re-checked against the CryptoDAX API before an order is marked paid. With it, forged webhooks are rejected right away. Use the secret from your CryptoDAX webhook settings, or click Generate, copy it, and save the same value in the dashboard.', 'cryptodax-payment-gateway-for-woocommerce' );
		return $html;
	}

	/**
	 * Secret field: the stored value is never printed into the page.
	 * Leaving it empty keeps the saved value; a checkbox removes it.
	 */
	public function generate_secret_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$data      = wp_parse_args(
			$data,
			array(
				'title'       => '',
				'description' => '',
				'generate'    => false,
			)
		);
		$saved     = (string) $this->get_option( $key );
		$has_value = '' !== $saved;

		$placeholder = $has_value
			/* translators: %s: last 4 characters of the saved secret */
			? sprintf( __( 'Saved (…%s). Leave empty to keep it.', 'cryptodax-payment-gateway-for-woocommerce' ), substr( $saved, -4 ) )
			: __( 'Not set', 'cryptodax-payment-gateway-for-woocommerce' );

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?></label>
			</th>
			<td class="forminp">
				<fieldset>
					<input class="input-text regular-input" type="password" autocomplete="new-password" spellcheck="false"
						name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>"
						value="" placeholder="<?php echo esc_attr( $placeholder ); ?>" style="font-family:monospace;" />
					<?php if ( $data['generate'] ) : ?>
						<button type="button" class="button cryptodax-generate" data-target="<?php echo esc_attr( $field_key ); ?>"><?php esc_html_e( 'Generate', 'cryptodax-payment-gateway-for-woocommerce' ); ?></button>
						<button type="button" class="button cryptodax-copy" data-target="<?php echo esc_attr( $field_key ); ?>" disabled><?php esc_html_e( 'Copy', 'cryptodax-payment-gateway-for-woocommerce' ); ?></button>
					<?php endif; ?>
					<?php if ( $has_value ) : ?>
						<br><label style="display:inline-block;margin-top:6px;">
							<input type="checkbox" name="<?php echo esc_attr( $field_key ); ?>_clear" value="1" />
							<?php esc_html_e( 'Remove saved value', 'cryptodax-payment-gateway-for-woocommerce' ); ?>
						</label>
					<?php endif; ?>
					<p class="description"><?php echo wp_kses_post( $data['description'] ); ?></p>
				</fieldset>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/**
	 * Keep the saved secret when the field is submitted empty.
	 * A secret must be stored exactly as typed, so one that sanitizing would
	 * change is refused instead of being silently altered.
	 */
	public function validate_secret_field( $key, $value ) {
		$post_data = $this->get_post_data();
		if ( ! empty( $post_data[ $this->get_field_key( $key ) . '_clear' ] ) ) {
			return '';
		}
		$saved = (string) $this->get_option( $key );
		$value = trim( wp_unslash( (string) $value ) );
		if ( '' === $value ) {
			return $saved;
		}
		if ( sanitize_text_field( $value ) !== $value ) {
			/* translators: %s: field name */
			WC_Admin_Settings::add_error( sprintf( __( '%s contains characters that are not allowed. The previous value was kept.', 'cryptodax-payment-gateway-for-woocommerce' ), $this->form_fields[ $key ]['title'] ) );
			return $saved;
		}
		return $value;
	}

	/**
	 * Accept only a well-formed http(s) URL; otherwise keep the saved one.
	 */
	public function validate_url_field( $key, $value ) {
		$value = trim( wp_unslash( (string) $value ) );
		$url   = esc_url_raw( $value, array( 'http', 'https' ) );
		if ( '' === $url || $url !== $value || ! wp_parse_url( $url, PHP_URL_HOST ) ) {
			/* translators: %s: field name */
			WC_Admin_Settings::add_error( sprintf( __( '%s is not a valid URL. The previous value was kept.', 'cryptodax-payment-gateway-for-woocommerce' ), $this->form_fields[ $key ]['title'] ) );
			return (string) $this->get_option( $key );
		}
		return $url;
	}

	/**
	 * Where merchants sign up and copy their key. Filterable for white-label use.
	 */
	public static function dashboard_url() {
		return apply_filters( 'cryptodax_wc_dashboard_url', CRYPTODAX_WC_DASHBOARD_URL );
	}

	/**
	 * Status of the saved key, as found by the last check on save.
	 *
	 * @return string valid|invalid|unknown|empty|unchecked
	 */
	public function key_state() {
		$key = trim( (string) $this->get_option( 'api_key' ) );
		if ( '' === $key ) {
			return 'empty';
		}
		$saved = get_option( 'cryptodax_wc_key_status', array() );
		if ( empty( $saved['hash'] ) || ! hash_equals( $saved['hash'], wp_hash( $key ) ) ) {
			return 'unchecked';
		}
		return (string) $saved['state'];
	}

	private function api_key_description() {
		$state  = $this->key_state();
		$badges = array(
			'valid'     => array( '#008a20', __( '✔ Key is valid.', 'cryptodax-payment-gateway-for-woocommerce' ) ),
			'invalid'   => array( '#d63638', __( '✖ Key was rejected by CryptoDAX. The gateway is hidden at checkout until you fix it.', 'cryptodax-payment-gateway-for-woocommerce' ) ),
			'unknown'   => array( '#996800', __( '⚠ Could not verify the key right now. It will be used as entered.', 'cryptodax-payment-gateway-for-woocommerce' ) ),
			'unchecked' => array( '#996800', __( 'Save the settings to verify the key.', 'cryptodax-payment-gateway-for-woocommerce' ) ),
		);

		$html = '';
		if ( isset( $badges[ $state ] ) ) {
			$html .= '<strong style="color:' . esc_attr( $badges[ $state ][0] ) . '">' . esc_html( $badges[ $state ][1] ) . '</strong><br>';
		}
		$html .= sprintf(
			/* translators: %s: link to the CryptoDAX merchant dashboard */
			__( 'No key yet? %s — sign up (no KYC), then create a key in Profile → API Key (it is shown only once).', 'cryptodax-payment-gateway-for-woocommerce' ),
			'<a href="' . esc_url( self::dashboard_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Create a free CryptoDAX merchant account', 'cryptodax-payment-gateway-for-woocommerce' ) . '</a>'
		);
		return $html;
	}

	/**
	 * Save settings, then check the key against the API.
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();

		$this->api_key = trim( (string) $this->get_option( 'api_key' ) );
		$this->api_url = $this->get_option( 'api_url', 'https://pay.cryptodax.io/api' );

		$result = $this->api()->check_key();
		$this->store_key_status( $result['state'], $result['code'], $result['message'] );

		if ( 'invalid' === $result['state'] ) {
			WC_Admin_Settings::add_error(
				sprintf(
					/* translators: %s: reason from the API */
					__( 'CryptoDAX rejected this API key (%s). Check that you copied the whole key, that it has the "invoices" scope, and that it matches the API URL (live or sandbox).', 'cryptodax-payment-gateway-for-woocommerce' ),
					$result['message']
				)
			);
		} elseif ( 'unknown' === $result['state'] ) {
			WC_Admin_Settings::add_error(
				sprintf(
					/* translators: %s: error detail */
					__( 'Settings saved, but the API key could not be verified (%s). Payments will still try to use it.', 'cryptodax-payment-gateway-for-woocommerce' ),
					$result['message']
				)
			);
		} elseif ( 'valid' === $result['state'] ) {
			WC_Admin_Settings::add_message( __( 'CryptoDAX API key verified.', 'cryptodax-payment-gateway-for-woocommerce' ) );
		}

		// Rebuild the description so the badge reflects the new state.
		$this->init_form_fields();
		return $saved;
	}

	/**
	 * Remember the result of a key check (settings save, API check panel,
	 * or a live checkout that was refused).
	 */
	public function store_key_status( $state, $code = 0, $message = '' ) {
		$key = trim( (string) $this->get_option( 'api_key' ) );
		update_option(
			'cryptodax_wc_key_status',
			array(
				'state'   => (string) $state,
				'code'    => (int) $code,
				'message' => (string) $message,
				'hash'    => '' === $key ? '' : wp_hash( $key ),
				'checked' => time(),
			),
			false
		);
	}

	public function admin_options() {
		if ( 'USD' !== get_woocommerce_currency() ) {
			echo '<div class="notice notice-warning inline"><p>' .
				esc_html__( 'CryptoDAX invoices are priced in USD. Set your store currency to USD (WooCommerce → Settings → General); the gateway is hidden at checkout until then.', 'cryptodax-payment-gateway-for-woocommerce' ) .
				'</p></div>';
		}
		parent::admin_options();
		CryptoDAX_Admin_Check::render();
	}

	/**
	 * Checkout logo, kept small regardless of theme CSS.
	 */
	public function get_icon() {
		if ( ! $this->icon ) {
			return parent::get_icon();
		}
		$html = '<img src="' . esc_url( WC_HTTPS::force_https_url( $this->icon ) ) . '" alt="' . esc_attr__( 'CryptoDAX', 'cryptodax-payment-gateway-for-woocommerce' ) . '" width="24" height="24" style="width:24px;height:24px;max-height:24px;vertical-align:middle;margin-inline-start:6px;border-radius:5px;" />';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter, applied here as in the parent method.
		return apply_filters( 'woocommerce_gateway_icon', $html, $this->id );
	}

	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		if ( empty( $this->api_key ) || 'invalid' === $this->key_state() ) {
			return false;
		}
		return 'USD' === get_woocommerce_currency();
	}

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	public function api() {
		return new CryptoDAX_API( $this->api_key, $this->api_url, $this->checkout_base, array( $this, 'log' ) );
	}

	public function log( $message, $level = 'error' ) {
		if ( 'debug' === $level && ! $this->debug ) {
			return;
		}
		wc_get_logger()->log( $level, $message, array( 'source' => 'cryptodax' ) );
	}

	private function callback_url( WC_Order $order ) {
		return add_query_arg(
			array(
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			),
			WC()->api_request_url( 'WC_Gateway_CryptoDAX' )
		);
	}

	private function success_url( WC_Order $order ) {
		return $this->get_return_url( $order );
	}

	private function cancel_url( WC_Order $order ) {
		return $order->get_checkout_payment_url();
	}

	/**
	 * An existing invoice can be reused while it has not expired.
	 */
	private function reusable_invoice( WC_Order $order ) {
		$invoice_id = $order->get_meta( self::META_INVOICE_ID );
		$created    = (int) $order->get_meta( self::META_CREATED_AT );
		$last       = (string) $order->get_meta( self::META_LAST_STATUS );

		if ( ! $invoice_id || ! $created ) {
			return '';
		}
		if ( in_array( $last, array( 'expired', 'cancelled', 'canceled', 'failed' ), true ) ) {
			return '';
		}
		// Leave a 2-minute margin so the buyer isn't sent to an invoice about to expire.
		if ( time() > $created + ( $this->expire_minutes - 2 ) * MINUTE_IN_SECONDS ) {
			return '';
		}
		return $invoice_id;
	}

	/* ------------------------------------------------------------------ *
	 * Checkout
	 * ------------------------------------------------------------------ */

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'result' => 'failure' );
		}

		// The store currency can differ from the order's own (multi-currency stores, order-pay page).
		if ( 'USD' !== $order->get_currency() ) {
			wc_add_notice( __( 'CryptoDAX accepts orders in USD only. Please choose another payment method.', 'cryptodax-payment-gateway-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$api        = $this->api();
		$invoice_id = $this->reusable_invoice( $order );

		if ( ! $invoice_id ) {
			$attempt   = (int) $order->get_meta( self::META_ATTEMPT ) + 1;
			// API accepts only [A-Za-z0-9]: e.g. order 14, attempt 1 -> "WC14A1".
			$order_ref = 'WC' . $order->get_id() . 'A' . $attempt;

			$description = sprintf(
				/* translators: 1: order number, 2: site name */
				__( 'Order #%1$s at %2$s', 'cryptodax-payment-gateway-for-woocommerce' ),
				$order->get_order_number(),
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
			);

			$this->log( 'Creating invoice for order ' . $order->get_id() . ' ref ' . $order_ref, 'debug' );

			$result = $api->request(
				wc_format_decimal( $order->get_total(), 2 ),
				$order_ref,
				$description,
				$this->callback_url( $order ),
				$this->success_url( $order ),
				$this->cancel_url( $order ),
				$this->expire_minutes
			);

			if ( is_wp_error( $result ) ) {
				$data = $result->get_error_data();
				$code = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
				if ( 401 === $code || 403 === $code ) {
					// Key refused: hide the gateway until the admin fixes it.
					$this->store_key_status( 'invalid', $code, $result->get_error_message() );
					$this->log( 'Invoice refused with HTTP ' . $code . '; gateway hidden until the key is fixed.' );
				}
				wc_add_notice( __( 'Could not start the crypto payment. Please try again or choose another payment method.', 'cryptodax-payment-gateway-for-woocommerce' ), 'error' );
				/* translators: %s: error message */
				$order->add_order_note( sprintf( __( 'CryptoDAX invoice creation failed: %s', 'cryptodax-payment-gateway-for-woocommerce' ), $result->get_error_message() ) );
				return array( 'result' => 'failure' );
			}

			$invoice_id = $result['invoice_id'];

			$order->update_meta_data( self::META_ATTEMPT, $attempt );
			$order->update_meta_data( self::META_ORDER_REF, $order_ref );
			$order->update_meta_data( self::META_INVOICE_ID, $invoice_id );
			$order->update_meta_data( self::META_CREATED_AT, time() );
			$order->delete_meta_data( self::META_LAST_STATUS );
			$order->add_order_note(
				sprintf(
					/* translators: 1: invoice id, 2: payment page URL */
					__( 'CryptoDAX invoice created: %1$s — payment page: %2$s', 'cryptodax-payment-gateway-for-woocommerce' ),
					$invoice_id,
					$api->checkout_url( $invoice_id )
				)
			);
			$order->save();
		}

		$redirect = $api->checkout_url( $invoice_id );
		$this->log( 'Redirecting order ' . $order->get_id() . ' to the payment page.', 'debug' );

		return array(
			'result'   => 'success',
			'redirect' => $redirect,
		);
	}

	/* ------------------------------------------------------------------ *
	 * Verification
	 * ------------------------------------------------------------------ */

	/**
	 * Check an order against the API and update its status.
	 *
	 * @param WC_Order    $order
	 * @param string|null $trans_id Optional tx hash supplied by the callback.
	 * @return string Invoice status as reported by verify().
	 */
	public function sync_order( WC_Order $order, $trans_id = null ) {
		if ( $order->is_paid() ) {
			return 'paid';
		}

		$invoice_id = (string) $order->get_meta( self::META_INVOICE_ID );
		if ( '' === $invoice_id ) {
			return '';
		}

		$lock = 'cryptodax_lock_' . $order->get_id();
		if ( get_transient( $lock ) ) {
			return (string) $order->get_meta( self::META_LAST_STATUS );
		}
		set_transient( $lock, 1, 30 );

		try {
			$result = $this->api()->verify( $invoice_id, $trans_id );
			if ( is_wp_error( $result ) ) {
				return '';
			}

			$status = (string) ( $result['status'] ?? '' );
			$this->log( 'Verified order ' . $order->get_id() . ': status "' . $status . '", transactions: ' . count( $result['tx_hashes'] ?? array() ), 'debug' );

			$last   = (string) $order->get_meta( self::META_LAST_STATUS );

			if ( in_array( $status, CryptoDAX_API::PAID_STATUSES, true ) && ! empty( $result['tx_hash'] ) ) {
				// Already flagged for manual review: don't re-add notes every cron run.
				if ( in_array( $last, array( 'mismatch', 'amount_mismatch' ), true ) ) {
					return $last;
				}
				$expected_ref = (string) $order->get_meta( self::META_ORDER_REF );
				$returned_ref = isset( $result['invoice_id'] ) ? (string) $result['invoice_id'] : '';
				if ( '' !== $returned_ref && '' !== $expected_ref && $returned_ref !== $expected_ref ) {
					/* translators: 1: returned reference, 2: expected reference */
					$order->add_order_note( sprintf( __( 'CryptoDAX: invoice reference mismatch (%1$s ≠ %2$s). Payment not applied.', 'cryptodax-payment-gateway-for-woocommerce' ), sanitize_text_field( $returned_ref ), $expected_ref ) );
					$this->save_status( $order, 'mismatch' );
					return 'mismatch';
				}

				if ( 'USD' !== $order->get_currency() ) {
					/* translators: %s: order currency code */
					$order->update_status( 'on-hold', sprintf( __( 'CryptoDAX: invoice was paid in USD but the order currency is %s. Check manually.', 'cryptodax-payment-gateway-for-woocommerce' ), $order->get_currency() ) );
					$this->save_status( $order, 'mismatch' );
					return 'mismatch';
				}

				$paid_amount = isset( $result['amount'] ) ? (float) $result['amount'] : null;
				if ( null !== $paid_amount && $paid_amount + 0.01 < (float) $order->get_total() ) {
					/* translators: 1: invoice amount, 2: order total */
					$order->update_status( 'on-hold', sprintf( __( 'CryptoDAX: invoice amount %1$s is below the order total %2$s. Check manually.', 'cryptodax-payment-gateway-for-woocommerce' ), $paid_amount, $order->get_total() ) );
					$this->save_status( $order, 'amount_mismatch' );
					return 'amount_mismatch';
				}

				$tx_hash = sanitize_text_field( (string) $result['tx_hash'] );
				$this->save_status( $order, $status );
				$order->add_order_note(
					sprintf(
						/* translators: 1: status, 2: tx hash */
						__( 'CryptoDAX payment confirmed (%1$s). TX: %2$s', 'cryptodax-payment-gateway-for-woocommerce' ),
						$status,
						$tx_hash
					)
				);
				$order->payment_complete( $tx_hash );
				return $status;
			}

			if ( $status === $last ) {
				return $status;
			}

			switch ( $status ) {
				case 'unverified':
					$order->add_order_note( __( 'CryptoDAX reports the invoice as paid but no matching transaction was found. Not applied.', 'cryptodax-payment-gateway-for-woocommerce' ) );
					break;
				case 'underpaid':
				case 'partially_paid':
					$order->update_status( 'on-hold', __( 'CryptoDAX: invoice underpaid. Settle it from the CryptoDAX dashboard.', 'cryptodax-payment-gateway-for-woocommerce' ) );
					break;
				case 'expired':
				case 'cancelled':
				case 'canceled':
				case 'failed':
					if ( $order->has_status( 'pending' ) ) {
						/* translators: %s: invoice status */
						$order->update_status( 'failed', sprintf( __( 'CryptoDAX invoice %s.', 'cryptodax-payment-gateway-for-woocommerce' ), $status ) );
					}
					break;
			}

			$this->save_status( $order, $status );
			return $status;
		} finally {
			delete_transient( $lock );
		}
	}

	private function save_status( WC_Order $order, $status ) {
		$order->update_meta_data( self::META_LAST_STATUS, $status );
		$order->save();
	}

	/**
	 * Tx hash hint from a callback, or null when it is not a plausible hash.
	 * Covers hex, base58 and base64 hashes.
	 */
	private static function clean_tx_hash( $value ) {
		return is_string( $value ) && preg_match( '/^[A-Za-z0-9+\/=_-]{1,128}$/D', $value ) ? $value : null;
	}

	/**
	 * callback_url endpoint: /?wc-api=WC_Gateway_CryptoDAX&order_id=..&key=..
	 * Works for both the buyer's browser (GET) and a server-to-server call (POST).
	 */
	public function handle_callback() {
		// phpcs:disable WordPress.Security.NonceVerification -- external callback; authenticated by order key and re-verified against the API.
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';

		$trans_id = null;
		foreach ( array( 'tx_hash', 'trans_id', 'txid' ) as $field ) {
			if ( ! empty( $_REQUEST[ $field ] ) ) {
				$trans_id = self::clean_tx_hash( sanitize_text_field( wp_unslash( $_REQUEST[ $field ] ) ) );
				break;
			}
		}
		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
		$sig     = isset( $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ) ) : '';
		$event   = isset( $_SERVER['HTTP_X_WEBHOOK_EVENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WEBHOOK_EVENT'] ) ) : '';
		// phpcs:enable
		if ( ! preg_match( '/^[a-z_.]{1,40}$/D', $event ) ) {
			$event = 'unknown';
		}

		if ( $is_post ) {
			// Raw body: the signature is over the exact bytes, so it must not be sanitized
			// or re-encoded. It is never stored, printed or logged; the only value read
			// from it below is the tx hash, which is validated first.
			$raw    = (string) file_get_contents( 'php://input' );
			$secret = trim( (string) $this->get_option( 'webhook_secret' ) );

			if ( '' !== $secret ) {
				$expected = hash_hmac( 'sha256', $raw, $secret );
				if ( '' === $sig || ! hash_equals( $expected, strtolower( $sig ) ) ) {
					$this->log( 'Webhook rejected: bad signature (event ' . $event . ', order ' . $order_id . ')' );
					wp_send_json( array( 'ok' => false, 'error' => 'invalid signature' ), 401 );
				}
			} else {
				$this->log( 'Webhook received without a webhook secret configured; relying on API re-check.', 'debug' );
			}

			// Take tx hash from the payload only as a hint; verify() still checks it against the API.
			$payload = json_decode( $raw, true );
			$this->log( 'Webhook ' . $event . ' for order ' . $order_id . ' (' . strlen( $raw ) . ' bytes, ' . ( is_array( $payload ) ? 'valid' : 'invalid' ) . ' JSON)', 'debug' );
			if ( null === $trans_id && is_array( $payload ) && ! empty( $payload['payment']['transactions'] ) && is_array( $payload['payment']['transactions'] ) ) {
				$last = end( $payload['payment']['transactions'] );
				if ( is_array( $last ) && ! empty( $last['tx_hash'] ) ) {
					$trans_id = self::clean_tx_hash( $last['tx_hash'] );
				}
			}
		}

		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order || ! hash_equals( $order->get_order_key(), $key ) || $order->get_payment_method() !== $this->id ) {
			if ( $is_post ) {
				wp_send_json( array( 'ok' => false ), 404 );
			}
			wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
			exit;
		}

		$status = $this->sync_order( $order, $trans_id );

		if ( $is_post ) {
			wp_send_json( array( 'ok' => true, 'status' => $status ), 200 );
		}

		if ( $order->is_paid() || in_array( $status, array( 'pending', 'confirming', 'processing', '' ), true ) ) {
			wp_safe_redirect( $this->get_return_url( $order ) );
			exit;
		}

		if ( in_array( $status, array( 'expired', 'cancelled', 'canceled', 'failed' ), true ) ) {
			wc_add_notice( __( 'The crypto invoice expired or was cancelled. You can try paying again.', 'cryptodax-payment-gateway-for-woocommerce' ), 'error' );
			wp_safe_redirect( $order->get_checkout_payment_url() );
			exit;
		}

		wp_safe_redirect( $this->get_return_url( $order ) );
		exit;
	}

	/**
	 * Thank-you page: re-check once and tell the buyer where things stand.
	 */
	public function thankyou_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( ! $order->is_paid() ) {
			$this->sync_order( $order );
		}
		if ( $order->is_paid() ) {
			echo '<p>' . esc_html__( 'Your crypto payment has been confirmed. Thank you!', 'cryptodax-payment-gateway-for-woocommerce' ) . '</p>';
		} elseif ( $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			echo '<p>' . esc_html__( 'We are waiting for blockchain confirmations. Your order will update automatically once the payment is confirmed.', 'cryptodax-payment-gateway-for-woocommerce' ) . '</p>';
		}
	}

	/**
	 * Cron: verify recent unpaid CryptoDAX orders.
	 */
	public static function check_pending_orders() {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		if ( empty( $gateways['cryptodax'] ) || ! $gateways['cryptodax'] instanceof self ) {
			return;
		}
		$gateway = $gateways['cryptodax'];

		$orders = wc_get_orders(
			array(
				'payment_method' => 'cryptodax',
				'status'         => array( 'pending', 'on-hold' ),
				'date_created'   => '>' . ( time() - 2 * DAY_IN_SECONDS ),
				'limit'          => 50,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);

		foreach ( $orders as $order ) {
			if ( $order->get_meta( self::META_INVOICE_ID ) ) {
				$gateway->sync_order( $order );
			}
		}
	}
}
