<?php
/**
 * CODHandler file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * COD Handler class.
 *
 * Automatically detects Cash on Delivery (COD) orders and sends the source
 * WooCommerce totals required by the ShipBG API to calculate the final COD.
 *
 * Hooks:
 * - Filter `shipbg_is_cod_order`: Override COD detection logic.
 *
 * @since 1.0.0
 */
class CODHandler {

	/**
	 * Constructor.
	 *
	 * Registers the shipbg_shipment_from_order filter hook.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		add_filter( 'shipbg_shipment_from_order', array( $this, 'add_cod_to_shipment' ), 10, 2 );
	}

	/**
	 * Add COD order facts to shipment data if the order is COD.
	 *
	 * The plugin maps WooCommerce values to the API contract. The backend owns
	 * the final amount calculation.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $shipment_data The shipment data array.
	 * @param \WC_Order            $order         The WooCommerce order instance.
	 *
	 * @return array<string, mixed> Modified shipment data with COD order facts.
	 */
	public function add_cod_to_shipment( $shipment_data, $order ) {
		$is_cod = apply_filters(
			'shipbg_is_cod_order',
			$order->get_payment_method() === 'cod',
			$order
		);

		if ( $is_cod ) {
			$paid_amount = $order->get_meta( '_paid_amount' );

			$shipment_data['cod'] = array(
				'order_total'    => $this->to_minor_units( $order->get_total() ),
				'shipping_total' => $this->to_minor_units(
					(float) $order->get_shipping_total() + (float) $order->get_shipping_tax()
				),
				'paid_amount'    => $this->to_minor_units( is_numeric( $paid_amount ) ? $paid_amount : 0 ),
				'currency'       => (string) $order->get_currency(),
			);
		} else {
			unset( $shipment_data['cod'] );
		}

		unset( $shipment_data['options']['cod_amount'], $shipment_data['options']['cod_currency'] );

		return $shipment_data;
	}

	/**
	 * Convert a WooCommerce major-unit monetary value to API minor units.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $amount Monetary value from WooCommerce.
	 * @return int
	 */
	private function to_minor_units( $amount ) {
		return (int) round( (float) $amount * 100 );
	}
}
