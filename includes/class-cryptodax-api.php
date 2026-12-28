<?php
/**
 * Thin client for the CryptoDAX merchant API.
 *
 * Mirrors the Python sample:
 *   request()  -> POST /v1/invoices, returns invoice_id
 *   verify()   -> GET /v1/invoices/{id} + GET /v1/merchant/payment/{id} (public),
 *                 and checks the tx hash against that invoice.
 *
 * @package CryptoDAX_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CryptoDAX_API {

	const PAID_STATUSES = array( 'paid', 'overpaid' );

	/** @var string */
	private $api_key;

	/** @var string */
	private $api_url;

	/** @var string */
	private $checkout_url;

	/** @var callable|null */
	private $logger;

	public function __construct( $api_key, $api_url = 'https://pay.cryptodax.io/api', $checkout_url = 'https://pay.cryptodax.io', $logger = null ) {
		$this->api_key      = trim( (string) $api_key );
		$this->api_url      = untrailingslashit( $api_url );
		$this->checkout_url = untrailingslashit( $checkout_url );
		$this->logger       = $logger;
	}

	/**
	 * Create an invoice.
	 *
	 * @param string $amount         Amount in USD, e.g. "19.90".
	 * @param string $order_id       Merchant order reference.
	 * @param string $description    Free text.
	 * @param string $callback_url   Server webhook URL (not the buyer return URL).
	 * @param string $success_url    Buyer browser return URL after paid (checkout success_url).
	 * @param string $cancel_url     Buyer browser return URL after expire/cancel.
	 * @param int    $expire_minutes Invoice lifetime.
	 * @return array|WP_Error Decoded response body (contains invoice_id) or error.
	 */
	public function request( $amount, $order_id, $description, $callback_url, $success_url = '', $cancel_url = '', $expire_minutes = 30 ) {
		$body = array(
			'amount'         => (string) $amount,
			'currency'       => 'USD',
			'order_id'       => (string) $order_id,
			'description'    => (string) $description,
			'callback_url'   => (string) $callback_url,
			'success_url'    => (string) $success_url,
			'cancel_url'     => (string) $cancel_url,
			'expire_minutes' => (int) $expire_minutes,
		);
		if ( '' === $body['success_url'] ) {
			unset( $body['success_url'] );
		}
		if ( '' === $body['cancel_url'] ) {
			unset( $body['cancel_url'] );
		}

		$response = wp_remote_post(
			$this->api_url . '/v1/invoices',
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->api_key,
					'Accept'        => 'application/json',
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log( 'Invoice request failed: ' . $response->get_error_message() );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 201 !== $code || empty( $data['invoice_id'] ) ) {
			// Log the reason only: an error body may repeat the request, including the order key.
			$this->log( 'Invoice request returned HTTP ' . $code . ': ' . self::error_message( $code, $data ) );
			return new WP_Error( 'cryptodax_invoice_failed', self::error_message( $code, $data ), array( 'status' => $code ) );
		}
		if ( ! is_string( $data['invoice_id'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $data['invoice_id'] ) ) {
			$this->log( 'Invoice request returned a malformed invoice id.' );
			return new WP_Error( 'cryptodax_bad_invoice_id', __( 'CryptoDAX returned an invalid invoice ID.', 'cryptodax-payment-gateway-for-woocommerce' ), array( 'status' => $code ) );
		}

		return $data;
	}

	/**
	 * Verify an invoice.
	 *
	 * @param string      $invoice_id Invoice id returned by request().
	 * @param string|null $trans_id   Optional tx hash to match. When null, any tx
	 *                                hash that belongs to the invoice is accepted.
	 * @return array|WP_Error {status, amount?, tx_hash?, invoice_id?}
	 */
	public function verify( $invoice_id, $trans_id = null ) {
		$invoice = $this->get( '/v1/invoices/' . rawurlencode( $invoice_id ) );
		if ( is_wp_error( $invoice ) ) {
			return $invoice;
		}
		$payment = $this->get( '/v1/merchant/payment/' . rawurlencode( $invoice_id ) );
		if ( is_wp_error( $payment ) ) {
			return $payment;
		}

		$tx_hashes = array();
		foreach ( (array) ( $payment['payments'] ?? array() ) as $p ) {
			foreach ( (array) ( $p['transactions'] ?? array() ) as $tx ) {
				if ( ! empty( $tx['tx_hash'] ) && is_string( $tx['tx_hash'] ) ) {
					$tx_hashes[] = $tx['tx_hash'];
				}
			}
		}

		$status = isset( $invoice['status'] ) ? sanitize_text_field( $invoice['status'] ) : '';
		$paid   = in_array( $status, self::PAID_STATUSES, true );

		if ( null !== $trans_id && '' !== $trans_id ) {
			$matched = in_array( (string) $trans_id, $tx_hashes, true );
			$tx_hash = (string) $trans_id;
		} else {
			$matched = ! empty( $tx_hashes );
			$tx_hash = $matched ? end( $tx_hashes ) : '';
		}

		if ( $paid && ! $matched ) {
			return array( 'status' => 'unverified' );
		}

		$result = array( 'status' => $status );
		if ( $paid && $matched ) {
			$result['amount']     = $invoice['amount'] ?? null;
			$result['tx_hash']    = $tx_hash;
			$result['tx_hashes']  = $tx_hashes;
			$result['invoice_id'] = $invoice['order_id'] ?? null;
		}
		return $result;
	}

	/**
	 * Check whether the API key is accepted and may use invoices.
	 *
	 * Sends GET /v1/invoices/{id} for an id that does not exist. The server
	 * authenticates and checks the "invoices" scope before looking the
	 * invoice up, so:
	 *   404      -> key accepted, scope OK          => valid
	 *   401      -> key missing or wrong            => invalid
	 *   403      -> merchant inactive / no scope    => invalid
	 *   other    -> unknown (outage, id rejected…), never marks the key invalid
	 *
	 * An empty POST /v1/invoices is NOT used any more: the body is validated
	 * before authentication, so it answered 422 even for a key without the
	 * "invoices" scope and the key was wrongly shown as valid.
	 *
	 * @return array{state:string,code:int,message:string,ms:int}
	 */
	public function check_key() {
		if ( '' === $this->api_key ) {
			return array( 'state' => 'empty', 'code' => 0, 'message' => '', 'ms' => 0 );
		}
		if ( 0 !== strpos( $this->api_key, 'CD' ) ) {
			return array( 'state' => 'invalid', 'code' => 0, 'message' => __( 'CryptoDAX API keys start with "CD".', 'cryptodax-payment-gateway-for-woocommerce' ), 'ms' => 0 );
		}

		$r = $this->raw( 'GET', '/v1/invoices/cdxkeycheck000000' );

		if ( $r['error'] ) {
			return array( 'state' => 'unknown', 'code' => 0, 'message' => $r['error'], 'ms' => $r['ms'] );
		}
		if ( 404 === $r['code'] ) {
			return array( 'state' => 'valid', 'code' => 404, 'message' => '', 'ms' => $r['ms'] );
		}
		if ( 401 === $r['code'] ) {
			return array( 'state' => 'invalid', 'code' => 401, 'message' => self::error_message( 401, $r['data'], __( 'Invalid API key', 'cryptodax-payment-gateway-for-woocommerce' ) ), 'ms' => $r['ms'] );
		}
		if ( 403 === $r['code'] ) {
			return array( 'state' => 'invalid', 'code' => 403, 'message' => self::error_message( 403, $r['data'], __( 'Merchant inactive or key lacks the "invoices" scope', 'cryptodax-payment-gateway-for-woocommerce' ) ), 'ms' => $r['ms'] );
		}
		if ( $r['code'] >= 200 && $r['code'] < 300 ) {
			// Should not happen for a made-up id, but it does prove the key works.
			return array( 'state' => 'valid', 'code' => $r['code'], 'message' => '', 'ms' => $r['ms'] );
		}

		$message = self::error_message( $r['code'], $r['data'] );
		$this->log( 'Key check returned HTTP ' . $r['code'] . ': ' . $message );
		return array( 'state' => 'unknown', 'code' => $r['code'], 'message' => $message, 'ms' => $r['ms'] );
	}

	/**
	 * Is the API URL reachable at all? Uses the public payment endpoint,
	 * no key sent. Any HTTP answer below 500 means the server is up.
	 *
	 * @return array{code:int,ms:int,error:string}
	 */
	public function ping() {
		$r = $this->raw( 'GET', '/v1/merchant/payment/cdxping000000', null, false );
		return array( 'code' => $r['code'], 'ms' => $r['ms'], 'error' => $r['error'] );
	}

	/**
	 * Read one invoice (needs the key).
	 *
	 * @return array|WP_Error
	 */
	public function get_invoice( $invoice_id ) {
		return $this->get( '/v1/invoices/' . rawurlencode( $invoice_id ) );
	}

	/**
	 * Low-level request used by the admin checks.
	 *
	 * @return array{code:int,body:string,data:mixed,ms:int,error:string}
	 */
	public function raw( $method, $path, $body = null, $auth = true ) {
		$headers = array( 'Accept' => 'application/json' );
		if ( $auth ) {
			$headers['Authorization'] = 'Bearer ' . $this->api_key;
		}
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => $headers,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$start    = microtime( true );
		$response = wp_remote_request( $this->api_url . $path, $args );
		$ms       = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			$this->log( $method . ' ' . $path . ' failed: ' . $response->get_error_message() );
			return array( 'code' => 0, 'body' => '', 'data' => null, 'ms' => $ms, 'error' => $response->get_error_message() );
		}

		$raw = (string) wp_remote_retrieve_body( $response );
		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $response ),
			'body'  => $raw,
			'data'  => json_decode( $raw, true ),
			'ms'    => $ms,
			'error' => '',
		);
	}

	/**
	 * Human-readable error from an API response body.
	 * Handles Huma ({detail, errors:[{message, location}]}) and
	 * FastAPI ({detail:[{loc, msg}]}) shapes. The text comes from a remote server
	 * and ends up in logs, order notes and options, so it is sanitized here.
	 */
	public static function error_message( $code, $data, $fallback = '' ) {
		$message = $fallback ? $fallback : sprintf( 'HTTP %d', $code );
		if ( ! is_array( $data ) ) {
			return $message;
		}

		$parts = array();
		foreach ( (array) ( $data['errors'] ?? array() ) as $err ) {
			if ( is_array( $err ) && ! empty( $err['message'] ) ) {
				$field   = isset( $err['location'] ) ? preg_replace( '/^body\./', '', sanitize_text_field( $err['location'] ) ) : '';
				$parts[] = ( $field ? $field . ': ' : '' ) . sanitize_text_field( $err['message'] );
			}
		}
		if ( isset( $data['detail'] ) && is_array( $data['detail'] ) ) {
			foreach ( $data['detail'] as $err ) {
				if ( is_array( $err ) && isset( $err['msg'] ) ) {
					$field   = isset( $err['loc'] ) && is_array( $err['loc'] ) ? sanitize_text_field( end( $err['loc'] ) ) : '';
					$parts[] = ( $field ? $field . ': ' : '' ) . sanitize_text_field( $err['msg'] );
				}
			}
		}

		$detail = isset( $data['detail'] ) && is_string( $data['detail'] ) ? sanitize_text_field( $data['detail'] ) : '';
		if ( $detail && $parts ) {
			return $detail . ' — ' . implode( '; ', $parts );
		}
		if ( $detail ) {
			return $detail;
		}
		if ( $parts ) {
			return sprintf( 'HTTP %d — %s', $code, implode( '; ', $parts ) );
		}
		return $message;
	}

	/**
	 * Checkout page for an invoice.
	 */
	public function checkout_url( $invoice_id ) {
		return $this->checkout_url . '/invoice/' . rawurlencode( $invoice_id );
	}

	private function get( $path ) {
		$response = wp_remote_get(
			$this->api_url . $path,
			array(
				'timeout' => 30,
				'headers' => array(
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $this->api_key,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log( 'GET ' . $path . ' failed: ' . $response->get_error_message() );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			$this->log( 'GET ' . $path . ' returned HTTP ' . $code . ': ' . self::error_message( $code, json_decode( wp_remote_retrieve_body( $response ), true ) ) );
			return new WP_Error( 'cryptodax_http_error', sprintf( 'HTTP %d', $code ), array( 'status' => $code ) );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'cryptodax_bad_json', __( 'Invalid JSON from CryptoDAX', 'cryptodax-payment-gateway-for-woocommerce' ) );
		}
		return $data;
	}

	private function log( $message ) {
		if ( is_callable( $this->logger ) ) {
			call_user_func( $this->logger, $message );
		}
	}
}
