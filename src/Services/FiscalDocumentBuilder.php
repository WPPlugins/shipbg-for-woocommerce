<?php
/**
 * Projects a WooCommerce order onto the ShipBG receipt document.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Services;

defined( 'ABSPATH' ) || exit;

/**
 * What the customer was charged, line by line, gross after discounts, as the
 * order holds it. The backend decides which lines a receipt carries and
 * refuses a mismatch; the plugin only reads the order.
 *
 * @since 1.10.0
 */
class FiscalDocumentBuilder {

	/**
	 * The `fiscal_document` block of a shipment request.
	 *
	 * @param \WC_Order $order The order.
	 *
	 * @return array{currency: string, total: string, lines: list<array{name: string, quantity: string, line_total: string, kind: string, vat_rates: list<string>}>, tax_enabled: bool}
	 */
	public function document( \WC_Order $order ): array {
		$rates = array();
		foreach ( $order->get_items( 'tax' ) as $tax ) {
			$rates[ (int) $tax->get_rate_id() ] = $tax->get_rate_percent();
		}

		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$lines[] = $this->line( (string) $item->get_name(), (string) $item->get_quantity(), $item, 'item', $rates );
		}
		foreach ( array( 'shipping', 'fee' ) as $kind ) {
			foreach ( $order->get_items( $kind ) as $item ) {
				$line = $this->line( (string) $item->get_name(), '1', $item, $kind, $rates );
				if ( '0.00' !== $line['line_total'] ) {
					$lines[] = $line;
				}
			}
		}

		return array(
			'currency'    => (string) $order->get_currency(),
			'total'       => Money::to_decimal( Money::from_store_amount( $order->get_total() ) ),
			'lines'       => $lines,
			'tax_enabled' => wc_tax_enabled(),
		);
	}

	/**
	 * One line from an order item.
	 *
	 * @param string                 $name     Line text.
	 * @param string                 $quantity Quantity as WooCommerce holds it.
	 * @param \WC_Order_Item|object  $item     Order item with get_total(), get_total_tax() and get_taxes().
	 * @param string                 $kind     item, shipping or fee.
	 * @param array<int, float|null> $rates    The order's tax rates in percent, by rate id.
	 *
	 * @return array{name: string, quantity: string, line_total: string, kind: string, vat_rates: list<string>}
	 */
	private function line( string $name, string $quantity, $item, string $kind, array $rates ): array {
		$vat_rates = array();
		$taxes     = $item->get_taxes();
		$charged   = isset( $taxes['total'] ) && is_array( $taxes['total'] ) ? $taxes['total'] : array();
		foreach ( array_keys( $charged ) as $rate_id ) {
			// An order keeps the percent of every rate it charged (WooCommerce 3.7+);
			// a rate without one is not reported, and the backend then refuses a
			// receipt for that line rather than guess its group.
			if ( isset( $rates[ (int) $rate_id ] ) ) {
				$vat_rates[] = wc_format_decimal( $rates[ (int) $rate_id ], false, true );
			}
		}

		return array(
			'name'       => $name,
			'quantity'   => $quantity,
			'line_total' => Money::to_decimal( Money::from_store_sum( $item->get_total(), $item->get_total_tax() ) ),
			'kind'       => $kind,
			'vat_rates'  => $vat_rates,
		);
	}
}
