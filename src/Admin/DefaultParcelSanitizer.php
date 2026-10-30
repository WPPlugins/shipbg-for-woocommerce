<?php
/**
 * Save-time validation of the default package weight and size settings.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Admin;

use ShipBG\WooCommerce\Services\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Accepts "1.5" and "1,5" for the default parcel fields and stores the dot
 * form; anything ambiguous is rejected with a visible error and the previous
 * value is kept, never stripped or guessed.
 */
final class DefaultParcelSanitizer {

	/**
	 * Option id => maximum fraction digits.
	 *
	 * @var array<string, int>
	 */
	private const FIELDS = array(
		'shipbg_default_weight' => 6,
		'shipbg_default_length' => 2,
		'shipbg_default_width'  => 2,
		'shipbg_default_height' => 2,
	);

	/**
	 * Filter callback for `woocommerce_admin_settings_sanitize_option`.
	 *
	 * @param mixed                $value     Sanitized value WooCommerce is about to save.
	 * @param array<string, mixed> $option    Field definition.
	 * @param mixed                $raw_value Raw posted value.
	 * @return string|null Canonical dot-decimal string, or null (field not saved) when not posted or invalid.
	 */
	public static function sanitize( $value, $option, $raw_value ) {
		$id = is_array( $option ) && isset( $option['id'] ) ? (string) $option['id'] : '';
		if ( ! isset( self::FIELDS[ $id ] ) ) {
			return $value;
		}

		if ( null === $raw_value ) {
			return null;
		}

		$raw = is_string( $raw_value ) ? trim( $raw_value ) : $raw_value;

		$number = Money::try_parse_merchant_number( $raw, self::FIELDS[ $id ] );
		if ( null !== $number && ( 'shipbg_default_weight' !== $id || (float) $number > 0 ) ) {
			return $number;
		}

		if ( class_exists( '\WC_Admin_Settings' ) ) {
			$entry = is_scalar( $raw ) ? (string) $raw : '';
			if ( 'shipbg_default_weight' === $id ) {
				$message = sprintf(
					/* translators: 1: the rejected entry, 2: maximum decimal places. */
					__( '"%1$s" is not a valid default package value. Use a number greater than 0 with one "." or "," decimal mark and at most %2$d decimal places, for example 1.5 or 1,5; the previous value was kept.', 'shipbg-for-woocommerce' ),
					$entry,
					self::FIELDS[ $id ]
				);
			} else {
				$message = sprintf(
					/* translators: 1: the rejected entry, 2: maximum decimal places. */
					__( '"%1$s" is not a valid default package value. Use a number of 0 or more with one "." or "," decimal mark and at most %2$d decimal places, for example 1.5 or 1,5; the previous value was kept.', 'shipbg-for-woocommerce' ),
					$entry,
					self::FIELDS[ $id ]
				);
			}
			\WC_Admin_Settings::add_error( $message );
		}

		// Null makes WC_Admin_Settings::save_fields() skip the field: the stored row (or its absence) stays as it was.
		return null;
	}
}
