<?php
/**
 * Debug logger helper.
 *
 * Routes to WooCommerce's logger when available so entries show up in
 * WooCommerce → Status → Logs. Falls back to PHP error_log only when
 * WP_DEBUG is enabled so production installs stay silent.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Logger
 */
class Logger {

	/**
	 * Log an error message.
	 *
	 * @param string $message Message to log.
	 * @return void
	 */
	public static function error( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( $message, array( 'source' => 'shipbg' ) );
			return;
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only fallback when WooCommerce logger unavailable.
			error_log( '[shipbg] ' . $message );
		}
	}
}
