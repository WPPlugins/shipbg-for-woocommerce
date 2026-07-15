<?php
/**
 * DefaultCustomerLocation file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Reads WooCommerce's default customer location in a ShipBG-safe shape.
 */
final class DefaultCustomerLocation {

	const OPTION_KEY = 'woocommerce_default_customer_address';
	const MODE_BASE  = 'base';

	/**
	 * Current setup status for the default customer location requirement.
	 *
	 * @return array{ok: bool, fixable: bool, code: string}
	 */
	public static function status(): array {
		if ( self::MODE_BASE !== self::mode() ) {
			return array(
				'ok'      => false,
				'fixable' => true,
				'code'    => 'not_base',
			);
		}

		$base = self::shop_base_destination();
		if ( '' === (string) ( $base['country'] ?? '' ) || '' === (string) ( $base['city'] ?? '' ) ) {
			return array(
				'ok'      => false,
				'fixable' => false,
				'code'    => 'base_incomplete',
			);
		}

		return array(
			'ok'      => true,
			'fixable' => false,
			'code'    => 'base',
		);
	}

	/**
	 * Whether ShipBG can use WooCommerce's default customer location.
	 */
	public static function is_configured(): bool {
		return self::status()['ok'];
	}

	/**
	 * Set WooCommerce's default customer location to the deterministic store base address.
	 */
	public static function use_shop_base_address(): void {
		update_option( self::OPTION_KEY, self::MODE_BASE );
	}

	/**
	 * Fill an empty checkout destination from the configured WooCommerce default location.
	 *
	 * @param  array<string, mixed> $destination WooCommerce package destination.
	 * @return array<string, mixed>
	 */
	public static function apply_to_destination( array $destination ): array {
		if ( self::MODE_BASE !== self::mode() || self::has_customer_location( $destination ) ) {
			return $destination;
		}

		$base = self::shop_base_destination();
		if ( '' === (string) ( $base['country'] ?? '' ) && '' === (string) ( $base['city'] ?? '' ) ) {
			return $destination;
		}

		$destination = array_filter(
			$destination,
			static fn( $value ): bool => null !== $value && '' !== (string) $value
		);
		$base        = array_filter(
			$base,
			static fn( $value ): bool => null !== $value && '' !== (string) $value
		);

		$destination_country = strtoupper( trim( (string) ( $destination['country'] ?? '' ) ) );
		$base_country        = strtoupper( trim( (string) ( $base['country'] ?? '' ) ) );

		// A shopper-selected foreign country is already meaningful destination
		// state. Never replace it with, or attach, the shop's domestic city and
		// postcode; doing so changes carrier eligibility and creates an invalid
		// mixed-country address. The customer's own address fields will arrive in
		// subsequent native WooCommerce checkout updates.
		if ( '' !== $destination_country && '' !== $base_country && $destination_country !== $base_country ) {
			return $destination;
		}

		return array_merge(
			$base,
			$destination
		);
	}

	/**
	 * WooCommerce default customer location mode.
	 */
	private static function mode(): string {
		return (string) get_option( self::OPTION_KEY, '' );
	}

	/**
	 * Determine whether checkout already supplied a real destination.
	 *
	 * Country alone is not enough: WooCommerce often pre-populates country
	 * from store defaults before the shopper has entered a usable location.
	 *
	 * @param  array<string, mixed> $destination WooCommerce package destination.
	 */
	private static function has_customer_location( array $destination ): bool {
		foreach ( array( 'city', 'postcode', 'address_1', 'address', 'street', 'latitude', 'longitude' ) as $key ) {
			if ( isset( $destination[ $key ] ) && '' !== trim( (string) $destination[ $key ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Store base address in WooCommerce package destination keys.
	 *
	 * @return array<string, string>
	 */
	private static function shop_base_destination(): array {
		$country = '';
		$state   = '';

		$countries = self::wc_countries();
		if ( null !== $countries && method_exists( $countries, 'get_base_country' ) ) {
			$country = (string) $countries->get_base_country();
		}
		if ( null !== $countries && method_exists( $countries, 'get_base_state' ) ) {
			$state = (string) $countries->get_base_state();
		}

		if ( '' === $country ) {
			$default_country = (string) get_option( 'woocommerce_default_country', '' );
			$parts           = explode( ':', $default_country, 2 );
			$country         = (string) ( $parts[0] ?? '' );
			$state           = '' !== $state ? $state : (string) ( $parts[1] ?? '' );
		}

		return array(
			'country'   => strtoupper( $country ),
			'state'     => $state,
			'city'      => self::base_value( 'get_base_city', 'woocommerce_store_city' ),
			'postcode'  => self::base_value( 'get_base_postcode', 'woocommerce_store_postcode' ),
			'address_1' => self::base_value( 'get_base_address', 'woocommerce_store_address' ),
			'address_2' => self::base_value( 'get_base_address_2', 'woocommerce_store_address_2' ),
		);
	}

	/**
	 * Read a base-address value from WC()->countries or its backing option.
	 *
	 * @param  string $method WC_Countries getter method.
	 * @param  string $option Backing WordPress option.
	 * @return string
	 */
	private static function base_value( string $method, string $option ): string {
		$countries = self::wc_countries();
		if ( null !== $countries && method_exists( $countries, $method ) ) {
			$value = (string) $countries->{$method}();
			if ( '' !== $value ) {
				return $value;
			}
		}

		return (string) get_option( $option, '' );
	}

	/**
	 * WooCommerce countries service, when available.
	 */
	private static function wc_countries(): ?object {
		if ( ! function_exists( 'WC' ) || ! WC() || ! isset( WC()->countries ) || ! is_object( WC()->countries ) ) {
			return null;
		}

		return WC()->countries;
	}
}
