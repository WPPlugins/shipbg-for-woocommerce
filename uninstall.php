<?php
/**
 * Plugin Uninstall
 *
 * Handles complete plugin data cleanup on uninstall.
 *
 * @package ShipBG\WooCommerce
 * @license GPL-2.0-or-later
 */

// Exit if uninstall.php is not called by WordPress.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Fire action hook for extensions to clean up their data.
do_action( 'shipbg_before_uninstall' );

require_once __DIR__ . '/vendor/autoload.php';

try {
	\ShipBG\WooCommerce\Core\PluginDataCleaner::delete_all();
} catch ( \ShipBG\WooCommerce\Core\PluginDataCleanupException $exception ) {
	\ShipBG\WooCommerce\Core\Logger::error( 'Plugin uninstall stopped: ' . $exception->getMessage() );
	wp_die(
		esc_html__( 'ShipBG could not delete all local data. Uninstall stopped. Check WooCommerce logs and try again.', 'shipbg-for-woocommerce' )
	);
}
