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

// Delete all plugin options.
$options_to_delete = array(
	'shipbg_plugin_version',
	'shipbg_api_token',
	'shipbg_sender_address',
	'shipbg_carrier_list',
);

foreach ( $options_to_delete as $option ) {
	delete_option( $option );
}

// Prefix-based cleanup on uninstall.
//
// These are the canonical direct-query pattern for uninstall scripts — the
// Options / Meta APIs don't expose a "delete by LIKE pattern" call, and we
// want all shipbg_* leftovers (options, postmeta, HPOS meta, transients) gone
// in one pass so the user isn't left with dangling rows after deactivation.
// Every query is prepared with a placeholder; no caching concerns apply to
// uninstall.
global $wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		'shipbg_%'
	)
);

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
		'_shipbg_%'
	)
);
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key LIKE %s",
		'_shipbg_%'
	)
);

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		'_transient_shipbg_%'
	)
);

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		'_transient_timeout_shipbg_%'
	)
);
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching


// Fire action hook for extensions to clean up their data.
do_action( 'shipbg_before_uninstall' );
