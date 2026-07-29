<?php
/**
 * WooCommerce country option helpers.
 *
 * @package ShipBG\WooCommerce
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies ISO 3166-1 alpha-2 country values from WooCommerce.
 */
final class CountryOptions {

	/**
	 * Get WooCommerce countries keyed by uppercase ISO alpha-2 code.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		if ( ! function_exists( 'WC' ) || ! WC() || ! isset( WC()->countries ) ) {
			return array();
		}

		$countries = WC()->countries->get_countries();
		if ( ! is_array( $countries ) ) {
			return array();
		}

		$options = array();
		foreach ( $countries as $country_code => $country_name ) {
			$country_code = strtoupper( (string) $country_code );
			if ( 1 !== preg_match( '/^[A-Z]{2}$/', $country_code ) || ! is_scalar( $country_name ) ) {
				continue;
			}

			$options[ $country_code ] = (string) $country_name;
		}

		return $options;
	}

	/**
	 * Normalize a country value to the ISO alpha-2 shape used by carrier APIs.
	 *
	 * @param string $country_code Raw country code.
	 */
	public static function normalize( string $country_code ): string {
		$country_code = strtoupper( trim( sanitize_text_field( $country_code ) ) );
		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $country_code ) ) {
			return '';
		}

		return array_key_exists( $country_code, self::all() ) ? $country_code : '';
	}
}
