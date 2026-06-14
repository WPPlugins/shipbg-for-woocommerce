<?php
/**
 * MetaboxField helper.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds custom_attributes arrays for the order-metabox fields rendered with
 * the woocommerce_wp_* field helpers.
 */
class MetaboxField {

	/**
	 * Custom attributes for a metabox field: the JS form-collector contract
	 * (data-shipbg-scope / data-shipbg-key), the create-only disabled state,
	 * and any extra attributes merged on top.
	 *
	 * @param  string               $scope     Collector scope (root|options|parcel|carrier:slug).
	 * @param  string               $key       Collector key (dot-notation allowed).
	 * @param  bool                 $is_create Whether the metabox is in the create state.
	 * @param  array<string,string> $extra     Extra attributes (step, min, required, data-*, …).
	 * @return array<string,string>
	 */
	public static function attrs( string $scope, string $key, bool $is_create, array $extra = array() ): array {
		$attrs = array(
			'data-shipbg-scope' => $scope,
			'data-shipbg-key'   => $key,
		);
		if ( ! $is_create ) {
			$attrs['disabled'] = 'disabled';
			// Marks the field as locked by the create-state (a shipment exists),
			// so the visibility evaluator never re-enables it when showing a
			// conditional field. Without this, applyVisibility's `disabled =
			// !show` would defeat the read-only state of a generated shipment.
			$attrs['data-shipbg-locked'] = '1';
		}
		return array_merge( $attrs, $extra );
	}
}
