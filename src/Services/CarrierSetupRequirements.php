<?php
/**
 * Carrier setup requirement helpers.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared setup requirements for carrier settings and the setup wizard.
 */
final class CarrierSetupRequirements {

	/**
	 * Return sender address/contact fields required for this carrier setup.
	 *
	 * @param string               $carrier       Carrier slug.
	 * @param array<string, mixed> $sender_config Public sender/account config.
	 * @param array<string, mixed> $credentials   Credential payload.
	 * @return list<string>
	 */
	public static function required_sender_fields( string $carrier, array $sender_config = array(), array $credentials = array() ): array {
		switch ( $carrier ) {
			case 'econt':
				return array( 'name', 'phone', 'country_code', 'city', 'postal_code', 'street', 'street_number' );
			case 'speedy':
				if ( 'company' === ( $sender_config['sender_type'] ?? '' ) && ! empty( $sender_config['client_id'] ) ) {
					return array( 'name', 'phone' );
				}

				return array( 'name', 'phone', 'country_code', 'city', 'postal_code', 'street', 'street_number' );
			case 'boxnow':
				return array( 'name', 'phone', 'email' );
			case 'pigeon':
				if ( 'address' === (string) ( $credentials['pickup_type'] ?? $sender_config['pickup_type'] ?? '' ) ) {
					return array( 'name', 'phone', 'country_code', 'city', 'postal_code', 'street', 'street_number' );
				}

				return array();
			case 'postone':
				return array();
			case 'direx':
				return array();
			case 'sameday':
				return array();
			default:
				return array( 'name', 'phone', 'country_code' );
		}
	}

	/**
	 * Return carrier-specific sender identity fields required before checkout can work.
	 *
	 * @param string               $carrier       Carrier slug.
	 * @param array<string, mixed> $sender_config Public sender/account config.
	 * @param array<string, mixed> $credentials   Credential payload.
	 * @return list<string>
	 */
	public static function required_identity_fields( string $carrier, array $sender_config = array(), array $credentials = array() ): array {
		switch ( $carrier ) {
			case 'speedy':
				return array( 'sender_account' );
			case 'sameday':
				return array( 'pickup_point_id' );
			case 'postone':
				return array( 'sender_id' );
			case 'direx':
				return array( 'sender_id' );
			case 'pigeon':
				return 'office' === (string) ( $credentials['pickup_type'] ?? $sender_config['pickup_type'] ?? 'office' ) ? array( 'pickup_office_id' ) : array();
			default:
				return array();
		}
	}
}
