<?php
/**
 * Activator file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Activator class
 */
class Activator {

	/**
	 * Activate plugin
	 *
	 * @return void
	 */
	public static function activate() {
		// Check PHP version.
		if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
			wp_die(
				esc_html__( 'ShipBG for WooCommerce requires PHP 7.4 or higher.', 'shipbg-for-woocommerce' ),
				esc_html__( 'Plugin Activation Error', 'shipbg-for-woocommerce' ),
				array( 'back_link' => true )
			);
		}

		// Check WordPress version.
		if ( version_compare( get_bloginfo( 'version' ), '6.0', '<' ) ) {
			wp_die(
				esc_html__( 'ShipBG for WooCommerce requires WordPress 6.0 or higher.', 'shipbg-for-woocommerce' ),
				esc_html__( 'Plugin Activation Error', 'shipbg-for-woocommerce' ),
				array( 'back_link' => true )
			);
		}

		// Check WooCommerce version.
		if ( ! class_exists( 'WooCommerce' ) ) {
			wp_die(
				esc_html__( 'ShipBG for WooCommerce requires WooCommerce 8.0 or higher to be installed and activated.', 'shipbg-for-woocommerce' ),
				esc_html__( 'Plugin Activation Error', 'shipbg-for-woocommerce' ),
				array( 'back_link' => true )
			);
		}

		if ( version_compare( WC()->version, '8.0', '<' ) ) {
			wp_die(
				esc_html__( 'ShipBG for WooCommerce requires WooCommerce 8.0 or higher.', 'shipbg-for-woocommerce' ),
				esc_html__( 'Plugin Activation Error', 'shipbg-for-woocommerce' ),
				array( 'back_link' => true )
			);
		}

		// Set plugin version.
		if ( ! get_option( 'shipbg_plugin_version' ) ) {
			update_option( 'shipbg_plugin_version', '1.0.0' );
		}

		// Create default options if they don't exist.
		if ( ! get_option( 'shipbg_api_token' ) ) {
			update_option( 'shipbg_api_token', '' );
		}

		if ( ! get_option( 'shipbg_sender_address' ) ) {
			update_option( 'shipbg_sender_address', '' );
		}

		if ( ! get_option( 'shipbg_carrier_list' ) ) {
			update_option( 'shipbg_carrier_list', array() );
		}

		// Schedule cron event for health checks (hourly).
		if ( ! wp_next_scheduled( 'shipbg_hourly_health_check' ) ) {
			wp_schedule_event( time(), 'hourly', 'shipbg_hourly_health_check' );
		}

		// Flush rewrite rules for REST endpoints.
		flush_rewrite_rules();

		// Trigger one-time redirect to setup wizard on next admin load.
		set_transient( 'shipbg_activation_redirect', true, 30 );
	}
}
