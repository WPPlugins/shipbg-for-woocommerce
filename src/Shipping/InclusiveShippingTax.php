<?php
/**
 * InclusiveShippingTax file.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Services\Money;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Splits a VAT-inclusive ShipBG price into the cost and taxes of a rate.
 *
 * Every ShipBG price (carrier quote, merchant-entered BoxNow price, pricing
 * rule, fallback amount) already contains VAT. WooCommerce treats a rate's
 * cost as net and adds shipping tax on top, so each rate must be given the
 * net cost and the VAT inside the price explicitly. The VAT is taken from the
 * shop's own shipping tax rates for the current customer and rounded to the
 * cent first; the cost is the price minus that VAT, so cost + taxes is always
 * exactly the ShipBG price.
 *
 * Deliberately not `woocommerce_shipping_prices_include_tax` (WooCommerce
 * 10.6+, applies to every shipping method of the shop, rounds the cost after
 * subtracting VAT) nor `WC_Tax::calc_shipping_tax()` (reads that filter).
 */
final class InclusiveShippingTax {

	/**
	 * Cost and taxes for `WC_Shipping_Method::add_rate()` / `WC_Shipping_Rate`.
	 *
	 * @param int  $gross_minor_units ShipBG price including VAT, minor units.
	 * @param bool $taxable           Whether the rate is taxed for this customer
	 *                                (`WC_Shipping_Method::is_taxable()`): taxes
	 *                                on, method taxable, customer not exempt.
	 * @return array{cost: string, taxes: array<int, float>} `taxes` is keyed by
	 *                                tax rate id; empty when nothing is taxed.
	 */
	public static function split( int $gross_minor_units, bool $taxable ): array {
		return self::split_with_rates( $gross_minor_units, $taxable ? \WC_Tax::get_shipping_tax_rates() : array() );
	}

	/**
	 * Cost and taxes of a VAT-inclusive price for given tax rates.
	 *
	 * The split of {@see self::split()} for callers that know the rates
	 * themselves, e.g. an order, whose tax location is its own address and not
	 * the current visitor's.
	 *
	 * @param int                                     $gross_minor_units ShipBG price including VAT, minor units.
	 * @param array<int|string, array<string, mixed>> $rates            Shipping tax rates as `WC_Tax::find_shipping_rates()` returns them; empty when nothing is taxed.
	 * @return array{cost: string, taxes: array<int, float>} `taxes` is keyed by tax rate id; empty when nothing is taxed.
	 */
	public static function split_with_rates( int $gross_minor_units, array $rates ): array {
		$taxes = array();

		if ( array() !== $rates ) {
			$inclusive = \WC_Tax::calc_inclusive_tax( $gross_minor_units, $rates );
			foreach ( $inclusive as $rate_id => $tax_minor_units ) {
				$taxes[ $rate_id ] = (int) round( $tax_minor_units );
			}
		}

		return array(
			'cost'  => Money::to_decimal( $gross_minor_units - array_sum( $taxes ) ),
			'taxes' => array_map( static fn( int $tax ): float => $tax / 100, $taxes ),
		);
	}
}
