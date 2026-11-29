<?php
/**
 * PickupRatePoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.10.6
 */

namespace ShipBG\WooCommerce\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * The pickup point a ShipBG pickup rate was quoted to.
 *
 * One source of truth for every checkout: the point is built from the backend
 * option the rate itself was built from, stored in a hidden rate meta key and
 * read back from the rate. When the customer picks another point the backend
 * re-quotes with that point and the rate is rebuilt from the new option, so the
 * data never outlives the point it describes. Values the backend did not send
 * stay `null`; nothing is derived or filled in here.
 *
 * @since 1.10.6
 */
final class PickupRatePoint {

	/**
	 * Hidden rate meta key holding the point as JSON (not shown as order item meta).
	 */
	public const META_KEY = '_shipbg_pickup_point_data';

	/**
	 * Build the point from a backend pickup option.
	 *
	 * @param array<string, mixed> $option Backend `/checkout/options` pickup option.
	 * @return array<string, mixed>|null Null when the option names no pickup point.
	 */
	public static function from_option( array $option ): ?array {
		$carrier_point_id = isset( $option['pickup_point_id'] ) ? trim( (string) $option['pickup_point_id'] ) : '';
		if ( '' === $carrier_point_id || true === ( $option['metadata']['fallback'] ?? false ) ) {
			return null;
		}

		$coordinates = null;
		if (
			isset( $option['coordinates']['latitude'], $option['coordinates']['longitude'] )
			&& is_numeric( $option['coordinates']['latitude'] )
			&& is_numeric( $option['coordinates']['longitude'] )
		) {
			$coordinates = array(
				'latitude'  => (float) $option['coordinates']['latitude'],
				'longitude' => (float) $option['coordinates']['longitude'],
			);
		}

		return array(
			'carrier_point_id' => $carrier_point_id,
			'carrier'          => self::text( $option['carrier'] ?? null ),
			'type'             => self::text( $option['delivery_type'] ?? null ),
			'name'             => self::text( $option['location_name'] ?? null ),
			'address'          => self::text( $option['address'] ?? null ),
			'city'             => self::text( $option['city'] ?? null ),
			'postal_code'      => self::text( $option['postal_code'] ?? null ),
			'coordinates'      => $coordinates,
			'distance_meters'  => isset( $option['distance_meters'] ) && is_numeric( $option['distance_meters'] ) ? (int) $option['distance_meters'] : null,
			'details'          => isset( $option['details'] ) && is_array( $option['details'] ) ? $option['details'] : null,
		);
	}

	/**
	 * Rate meta value for a backend option: the point as JSON, or '' when it has none.
	 *
	 * @param array<string, mixed> $option Backend pickup option.
	 * @return string
	 */
	public static function meta_value( array $option ): string {
		$point = self::from_option( $option );
		if ( null === $point ) {
			return '';
		}

		$json = wp_json_encode( $point );

		return false === $json ? '' : $json;
	}

	/**
	 * The point a rate was quoted to.
	 *
	 * @param \WC_Shipping_Rate $rate Rate.
	 * @return array<string, mixed>|null Null for rates without a quoted point (address, fallback, other methods).
	 */
	public static function for_rate( $rate ): ?array {
		if ( ! is_object( $rate ) || ! method_exists( $rate, 'get_meta_data' ) ) {
			return null;
		}

		$meta = (array) $rate->get_meta_data();
		if ( ! isset( $meta[ self::META_KEY ] ) || ! is_string( $meta[ self::META_KEY ] ) || '' === $meta[ self::META_KEY ] ) {
			return null;
		}

		$point = json_decode( $meta[ self::META_KEY ], true );

		return is_array( $point ) ? $point : null;
	}

	/**
	 * Points of every ShipBG pickup rate of the calculated packages.
	 *
	 * Keyed `<package id>:<full WC rate id>`, the way the Store API names a rate.
	 *
	 * @param array<int|string, array<string, mixed>> $packages Calculated shipping packages.
	 * @return array<string, array<string, mixed>>
	 */
	public static function for_packages( array $packages ): array {
		$points = array();
		foreach ( $packages as $index => $package ) {
			if ( ! is_array( $package ) || empty( $package['rates'] ) || ! is_array( $package['rates'] ) ) {
				continue;
			}
			$package_id = (string) ( $package['package_id'] ?? $index );
			foreach ( $package['rates'] as $rate_id => $rate ) {
				$point = self::for_rate( $rate );
				if ( null !== $point ) {
					$points[ $package_id . ':' . $rate_id ] = $point;
				}
			}
		}

		return $points;
	}

	/**
	 * Trimmed text, or null when empty or not a scalar.
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	private static function text( $value ): ?string {
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$text = trim( (string) $value );

		return '' === $text ? null : $text;
	}
}
