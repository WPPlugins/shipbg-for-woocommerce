<?php
/**
 * Tracking date formatter.
 *
 * @package ShipBG\WooCommerce\Internal
 */

namespace ShipBG\WooCommerce\Internal;

defined( 'ABSPATH' ) || exit;

/**
 * Formats carrier UTC instants once in the WordPress site timezone.
 */
final class TrackingDateFormatter {

	/**
	 * Format a carrier timestamp using the site's date, time, and locale settings.
	 *
	 * @param string $raw_time ISO-8601 carrier timestamp.
	 * @return string Formatted local time, or an empty string for invalid input.
	 *
	 * @since 1.8.5
	 */
	public static function format( string $raw_time ): string {
		$timestamp = strtotime( $raw_time );
		if ( false === $timestamp ) {
			return '';
		}

		$utc_time        = gmdate( 'Y-m-d H:i:s', $timestamp );
		$local_time      = get_date_from_gmt( $utc_time, 'Y-m-d H:i:s' );
		$local_timestamp = strtotime( $local_time . ' UTC' );
		if ( false === $local_timestamp ) {
			return '';
		}

		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		return date_i18n( $format, $local_timestamp, true );
	}

	/**
	 * Return the site's IANA timezone or fixed UTC offset.
	 *
	 * Mirrors WordPress 5.3's wp_timezone_string() for WordPress 5.0–5.2.
	 *
	 * @return string IANA timezone or `+HH:MM` / `-HH:MM` offset.
	 *
	 * @since 1.8.5
	 */
	public static function site_timezone_string(): string {
		$timezone_string = get_option( 'timezone_string' );
		if ( is_string( $timezone_string ) && '' !== $timezone_string ) {
			return $timezone_string;
		}

		$offset  = (float) get_option( 'gmt_offset' );
		$hours   = (int) $offset;
		$minutes = (int) round( abs( $offset - $hours ) * 60 );
		$sign    = $offset < 0 ? '-' : '+';

		return sprintf( '%s%02d:%02d', $sign, abs( $hours ), $minutes );
	}
}
