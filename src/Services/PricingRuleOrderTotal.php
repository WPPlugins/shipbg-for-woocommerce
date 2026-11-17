<?php
/**
 * PricingRuleOrderTotal file.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The `order_total` a pricing rule's "Order total" condition is compared with.
 *
 * It is the goods after discounts, without shipping and fees, the way the
 * customer sees them in the cart: with tax when the shop shows cart prices
 * including tax (WooCommerce > Settings > Tax > "Display prices during cart
 * and checkout"), without tax otherwise. WooCommerce's own free shipping
 * compares its minimum amount with the same displayed amount.
 *
 * Checkout, the cart REST quote and the order screen all read it here, so the
 * same goods meet the same rule in all three.
 *
 * @since 1.10.4
 */
final class PricingRuleOrderTotal {

	/**
	 * Whether the amount includes tax.
	 *
	 * @since 1.10.4
	 *
	 * @return bool
	 */
	public static function includes_tax(): bool {
		return wc_tax_enabled() && 'incl' === get_option( 'woocommerce_tax_display_cart' );
	}

	/**
	 * Amount for a WooCommerce shipping package (checkout).
	 *
	 * @since 1.10.4
	 *
	 * @param array<string, mixed> $package WooCommerce shipping package.
	 * @return int Minor units.
	 */
	public static function for_package( array $package ): int {
		$contents = isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : array();
		$lines    = array();
		foreach ( $contents as $item ) {
			if ( is_array( $item ) ) {
				$lines[] = array(
					isset( $item['line_total'] ) ? $item['line_total'] : null,
					isset( $item['line_tax'] ) ? $item['line_tax'] : null,
				);
			}
		}

		if ( self::includes_tax() ) {
			return self::sum_with_tax( $lines );
		}

		// contents_cost is WooCommerce's sum of the package's line totals, without tax.
		if ( isset( $package['contents_cost'] ) && is_numeric( $package['contents_cost'] ) ) {
			return Money::from_store_amount( $package['contents_cost'] );
		}

		return Money::from_store_sum( ...array_column( $lines, 0 ) );
	}

	/**
	 * Amount for the whole cart (cart REST quote).
	 *
	 * @since 1.10.4
	 *
	 * @param \WC_Cart $cart Cart with calculated totals.
	 * @return int Minor units.
	 */
	public static function for_cart( $cart ): int {
		if ( self::includes_tax() ) {
			return Money::from_store_sum( $cart->get_cart_contents_total(), $cart->get_cart_contents_tax() );
		}

		return Money::from_store_amount( $cart->get_cart_contents_total() );
	}

	/**
	 * Amount for an order (order screen).
	 *
	 * @since 1.10.4
	 *
	 * @param \WC_Abstract_Order $order Order.
	 * @return int Minor units.
	 */
	public static function for_order( \WC_Abstract_Order $order ): int {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			/**
			 * Product line: get_items() without a type returns only those.
			 *
			 * @var \WC_Order_Item_Product $item
			 */
			$lines[] = array( $item->get_total(), $item->get_total_tax() );
		}

		if ( self::includes_tax() ) {
			return self::sum_with_tax( $lines );
		}

		return Money::from_store_sum( ...array_column( $lines, 0 ) );
	}

	/**
	 * Sum of lines with their tax, rounded the way WooCommerce rounds the cart.
	 *
	 * WooCommerce keeps a line's total unrounded. By default it rounds each
	 * line's tax and shows the customer each line rounded, so each line is
	 * rounded to the cent first: rounding the sum instead can be a cent above
	 * what the customer sees. With "Round tax at subtotal level" it keeps the
	 * line taxes unrounded too and rounds the tax of all lines once, so the
	 * same is done here: three lines of 0.99 + 0.198 are 3.56, not 3 x 1.19.
	 *
	 * @param array<int, array{0: mixed, 1: mixed}> $lines Line total and line tax, as WooCommerce stores them.
	 * @return int Minor units.
	 */
	private static function sum_with_tax( array $lines ): int {
		if ( 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
			$tax = 0.0;
			foreach ( $lines as $line ) {
				$tax += (float) $line[1];
			}

			return Money::from_store_sum( wc_round_tax_total( $tax ), ...array_column( $lines, 0 ) );
		}

		$sum = 0;
		foreach ( $lines as $line ) {
			$sum += Money::from_store_sum( $line[0], $line[1] );
		}

		return $sum;
	}
}
