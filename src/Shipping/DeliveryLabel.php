<?php
/**
 * DeliveryLabel file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.9.1
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Services\CarrierService;

defined( 'ABSPATH' ) || exit;

/**
 * Name of a ShipBG delivery in the site language: "Speedy — Home delivery",
 * "Speedy — Office", "Speedy — Locker".
 *
 * Enhanced and Block checkout name their rates with it from the delivery type
 * the rate carries; the order's shipping line keeps that name.
 *
 * @since 1.9.1
 */
final class DeliveryLabel {

	/**
	 * Label for a backend delivery type.
	 *
	 * @param  string $carrier       Carrier slug, e.g. `speedy`.
	 * @param  string $delivery_type Backend delivery type, e.g. `office`.
	 * @return string
	 */
	public static function for_delivery_type( string $carrier, string $delivery_type ): string {
		$carrier_name = CarrierService::display_name( $carrier );

		switch ( $delivery_type ) {
			case 'home_delivery':
				/* translators: %s: carrier name, e.g. Speedy. */
				return sprintf( __( '%s — Home delivery', 'shipbg-for-woocommerce' ), $carrier_name );
			case 'office':
				/* translators: %s: carrier name, e.g. Speedy. */
				return sprintf( __( '%s — Office', 'shipbg-for-woocommerce' ), $carrier_name );
			case 'locker':
				/* translators: %s: carrier name, e.g. Speedy. */
				return sprintf( __( '%s — Locker', 'shipbg-for-woocommerce' ), $carrier_name );
		}

		return sprintf( '%s — %s', $carrier_name, ucfirst( str_replace( '_', ' ', $delivery_type ) ) );
	}
}
