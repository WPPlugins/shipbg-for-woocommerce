<?php
/**
 * RecipientAddressMapper file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Maps WooCommerce checkout address fields to the ShipBG recipient payload.
 */
final class RecipientAddressMapper {

	/**
	 * Convert a WooCommerce checkout destination into ShipBG recipient fields.
	 *
	 * Accepts both WooCommerce keys (`country`, `postcode`, `address_1`,
	 * `address_2`, `state`) and already-normalized ShipBG keys
	 * (`country_code`, `postal_code`, `street`, `address_line`, `region`).
	 *
	 * @param  array<string, mixed> $address          Address fields.
	 * @param  bool                 $default_country  Whether missing/empty country defaults to BG.
	 * @return array<string, mixed>
	 */
	public static function to_shipbg_recipient( array $address, bool $default_country = true ): array {
		$recipient = array();

		self::copy_first_existing( $address, $recipient, 'city', array( 'city' ) );
		self::copy_first_existing( $address, $recipient, 'postal_code', array( 'postal_code', 'postcode' ) );
		if ( $default_country ) {
			if ( ! array_key_exists( 'city', $recipient ) ) {
				$recipient['city'] = '';
			}
			if ( ! array_key_exists( 'postal_code', $recipient ) ) {
				$recipient['postal_code'] = '';
			}
		}

		$country = self::first_existing( $address, array( 'country_code', 'country' ) );
		if ( $country['exists'] ) {
			$value = strtoupper( substr( $country['value'], 0, 2 ) );
			if ( '' !== $value || ! $default_country ) {
				$recipient['country_code'] = $value;
			} else {
				$recipient['country_code'] = 'BG';
			}
		} elseif ( $default_country ) {
			$recipient['country_code'] = 'BG';
		}

		self::copy_first_existing( $address, $recipient, 'street', array( 'street', 'address_1', 'address' ) );
		self::copy_first_existing( $address, $recipient, 'street_number', array( 'street_number' ) );
		self::copy_first_existing( $address, $recipient, 'address_line', array( 'address_line', 'address_2' ) );
		self::copy_first_existing( $address, $recipient, 'region', array( 'region', 'state' ) );

		foreach ( array( 'name', 'phone', 'email', 'company', 'office_id', 'locker_id' ) as $key ) {
			self::copy_first_existing( $address, $recipient, $key, array( $key ) );
		}

		foreach ( array( 'latitude', 'longitude' ) as $key ) {
			if ( array_key_exists( $key, $address ) && is_numeric( $address[ $key ] ) ) {
				$recipient[ $key ] = (float) $address[ $key ];
			}
		}

		return $recipient;
	}

	/**
	 * Copy the first present source key to a target key.
	 *
	 * @param array<string, mixed> $source      Source address.
	 * @param array<string, mixed> $target      Target recipient.
	 * @param string               $target_key  Target key.
	 * @param array<int, string>   $source_keys Source keys in priority order.
	 * @return void
	 */
	private static function copy_first_existing( array $source, array &$target, string $target_key, array $source_keys ): void {
		$value = self::first_existing( $source, $source_keys );
		if ( $value['exists'] ) {
			$target[ $target_key ] = $value['value'];
		}
	}

	/**
	 * Read the first present source key, preserving explicit empty strings.
	 *
	 * @param  array<string, mixed> $source Source address.
	 * @param  array<int, string>   $keys   Source keys in priority order.
	 * @return array{exists: bool, value: string}
	 */
	private static function first_existing( array $source, array $keys ): array {
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $source ) ) {
				return array(
					'exists' => true,
					'value'  => is_scalar( $source[ $key ] ) ? trim( (string) $source[ $key ] ) : '',
				);
			}
		}

		return array(
			'exists' => false,
			'value'  => '',
		);
	}
}
