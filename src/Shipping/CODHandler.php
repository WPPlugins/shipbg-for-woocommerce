<?php
/**
 * CODHandler file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Services\Money;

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
	 * @throws \InvalidArgumentException When a manual amount is supplied for a non-COD order.
	 *
	 * @return array<string, mixed> Modified shipment data with COD order facts.
	 */
	public function add_cod_to_shipment( $shipment_data, $order ) {
		$is_cod = apply_filters(
			'shipbg_is_cod_order',
			$order->get_payment_method() === 'cod',
			$order
		);

		$manual_cod_amount = $shipment_data['options']['cod_amount'] ?? null;
		$has_manual_amount = is_numeric( $manual_cod_amount ) && (int) $manual_cod_amount > 0;

		if ( $is_cod && $has_manual_amount ) {
			unset( $shipment_data['cod'] );

			return $shipment_data;
		}

		if ( ! $is_cod && $has_manual_amount ) {
			throw new \InvalidArgumentException(
				esc_html__( 'A manual cash on delivery amount can only be used for a cash on delivery order.', 'shipbg-for-woocommerce' )
			);
		}

		if ( $is_cod ) {
			$paid_amount = $order->get_meta( '_paid_amount' );

			$shipment_data['cod'] = array(
				'order_total'    => Money::from_store_amount( $order->get_total() ),
				'shipping_total' => Money::from_store_sum( $order->get_shipping_total(), $order->get_shipping_tax() ),
				'paid_amount'    => Money::from_store_amount( is_numeric( $paid_amount ) ? $paid_amount : 0 ),
				'currency'       => (string) $order->get_currency(),
			);
		} else {
			unset( $shipment_data['cod'] );
		}

		unset( $shipment_data['options']['cod_amount'], $shipment_data['options']['cod_currency'] );

		return $shipment_data;
	}

	/**
	 * Whether the order still has an amount to collect on delivery.
	 *
	 * Mirrors the facts sent in `cod` (same `shipbg_is_cod_order` filter, same
	 * minor-unit rounding): the backend treats an order as cash on delivery
	 * exactly when order total - paid amount is positive, so shipping that is
	 * still owed counts. Only a fully paid order is prepaid.
	 *
	 * @since 1.9.0
	 *
	 * @param \WC_Order $order The WooCommerce order instance.
	 * @return bool
	 */
	public static function has_amount_to_collect( \WC_Order $order ): bool {
		$is_cod = apply_filters( 'shipbg_is_cod_order', $order->get_payment_method() === 'cod', $order );
		if ( ! $is_cod ) {
			return false;
		}

		$paid_amount = $order->get_meta( '_paid_amount' );

		return Money::from_store_amount( $order->get_total() )
			- Money::from_store_amount( is_numeric( $paid_amount ) ? $paid_amount : 0 ) > 0;
	}
}
