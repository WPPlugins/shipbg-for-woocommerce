<?php
/**
 * ShipBGMethodId file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.10.2
 */

namespace ShipBG\WooCommerce\Shipping;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells ShipBG shipping lines apart from other shipping methods.
 *
 * Checkout writes the `shipbg` method id; a metabox recalculation writes
 * `shipbg_to_address` / `shipbg_pickup_point`. Every other method id (flat
 * rate, local pickup, another carrier's plugin) is not a ShipBG shipment.
 *
 * @since 1.10.2
 */
final class ShipBGMethodId {

	/**
	 * Whether a shipping method id belongs to ShipBG.
	 *
	 * @param string $method_id Shipping method id of a rate or order line.
	 * @return bool
	 */
	public static function is_shipbg( string $method_id ): bool {
		return 'shipbg' === $method_id || 0 === strpos( $method_id, 'shipbg_' );
	}

	/**
	 * Whether the order has at least one ShipBG shipping line.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function order_ships_with_shipbg( $order ): bool {
		foreach ( $order->get_shipping_methods() as $shipping_item ) {
			if ( self::is_shipbg( (string) $shipping_item->get_method_id() ) ) {
				return true;
			}
		}

		return false;
	}
}
