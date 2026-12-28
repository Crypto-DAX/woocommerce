<?php
/**
 * Plugin Name:       CryptoDAX Payment Gateway for WooCommerce
 * Plugin URI:        https://github.com/Crypto-DAX/woocommerce
 * Description:       Accept crypto payments (BTC, ETH, USDT, TRX, BNB, LTC and more) in WooCommerce through the CryptoDAX payment gateway.
 * Version:           1.3.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            CryptoDAX
 * Author URI:        https://cryptodax.io
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cryptodax-payment-gateway-for-woocommerce
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * WC tested up to:   11.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CRYPTODAX_WC_VERSION', '1.3.2' );
define( 'CRYPTODAX_WC_FILE', __FILE__ );
define( 'CRYPTODAX_WC_PATH', plugin_dir_path( __FILE__ ) );
define( 'CRYPTODAX_WC_URL', plugin_dir_url( __FILE__ ) );
define( 'CRYPTODAX_WC_CRON_HOOK', 'cryptodax_wc_check_pending_orders' );
// Merchant sign-up / dashboard page where the API key is created.
define( 'CRYPTODAX_WC_DASHBOARD_URL', 'https://pay.cryptodax.io/register' );

/**
 * Declare compatibility with HPOS (custom order tables) and the block checkout.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Boot the gateway once WooCommerce is loaded.
 */
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			add_action(
				'admin_notices',
				function () {
					$screen = get_current_screen();
					if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					echo '<div class="notice notice-error is-dismissible"><p>' .
						esc_html__( 'CryptoDAX Payment Gateway requires WooCommerce to be installed and active.', 'cryptodax-payment-gateway-for-woocommerce' ) .
						'</p></div>';
				}
			);
			return;
		}

		require_once CRYPTODAX_WC_PATH . 'includes/class-cryptodax-api.php';
		require_once CRYPTODAX_WC_PATH . 'includes/class-wc-gateway-cryptodax.php';
		require_once CRYPTODAX_WC_PATH . 'includes/class-cryptodax-admin-check.php';
		CryptoDAX_Admin_Check::init();

		add_filter(
			'woocommerce_payment_gateways',
			function ( $gateways ) {
				$gateways[] = 'WC_Gateway_CryptoDAX';
				return $gateways;
			}
		);

		// Tell the admin, on WooCommerce → Settings → Payments only, when the gateway is enabled without a working key.
		add_action(
			'admin_notices',
			function () {
				// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only check of the current settings screen.
				$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
				$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
				// phpcs:enable
				if ( 'wc-settings' !== $page || 'checkout' !== $tab || ! current_user_can( 'manage_woocommerce' ) ) {
					return;
				}
				$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
				$gateway  = $gateways['cryptodax'] ?? null;
				if ( ! $gateway || 'yes' !== $gateway->enabled ) {
					return;
				}
				$state = $gateway->key_state();
				if ( ! in_array( $state, array( 'empty', 'invalid' ), true ) ) {
					return;
				}
				$settings = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=cryptodax' );
				$message  = 'empty' === $state
					? __( 'CryptoDAX is enabled but has no API key, so it is hidden at checkout.', 'cryptodax-payment-gateway-for-woocommerce' )
					: __( 'CryptoDAX rejected your API key, so the gateway is hidden at checkout.', 'cryptodax-payment-gateway-for-woocommerce' );
				$saved = get_option( 'cryptodax_wc_key_status', array() );
				if ( 'invalid' === $state && ! empty( $saved['message'] ) ) {
					$message .= ' (' . $saved['message'] . ')';
				}
				$settings .= '#cryptodax-api-check';
				printf(
					'<div class="notice notice-warning is-dismissible"><p>%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a> · <a href="%4$s">%5$s</a></p></div>',
					esc_html( $message ),
					esc_url( WC_Gateway_CryptoDAX::dashboard_url() ),
					esc_html__( 'Get an API key', 'cryptodax-payment-gateway-for-woocommerce' ),
					esc_url( $settings ),
					esc_html__( 'Open settings', 'cryptodax-payment-gateway-for-woocommerce' )
				);
			}
		);

		add_filter(
			'plugin_action_links_' . plugin_basename( __FILE__ ),
			function ( $links ) {
				$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=cryptodax' );
				array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'cryptodax-payment-gateway-for-woocommerce' ) . '</a>' );
				return $links;
			}
		);
	}
);

/**
 * Block checkout support.
 */
add_action(
	'woocommerce_blocks_loaded',
	function () {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
		require_once CRYPTODAX_WC_PATH . 'includes/class-cryptodax-blocks.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( $registry ) {
				$registry->register( new CryptoDAX_Blocks_Integration() );
			}
		);
	}
);

/**
 * Background check of unpaid orders, in case the payer closes the tab
 * before returning to the shop.
 */
add_filter(
	'cron_schedules',
	function ( $schedules ) {
		$schedules['cryptodax_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			// Schedules can be read before init, when translations must not be loaded yet.
			'display'  => did_action( 'init' ) ? __( 'Every 5 minutes (CryptoDAX)', 'cryptodax-payment-gateway-for-woocommerce' ) : 'Every 5 minutes (CryptoDAX)',
		);
		return $schedules;
	}
);

add_action(
	CRYPTODAX_WC_CRON_HOOK,
	function () {
		if ( class_exists( 'WC_Gateway_CryptoDAX' ) ) {
			WC_Gateway_CryptoDAX::check_pending_orders();
		}
	}
);

register_activation_hook(
	__FILE__,
	function () {
		if ( ! wp_next_scheduled( CRYPTODAX_WC_CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'cryptodax_five_minutes', CRYPTODAX_WC_CRON_HOOK );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( CRYPTODAX_WC_CRON_HOOK );
	}
);
