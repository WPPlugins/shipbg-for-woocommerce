<?php
/**
 * Save-time validation of the checkout-resilience fallback rate prices.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Admin;

use ShipBG\WooCommerce\Services\InvalidMoneyException;
use ShipBG\WooCommerce\Services\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Rejects fallback prices that are not a valid amount (max 2 decimals,
 * non-negative, numeric) instead of silently dropping or rounding them.
 */
final class FallbackRateAmountSanitizer {

	/**
	 * Filter callback for `woocommerce_admin_settings_sanitize_option`.
	 *
	 * @param mixed                $value     Sanitized value WooCommerce is about to save.
	 * @param array<string, mixed> $option    Field definition.
	 * @param mixed                $raw_value Raw posted value.
	 * @return mixed Canonical major-unit string, '' when explicitly cleared, or the stored value when not posted or invalid.
	 */
	public static function sanitize( $value, $option, $raw_value ) {
		$id = is_array( $option ) && isset( $option['id'] ) ? (string) $option['id'] : '';
		if ( 1 !== preg_match( '/^shipbg_fallback_[a-z0-9_]+_amount$/', $id ) ) {
			return $value;
		}

		// A disabled row's price input is not posted; WooCommerce then passes null
		// and expects the stored option to stay untouched. Only an explicitly
		// posted blank clears the price.
		if ( null === $raw_value ) {
			return (string) get_option( $id, '' );
		}

		$raw = is_string( $raw_value ) ? trim( $raw_value ) : $raw_value;
		if ( '' === $raw ) {
			return '';
		}

		try {
			return Money::to_decimal( Money::parse_merchant_decimal( $raw ) );
		} catch ( InvalidMoneyException $e ) {
			if ( class_exists( '\WC_Admin_Settings' ) ) {
				\WC_Admin_Settings::add_error(
					sprintf(
						/* translators: %s: the rejected price. */
						__( 'Fallback price "%s" is invalid. Use a non-negative number with at most two decimals, for example 5.50 or 5,50; the previous value was kept.', 'shipbg-for-woocommerce' ),
						is_scalar( $raw ) ? (string) $raw : ''
					)
				);
			}

			return (string) get_option( $id, '' );
		}
	}

	/**
	 * Option ids of saved fallback prices that no longer parse as an amount.
	 *
	 * Read-only: the stored values are never rewritten.
	 *
	 * @param array<int, string> $option_ids Price option ids to inspect.
	 * @return array<int, string> Offending option ids.
	 */
	public static function find_unparsable_saved_amounts( array $option_ids ): array {
		$invalid = array();
		foreach ( $option_ids as $id ) {
			$raw = trim( (string) get_option( $id, '' ) );
			if ( '' !== $raw && null === Money::try_parse_decimal( $raw ) ) {
				$invalid[] = $id;
			}
		}

		return $invalid;
	}
}
