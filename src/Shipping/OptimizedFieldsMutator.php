<?php
/**
 * OptimizedFieldsMutator file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Blocks\BlockCheckoutContext;
use ShipBG\WooCommerce\Settings\CheckoutModeSetting;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OptimizedFieldsMutator.
 *
 * Active only when mode === optimized. Filters `woocommerce_checkout_fields`
 * to (1) bump identity fields (first/last name, email, phone) to the top of
 * the form via WC priority, and (2) relax address-required validation when
 * the chosen shipping rate is a pickup kind.
 *
 * Activation is gated on mode + the chosen rate id prefix. Identity reorder
 * is unconditional in optimized mode; field-relax fires only when WC's
 * `chosen_shipping_methods` says the customer picked a pickup-kind rate
 * (`shipbg_<carrier>_<office|locker|postbox>`).
 *
 * @since 1.0.0
 */
class OptimizedFieldsMutator {

	private const IDENTITY_PRIORITIES = array(
		'billing_first_name' => 1,
		'billing_last_name'  => 2,
		'billing_email'      => 3,
		'billing_phone'      => 4,
	);

	private const RELAXED_ADDRESS_FIELDS = array(
		'billing_address_1',
		'billing_address_2',
		'billing_city',
		'billing_state',
		'billing_postcode',
		'shipping_address_1',
		'shipping_address_2',
		'shipping_city',
		'shipping_state',
		'shipping_postcode',
	);

	/**
	 * Register WC hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		\add_filter( 'woocommerce_checkout_fields', array( $this, 'reorder_and_relax' ), 20 );
	}

	/**
	 * Filter callback.
	 *
	 * @param  array<string, array<string, array<string, mixed>>> $fields  Checkout fields keyed by section.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public function reorder_and_relax( $fields ): array {
		if ( ! is_array( $fields ) ) {
			return array();
		}

		if ( ! CheckoutModeSetting::is_optimized() || BlockCheckoutContext::is_block_request() ) {
			return $fields;
		}

		$fields = $this->reorder_identity_fields( $fields );

		if ( $this->chosen_rate_is_pickup_kind() ) {
			$fields = $this->relax_address_fields( $fields );
		}

		return $fields;
	}

	/**
	 * Bump identity fields to the top of the billing section.
	 *
	 * @param  array<string, array<string, array<string, mixed>>> $fields  Fields keyed by section.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private function reorder_identity_fields( array $fields ): array {
		if ( empty( $fields['billing'] ) || ! is_array( $fields['billing'] ) ) {
			return $fields;
		}

		foreach ( self::IDENTITY_PRIORITIES as $field_key => $priority ) {
			if ( isset( $fields['billing'][ $field_key ] ) && is_array( $fields['billing'][ $field_key ] ) ) {
				$fields['billing'][ $field_key ]['priority'] = $priority;
			}
		}

		return $fields;
	}

	/**
	 * Mark address-line / city / postcode fields as not required.
	 *
	 * @param  array<string, array<string, array<string, mixed>>> $fields  Fields keyed by section.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private function relax_address_fields( array $fields ): array {
		foreach ( self::RELAXED_ADDRESS_FIELDS as $field_key ) {
			$section = 0 === strpos( $field_key, 'shipping_' ) ? 'shipping' : 'billing';
			if ( isset( $fields[ $section ][ $field_key ] ) && is_array( $fields[ $section ][ $field_key ] ) ) {
				if ( ! empty( $fields[ $section ][ $field_key ]['required'] ) ) {
					$custom_attributes                                     = $fields[ $section ][ $field_key ]['custom_attributes'] ?? array();
					$custom_attributes['data-shipbg-address-required']     = '1';
					$fields[ $section ][ $field_key ]['custom_attributes'] = $custom_attributes;
				}
				$fields[ $section ][ $field_key ]['required'] = false;
			}
		}

		return $fields;
	}

	/**
	 * Whether the currently-chosen shipping method id is a pickup kind.
	 *
	 * Pickup kinds in optimized mode follow the canonical rate id format
	 * `shipbg_<carrier>_<office|locker|postbox>`. We derive the kind by
	 * splitting on `_` and inspecting the trailing segment.
	 *
	 * @return bool
	 */
	private function chosen_rate_is_pickup_kind(): bool {
		if ( ! function_exists( 'WC' ) || ! is_object( \WC() ) || ! isset( \WC()->session ) ) {
			return false;
		}

		$chosen = \WC()->session->get( 'chosen_shipping_methods', array() );
		if ( ! is_array( $chosen ) || empty( $chosen[0] ) ) {
			return false;
		}

		$method_id = (string) $chosen[0];
		$method_id = (string) preg_replace( '/:\d+$/', '', $method_id );

		if ( 0 !== strpos( $method_id, 'shipbg_' ) ) {
			return false;
		}

		$parts         = explode( '_', $method_id );
		$delivery_type = (string) end( $parts );

		return in_array( $delivery_type, array( 'office', 'locker', 'postbox' ), true );
	}
}
