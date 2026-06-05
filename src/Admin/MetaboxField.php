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
		}
		return array_merge( $attrs, $extra );
	}
}
