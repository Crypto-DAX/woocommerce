<?php
/**
 * Remove plugin settings on uninstall. Order meta is kept for accounting.
 *
 * @package CryptoDAX_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'woocommerce_cryptodax_settings' );
delete_option( 'cryptodax_wc_key_status' );
wp_clear_scheduled_hook( 'cryptodax_wc_check_pending_orders' );
