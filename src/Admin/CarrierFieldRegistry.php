<?php
/**
 * CarrierFieldRegistry file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Surface filter for backend /carriers manifest field descriptors.
 *
 * The backend manifest is the single source of truth for carrier fields; the
 * hand-written per-carrier field lists that used to live here were deleted
 * once both the order metabox and the carrier settings page started rendering
 * straight from the manifest (CarrierFieldRenderer).
 */
class CarrierFieldRegistry {

	/**
	 * Filter a manifest carrier entry's fields to those rendered on a surface.
	 *
	 * Merges 'option_fields' (per-shipment wire options) and 'setting_fields'
	 * (account-level settings) — both share the same descriptor shape. Order is
	 * preserved: option_fields first, then setting_fields. A field that declares an
	 * integer `position` is listed before the others, in ascending position; the rest
	 * keep their order.
	 *
	 * @param array<string, mixed> $entry   A carrier manifest entry (has 'option_fields' and/or 'setting_fields').
	 * @param string               $surface 'settings' or 'metabox'.
	 * @return array<int, array<string, mixed>> Field descriptors for that surface, in order.
	 */
	public static function for_surface( array $entry, string $surface ): array {
		$option_fields  = isset( $entry['option_fields'] ) && is_array( $entry['option_fields'] ) ? $entry['option_fields'] : array();
		$setting_fields = isset( $entry['setting_fields'] ) && is_array( $entry['setting_fields'] ) ? $entry['setting_fields'] : array();
		$fields         = array_merge( $option_fields, $setting_fields );
		$positioned     = array();
		$rest           = array();
		foreach ( $fields as $field ) {
			$surfaces = isset( $field['surfaces'] ) && is_array( $field['surfaces'] ) ? $field['surfaces'] : array();
			if ( ! in_array( $surface, $surfaces, true ) ) {
				continue;
			}
			if ( isset( $field['position'] ) && is_int( $field['position'] ) ) {
				$positioned[] = array(
					'at'    => count( $positioned ),
					'field' => $field,
				);
			} else {
				$rest[] = $field;
			}
		}

		// usort() is not stable before PHP 8: equal positions keep their original order through 'at'.
		usort(
			$positioned,
			static function ( $a, $b ) {
				return array( $a['field']['position'], $a['at'] ) <=> array( $b['field']['position'], $b['at'] );
			}
		);

		return array_merge( array_column( $positioned, 'field' ), $rest );
	}
}
