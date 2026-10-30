<?php
/**
 * Carriers and delivery types that can carry a checkout-resilience fallback rate.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Services\CarrierService;

defined( 'ABSPATH' ) || exit;

/**
 * Single source for which fallback rate rows exist.
 *
 * Fallback rates are shown exactly when the ShipBG backend is unreachable, so
 * the delivery types come from the plugin's static carrier map, never from the
 * backend manifest.
 * A carrier gets a row only for a delivery type it really offers: BoxNow has
 * lockers only, PostOne and Direx deliver to an address only. BgPost and
 * A1Post are coming soon and have no fallback rates.
 */
final class FallbackRateCarriers {

	/**
	 * Door-to-door delivery type.
	 */
	public const HOME = 'home';

	/**
	 * Office or locker delivery type.
	 */
	public const PICKUP = 'pickup';

	/**
	 * Option set once the saved rates for unsupported delivery types were deleted.
	 */
	public const CLEANUP_DONE_OPTION = 'shipbg_fallback_unsupported_rates_deleted';

	/**
	 * Saved options that earlier versions allowed for a delivery type the carrier
	 * does not offer. Deleting them was approved on #435 for exactly these six.
	 *
	 * @var array<int, string>
	 */
	private const UNSUPPORTED_SAVED_OPTIONS = array(
		'shipbg_fallback_boxnow_enabled',
		'shipbg_fallback_boxnow_amount',
		'shipbg_fallback_postone_pickup_enabled',
		'shipbg_fallback_postone_pickup_amount',
		'shipbg_fallback_direx_pickup_enabled',
		'shipbg_fallback_direx_pickup_amount',
	);

	/**
	 * Display names of the carriers that can have a fallback rate, in settings
	 * and checkout order.
	 *
	 * @return array<string, string>
	 */
	private static function names(): array {
		$names = array();
		foreach ( array( 'speedy', 'econt', 'pigeon', 'sameday', 'boxnow', 'postone', 'direx' ) as $slug ) {
			$names[ $slug ] = CarrierService::display_name( $slug );
		}

		return $names;
	}

	/**
	 * Available carriers with their fallback delivery types.
	 *
	 * The delivery types come from CarrierService::get_carrier_delivery_methods(),
	 * the plugin's static map that carrier routing also reads: address gives a
	 * home rate, office or locker gives a pickup rate. A carrier with neither
	 * has no fallback rate.
	 *
	 * @return array<string, array<int, string>>
	 */
	public static function carriers(): array {
		$carriers = array();
		foreach ( CarrierService::filter_available_carriers( array_keys( self::names() ) ) as $slug ) {
			$methods = CarrierService::get_carrier_delivery_methods( $slug );
			$types   = array();
			if ( isset( $methods['address'] ) ) {
				$types[] = self::HOME;
			}
			if ( isset( $methods['office'] ) || isset( $methods['locker'] ) ) {
				$types[] = self::PICKUP;
			}
			if ( array() !== $types ) {
				$carriers[ $slug ] = $types;
			}
		}

		return $carriers;
	}

	/**
	 * Display name of a carrier returned by carriers().
	 *
	 * @param string $slug Carrier slug.
	 */
	public static function name( string $slug ): string {
		return self::names()[ $slug ];
	}

	/**
	 * Available carrier slugs that have a fallback rate for the delivery type.
	 *
	 * @param string $delivery_type self::HOME or self::PICKUP.
	 * @return array<int, string>
	 */
	public static function carriers_for( string $delivery_type ): array {
		$slugs = array();
		foreach ( self::carriers() as $slug => $types ) {
			if ( in_array( $delivery_type, $types, true ) ) {
				$slugs[] = $slug;
			}
		}

		return $slugs;
	}

	/**
	 * Option id of the enable toggle for a carrier's delivery type.
	 *
	 * @param string $slug          Carrier slug.
	 * @param string $delivery_type self::HOME or self::PICKUP.
	 */
	public static function enabled_option( string $slug, string $delivery_type ): string {
		return self::PICKUP === $delivery_type ? 'shipbg_fallback_' . $slug . '_pickup_enabled' : 'shipbg_fallback_' . $slug . '_enabled';
	}

	/**
	 * Option id of the price for a carrier's delivery type.
	 *
	 * @param string $slug          Carrier slug.
	 * @param string $delivery_type self::HOME or self::PICKUP.
	 */
	public static function amount_option( string $slug, string $delivery_type ): string {
		return self::PICKUP === $delivery_type ? 'shipbg_fallback_' . $slug . '_pickup_amount' : 'shipbg_fallback_' . $slug . '_amount';
	}

	/**
	 * Delete fallback rates saved for a delivery type the carrier does not offer.
	 *
	 * Earlier versions offered both delivery types for every carrier, so stores
	 * may hold a BoxNow address rate or a PostOne/Direx pickup rate. Only the
	 * approved UNSUPPORTED_SAVED_OPTIONS are deleted, once; a later change to the
	 * carrier map never widens this deletion.
	 */
	public static function delete_unsupported_saved_rates(): void {
		if ( 'yes' === get_option( self::CLEANUP_DONE_OPTION ) ) {
			return;
		}

		foreach ( self::UNSUPPORTED_SAVED_OPTIONS as $option ) {
			delete_option( $option );
		}

		update_option( self::CLEANUP_DONE_OPTION, 'yes' );
	}
}
