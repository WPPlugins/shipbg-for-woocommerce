<?php
/**
 * Canonicalises the decimal numbers a merchant typed into the order metabox.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Turns "1,5" and "1.5" into the same canonical dot-decimal string before the
 * metabox form is validated or sent anywhere, and rejects an ambiguous or
 * malformed entry with a message that names the field. Blank stays blank
 * (not entered); nothing is stripped, rounded or guessed.
 */
final class PostedNumbers {

	/**
	 * Decimal parcel fields of the metabox, with the maximum fraction digits.
	 *
	 * Weight allows the 6 digits the pre-filled order weight can carry, so an
	 * untouched pre-filled value always round-trips.
	 *
	 * @var array<string, int>
	 */
	private const PARCEL_FIELDS = array(
		'weight' => 6,
		'length' => 2,
		'width'  => 2,
		'height' => 2,
	);

	/**
	 * Decimal carrier-option fields, keyed by option name, with the maximum
	 * fraction digits. Applied to every carrier's options and to each of its
	 * `parcels` rows, so no carrier is named here.
	 *
	 * @var array<string, int>
	 */
	private const CARRIER_FIELDS = array(
		'unit_value'             => 2,
		'external_shipping_cost' => 2,
		'weight'                 => 6,
		'length'                 => 2,
		'width'                  => 2,
		'height'                 => 2,
		'depth'                  => 2,
	);

	/**
	 * Canonicalise every decimal field of a posted metabox form.
	 *
	 * @param array<string, mixed> $form_data Posted form (`parcel`, `carrier_options`, …).
	 * @return array{form_data: array<string, mixed>, error: string|null} The form with its decimal fields as dot-decimal strings, or a merchant-facing error naming the first invalid field.
	 */
	public static function normalize( array $form_data ): array {
		$error = null;

		if ( isset( $form_data['parcel'] ) && is_array( $form_data['parcel'] ) ) {
			$form_data['parcel'] = self::normalize_fields( $form_data['parcel'], self::PARCEL_FIELDS, $error );
		}

		if ( null === $error && isset( $form_data['carrier_options'] ) && is_array( $form_data['carrier_options'] ) ) {
			foreach ( $form_data['carrier_options'] as $slug => $options ) {
				if ( ! is_array( $options ) ) {
					continue;
				}
				$options = self::normalize_fields( $options, self::CARRIER_FIELDS, $error );
				if ( isset( $options['parcels'] ) && is_array( $options['parcels'] ) ) {
					foreach ( $options['parcels'] as $index => $row ) {
						if ( is_array( $row ) ) {
							$options['parcels'][ $index ] = self::normalize_fields( $row, self::CARRIER_FIELDS, $error );
						}
					}
				}
				$form_data['carrier_options'][ $slug ] = $options;
			}
		}

		return array(
			'form_data' => $form_data,
			'error'     => $error,
		);
	}

	/**
	 * Canonicalise the listed fields of one flat array; stops at the first invalid one.
	 *
	 * @param array<string, mixed> $values Posted values.
	 * @param array<string, int>   $fields Field name => maximum fraction digits.
	 * @param string|null          $error  Set to a merchant-facing message when a present field is not a valid number.
	 * @return array<string, mixed>
	 */
	private static function normalize_fields( array $values, array $fields, ?string &$error ): array {
		foreach ( $fields as $key => $decimals ) {
			if ( null !== $error || ! array_key_exists( $key, $values ) ) {
				continue;
			}
			$raw = $values[ $key ];
			if ( null === $raw || ( is_string( $raw ) && '' === trim( $raw ) ) ) {
				continue;
			}

			try {
				$values[ $key ] = Money::parse_merchant_number( $raw, $decimals );
			} catch ( InvalidMoneyException $e ) {
				$error = sprintf(
					/* translators: 1: field name such as "Weight", 2: the rejected entry, 3: maximum decimal places. */
					__( '%1$s "%2$s" is not a valid number. Use digits with one "." or "," decimal mark and at most %3$d decimal places, for example 1.5 or 1,5.', 'shipbg-for-woocommerce' ),
					self::label( $key ),
					is_scalar( $raw ) ? (string) $raw : '',
					$decimals
				);
			}
		}

		return $values;
	}

	/**
	 * Merchant-facing name of a decimal field.
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	private static function label( string $key ): string {
		switch ( $key ) {
			case 'weight':
				return __( 'Weight', 'shipbg-for-woocommerce' );
			case 'length':
				return __( 'Length', 'shipbg-for-woocommerce' );
			case 'width':
				return __( 'Width', 'shipbg-for-woocommerce' );
			case 'height':
				return __( 'Height', 'shipbg-for-woocommerce' );
			case 'depth':
				return __( 'Depth', 'shipbg-for-woocommerce' );
			case 'unit_value':
				return __( 'Unit value', 'shipbg-for-woocommerce' );
			case 'external_shipping_cost':
				return __( 'External shipping cost', 'shipbg-for-woocommerce' );
		}

		return $key;
	}
}
