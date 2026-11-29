<?php
/**
 * PickupRateRows file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.10.6
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Blocks\BlockCheckoutContext;
use ShipBG\WooCommerce\Settings\CheckoutModeSetting;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a theme add text to each pickup rate of the checkout.
 *
 * Adds nothing unless a theme hooks `shipbg_pickup_rate_detail`,
 * `shipbg_pickup_rate_rows` or `shipbg_after_pickup_rate`. The detail line goes
 * into the rate's own option: the `delivery_time` of the Blocks rate, and a
 * `<span class="shipbg-rate__detail">` inside the classic rate label.
 *
 * @since 1.10.6
 */
class PickupRateRows {

	/**
	 * Register WC hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		\add_action( 'woocommerce_after_shipping_rate', array( $this, 'render' ), 20, 2 );
		\add_filter( 'woocommerce_cart_shipping_method_full_label', array( $this, 'append_detail' ), 30, 2 );
		\add_filter( 'woocommerce_package_rates', array( $this, 'set_block_detail' ), 30 );
	}

	/**
	 * Add the detail line to the label of a classic pickup rate.
	 *
	 * @param string            $label Rate label markup.
	 * @param \WC_Shipping_Rate $rate  Rate.
	 * @return string
	 */
	public function append_detail( $label, $rate ): string {
		$label = (string) $label;
		if ( BlockCheckoutContext::is_block_request() ) {
			return $label;
		}

		$point = PickupRatePoint::for_rate( $rate );
		$text  = null === $point ? '' : self::detail( $point, $rate, CheckoutModeSetting::is_optimized() ? 'optimized' : 'classic' );

		return '' === $text ? $label : $label . ' <span class="shipbg-rate__detail">' . \esc_html( $text ) . '</span>';
	}

	/**
	 * Put the detail line into the `delivery_time` of the Blocks pickup rates.
	 *
	 * WooCommerce 9.2+ shows `delivery_time` inside the rate option, under the
	 * name; older versions have no such field and show nothing.
	 *
	 * @param array<string, \WC_Shipping_Rate> $rates Package rates.
	 * @return array<string, \WC_Shipping_Rate>
	 */
	public function set_block_detail( $rates ) {
		if ( ! is_array( $rates ) || ! BlockCheckoutContext::is_block_request() ) {
			return $rates;
		}

		foreach ( $rates as $rate ) {
			$point = PickupRatePoint::for_rate( $rate );
			if ( null === $point || ! method_exists( $rate, 'set_delivery_time' ) ) {
				continue;
			}
			$text = self::detail( $point, $rate, 'blocks' );
			if ( '' !== $text ) {
				$rate->set_delivery_time( $text );
			}
		}

		return $rates;
	}

	/**
	 * The theme's detail text for a pickup rate, empty by default.
	 *
	 * @param array<string, mixed> $point   Quoted pickup point.
	 * @param \WC_Shipping_Rate    $rate    Rate.
	 * @param string               $context `blocks`, `classic` or `optimized`.
	 * @return string
	 */
	private static function detail( array $point, $rate, string $context ): string {
		/**
		 * Filters the detail line shown inside a pickup rate's option.
		 *
		 * Blocks: shown under the rate name (WooCommerce 9.2+, as the rate's
		 * `delivery_time`). Classic: appended to the rate label as
		 * `<span class="shipbg-rate__detail">`. Plain text, escaped on output.
		 * Empty by default, so ShipBG adds no text of its own.
		 *
		 * @since 1.10.6
		 *
		 * @param string               $text    Detail text, empty by default.
		 * @param array<string, mixed> $point   Quoted pickup point, see shipbg_get_pickup_rate_point().
		 * @param \WC_Shipping_Rate    $rate    The pickup rate.
		 * @param string               $context `blocks`, `classic` (standard checkout) or `optimized`.
		 */
		$text = \apply_filters( 'shipbg_pickup_rate_detail', '', $point, $rate, $context );

		return is_string( $text ) ? trim( $text ) : '';
	}

	/**
	 * Print the rows and fire the action for a pickup rate that has a quoted point.
	 *
	 * @param \WC_Shipping_Rate $rate  Rate.
	 * @param int               $index Package index (unused).
	 * @return void
	 */
	public function render( $rate, $index ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( BlockCheckoutContext::is_block_request() ) {
			return;
		}

		$point = PickupRatePoint::for_rate( $rate );
		if ( null === $point ) {
			return;
		}

		$context = CheckoutModeSetting::is_optimized() ? 'optimized' : 'classic';

		/**
		 * Filters the text rows shown under a pickup rate of the classic checkout.
		 *
		 * Rows are printed as escaped plain text. Nothing is shown while the
		 * filter returns no rows, which is the default.
		 *
		 * @since 1.10.6
		 *
		 * @param array<int, array{label?: string, value: string}> $rows    Rows to show, empty by default.
		 * @param array<string, mixed>                              $point   Quoted pickup point, see shipbg_get_pickup_rate_point().
		 * @param \WC_Shipping_Rate                                 $rate    The pickup rate.
		 * @param string                                            $context `classic` (standard checkout) or `optimized`.
		 */
		$rows = \apply_filters( 'shipbg_pickup_rate_rows', array(), $point, $rate, $context );
		$rows = self::clean_rows( $rows );

		if ( array() !== $rows ) {
			echo '<div class="shipbg-pickup-rate-rows">';
			foreach ( $rows as $row ) {
				echo '<div class="shipbg-pickup-rate-row">';
				if ( '' !== $row['label'] ) {
					echo '<span class="shipbg-pickup-rate-row__label">' . \esc_html( $row['label'] ) . ': </span>';
				}
				echo '<span class="shipbg-pickup-rate-row__value">' . \esc_html( $row['value'] ) . '</span></div>';
			}
			echo '</div>';
		}

		/**
		 * Fires after a pickup rate's row, for a theme that prints its own markup.
		 *
		 * @since 1.10.6
		 *
		 * @param array<string, mixed> $point Quoted pickup point, see shipbg_get_pickup_rate_point().
		 * @param \WC_Shipping_Rate    $rate  The pickup rate.
		 */
		\do_action( 'shipbg_after_pickup_rate', $point, $rate );
	}

	/**
	 * Keep the rows that carry a text value.
	 *
	 * @param mixed $rows Filter result.
	 * @return array<int, array{label: string, value: string}>
	 */
	private static function clean_rows( $rows ): array {
		$clean = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['value'] ) || ! is_scalar( $row['value'] ) || '' === trim( (string) $row['value'] ) ) {
				continue;
			}
			$clean[] = array(
				'label' => isset( $row['label'] ) && is_scalar( $row['label'] ) ? trim( (string) $row['label'] ) : '',
				'value' => trim( (string) $row['value'] ),
			);
		}

		return $clean;
	}
}
