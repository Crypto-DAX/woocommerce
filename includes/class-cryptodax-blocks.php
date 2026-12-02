<?php
/**
 * Block-based checkout integration.
 *
 * @package CryptoDAX_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class CryptoDAX_Blocks_Integration extends AbstractPaymentMethodType {

	protected $name = 'cryptodax';

	/** @var WC_Gateway_CryptoDAX|null */
	private $gateway;

	public function initialize() {
		$this->settings = get_option( 'woocommerce_cryptodax_settings', array() );
		$gateways       = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$this->gateway  = $gateways['cryptodax'] ?? null;
	}

	public function is_active() {
		return $this->gateway && $this->gateway->is_available();
	}

	public function get_payment_method_script_handles() {
		wp_register_script(
			'cryptodax-blocks',
			CRYPTODAX_WC_URL . 'assets/js/blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			CRYPTODAX_WC_VERSION,
			true
		);
		return array( 'cryptodax-blocks' );
	}

	public function get_payment_method_data() {
		return array(
			'title'       => $this->get_setting( 'title' ),
			'description' => $this->get_setting( 'description' ),
			'icon'        => $this->gateway ? $this->gateway->icon : '',
			'supports'    => $this->gateway ? array_filter( $this->gateway->supports, array( $this->gateway, 'supports' ) ) : array( 'products' ),
		);
	}
}
