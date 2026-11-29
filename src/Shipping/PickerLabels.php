<?php
/**
 * PickerLabels file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.10.6
 */

namespace ShipBG\WooCommerce\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a shop change the texts of ShipBG's checkout UI (finder, map, tabs, tags).
 *
 * @since 1.10.6
 */
final class PickerLabels {

	/**
	 * Apply the `shipbg_checkout_js_labels` filter.
	 *
	 * @param array<string, string> $labels  Labels the surface starts from; empty for Blocks, whose defaults live in its script.
	 * @param string                $context `classic`, `optimized` or `blocks`.
	 * @return array<string, string> Only string values keyed by a string.
	 */
	public static function filter( array $labels, string $context ): array {
		/**
		 * Filters the texts of ShipBG's checkout UI.
		 *
		 * Classic and optimized checkout: `$labels` holds every text (keys such as
		 * `search_placeholder`, `browse_map`, `list`, `map`, `tag_closest`);
		 * return it with the values you want changed. Blocks: `$labels` is empty
		 * and the keys you return override the script's own texts (same key names
		 * as the `shipbg.checkout.labels` JS filter, see docs/js-hooks.md).
		 * Non-string values are ignored. The JS filter runs afterwards.
		 *
		 * @since 1.10.6
		 *
		 * @param array<string, string> $labels  Texts by key.
		 * @param string                $context `classic`, `optimized` or `blocks`.
		 */
		$filtered = \apply_filters( 'shipbg_checkout_js_labels', $labels, $context );
		if ( ! is_array( $filtered ) ) {
			return $labels;
		}

		$clean = array();
		foreach ( $filtered as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$clean[ $key ] = $value;
			}
		}

		return $clean;
	}
}
