<?php
/**
 * Public template functions for themes and extensions.
 *
 * @package ShipBG\WooCommerce
 * @since   1.10.6
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'shipbg_get_pickup_rate_point' ) ) {
	/**
	 * The pickup point a ShipBG pickup shipping rate was quoted to.
	 *
	 * Keys: id, carrier_point_id, carrier, type, name, address, city,
	 * postal_code, coordinates ({latitude, longitude}), distance_meters,
	 * details. Anything the carrier did not provide is null.
	 *
	 * @since 1.10.6
	 *
	 * @param WC_Shipping_Rate $rate Shipping rate.
	 * @return array<string, mixed>|null Null for rates without a quoted point (address rates, merchant fallback rates, other methods).
	 */
	function shipbg_get_pickup_rate_point( $rate ): ?array {
		return \ShipBG\WooCommerce\Shipping\PickupRatePoint::for_rate( $rate );
	}
}
