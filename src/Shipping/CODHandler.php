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
 * Automatically detects Cash on Delivery (COD) orders and populates the
 * cod_amount and cod_currency fields in shipment options. Provides extensible
 * filters for custom COD gateway detection and amount override.
 *
 * Hooks:
 * - Filter `shipbg_is_cod_order`: Override COD detection logic.
 * - Filter `shipbg_cod_amount`: Override calculated COD amount.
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
	 * Add COD amount to shipment data if order is COD.
	 *
	 * Hooks into shipbg_shipment_from_order to detect COD orders and populate
	 * cod_amount and cod_currency in the shipment options. Non-COD orders have
	 * cod_amount set to null.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $shipment_data The shipment data array.
	 * @param \WC_Order            $order         The WooCommerce order instance.
	 *
	 * @return array<string, mixed> Modified shipment data with COD fields populated.
	 */
	public function add_cod_to_shipment( $shipment_data, $order ) {
		// Detect if this is a COD order.
		// Default: check if payment method is 'cod'.
		// Extensible via shipbg_is_cod_order filter for custom COD gateways.
		$is_cod = apply_filters(
			'shipbg_is_cod_order',
			$order->get_payment_method() === 'cod',
			$order
		);

		if ( $is_cod ) {
			// Calculate COD amount (handles partial payments).
			$cod_amount = $this->calculate_cod_amount( $order );

			// Allow override via filter.
			$cod_amount = apply_filters( 'shipbg_cod_amount', $cod_amount, $order );

			// Populate COD fields in shipment options (amount in cents for ShipBG API).
			$shipment_data['options']['cod_amount']   = (int) round( (float) $cod_amount * 100 );
			$shipment_data['options']['cod_currency'] = $order->get_currency();
		} else {
			// Non-COD orders: ensure cod_amount is null.
			$shipment_data['options']['cod_amount'] = null;
		}

		return $shipment_data;
	}

	/**
	 * Calculate the COD amount for an order.
	 *
	 * Returns the order total in the store currency (as a float in dollars/leva).
	 * If the order has a partial payment meta, calculates the remaining balance.
	 * For Econt orders, respects the include_shipping_in_cod setting.
	 * The caller is responsible for converting to cents before sending to the API.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order The WooCommerce order instance.
	 *
	 * @return float The COD amount in the order's currency (e.g. 15.50 BGN).
	 */
	private function calculate_cod_amount( $order ) {
		// Check for partial payment meta (WooCommerce standard).
		// If present, calculate remaining balance.
		$paid_amount = $order->get_meta( '_paid_amount' );

		if ( ! empty( $paid_amount ) ) {
			$total      = (float) $order->get_total();
			$paid       = (float) $paid_amount;
			$cod_amount = max( 0.0, $total - $paid );
		} else {
			// Default: use full order total.
			$cod_amount = (float) $order->get_total();
		}

		// For Econt orders, check if shipping should be excluded from COD amount.
		$carrier = $order->get_meta( '_shipbg_carrier' );

		if ( 'econt' === $carrier ) {
			$econt_settings   = get_option( 'shipbg_econt_settings', array() );
			$include_shipping = $econt_settings['include_shipping_in_cod'] ?? true;

			if ( ! $include_shipping ) {
				$cod_amount = $cod_amount - (float) $order->get_shipping_total();
				$cod_amount = max( 0.0, $cod_amount );
			}
		}

		return $cod_amount;
	}
}
