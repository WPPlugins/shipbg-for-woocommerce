<?php
/**
 * OptimizedFieldsMutator file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Blocks\BlockCheckoutContext;
use ShipBG\WooCommerce\Services\IntegrationFeatures;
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

	/**
	 * Effective features shared with the fragment renderer.
	 *
	 * @var IntegrationFeatures
	 */
	private $features;

	/**
	 * Constructor.
	 *
	 * @param IntegrationFeatures|null $features Request-scoped effective features.
	 */
	public function __construct( ?IntegrationFeatures $features = null ) {
		$this->features = $features ?? new IntegrationFeatures();
	}

	private const IDENTITY_PRIORITIES = array(
		'billing_first_name' => 1,
		'billing_last_name'  => 2,
		'billing_email'      => 3,
		'billing_phone'      => 4,
	);

	/**
	 * Field key ShipBG sets on each address field it made optional for an
	 * office/locker rate. CheckoutFieldsNotice reads it to tell this relaxation
	 * from a theme or plugin that makes the field optional; it is removed at the
	 * end of the filter chain, before WooCommerce renders or validates.
	 */
	public const PICKUP_RELAXED_MARKER = 'shipbg_pickup_relaxed';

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
		\add_filter( 'woocommerce_checkout_fields', array( $this, 'relax_econt_postcode' ), PHP_INT_MAX );
		\add_filter( 'woocommerce_checkout_fields', array( $this, 'remove_pickup_marker' ), PHP_INT_MAX );
	}

	/**
	 * Whether ShipBG made a checkout field optional for an office/locker rate.
	 *
	 * @param mixed $field One checkout field definition.
	 * @return bool
	 */
	public static function is_relaxed_for_pickup( $field ): bool {
		return is_array( $field ) && ! empty( $field[ self::PICKUP_RELAXED_MARKER ] );
	}

	/**
	 * Remove the pickup-relaxation marker once every other filter has run.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $fields Checkout fields.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public function remove_pickup_marker( array $fields ): array {
		foreach ( array( 'billing', 'shipping' ) as $section ) {
			if ( empty( $fields[ $section ] ) || ! is_array( $fields[ $section ] ) ) {
				continue;
			}
			foreach ( $fields[ $section ] as $key => $field ) {
				if ( is_array( $field ) ) {
					unset( $fields[ $section ][ $key ][ self::PICKUP_RELAXED_MARKER ] );
				}
			}
		}

		return $fields;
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
			$fields = $this->relax_address_fields( $fields, self::RELAXED_ADDRESS_FIELDS, true );
		}

		return $this->relax_econt_postcode( $fields );
	}

	/**
	 * Apply backend-authorized delivery postcode requiredness after merchant filters.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $fields Checkout fields.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public function relax_econt_postcode( array $fields ): array {
		foreach ( array( 'billing', 'shipping' ) as $section ) {
			$key = $section . '_postcode';
			if ( isset( $fields[ $section ][ $key ]['shipbg_econt_native_required'] ) ) {
				if ( ! $this->chosen_rate_is_pickup_kind() ) {
					$fields[ $section ][ $key ]['required'] = ! empty( $fields[ $section ][ $key ]['required'] ) || $fields[ $section ][ $key ]['shipbg_econt_native_required'];
				}
				unset( $fields[ $section ][ $key ]['shipbg_econt_native_required'] );
			}
		}

		if ( ! CheckoutModeSetting::is_optimized() || BlockCheckoutContext::is_block_request() ) {
			return $fields;
		}

		$section = $this->optional_econt_postcode_section();
		if ( null === $section || ! $this->features->econt_bg_city_postcode_enabled() ) {
			return $fields;
		}

		$key = $section . '_postcode';
		if ( isset( $fields[ $section ][ $key ] ) && is_array( $fields[ $section ][ $key ] ) ) {
			$fields[ $section ][ $key ]['shipbg_econt_native_required'] = ! empty( $fields[ $section ][ $key ]['required'] );
			$fields = $this->relax_address_fields( $fields, array( $key ) );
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
	 * @param  string[]                                           $field_keys Address fields to relax.
	 * @param  bool                                               $for_pickup Mark the fields as relaxed for an office/locker rate.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private function relax_address_fields( array $fields, array $field_keys = self::RELAXED_ADDRESS_FIELDS, bool $for_pickup = false ): array {
		foreach ( $field_keys as $field_key ) {
			$section = 0 === strpos( $field_key, 'shipping_' ) ? 'shipping' : 'billing';
			if ( isset( $fields[ $section ][ $field_key ] ) && is_array( $fields[ $section ][ $field_key ] ) ) {
				if ( ! empty( $fields[ $section ][ $field_key ]['required'] ) ) {
					$custom_attributes                                     = $fields[ $section ][ $field_key ]['custom_attributes'] ?? array();
					$custom_attributes['data-shipbg-address-required']     = '1';
					$fields[ $section ][ $field_key ]['custom_attributes'] = $custom_attributes;
				}
				$fields[ $section ][ $field_key ]['required'] = false;
				if ( $for_pickup ) {
					$fields[ $section ][ $field_key ][ self::PICKUP_RELAXED_MARKER ] = true;
				}
			}
		}

		return $fields;
	}

	/**
	 * Identify the delivery postcode whose native requiredness may be relaxed.
	 *
	 * @return string|null
	 */
	private function optional_econt_postcode_section(): ?string {
		if ( ! function_exists( 'WC' ) || ! is_object( \WC() ) || ! isset( \WC()->session ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only checkout field filtering.
		$data = \wp_unslash( $_POST );
		if ( isset( $data['post_data'] ) && is_string( $data['post_data'] ) ) {
			parse_str( $data['post_data'], $serialized );
			$data = array_merge( $serialized, $data );
		}

		$chosen = $data['shipping_method'] ?? \WC()->session->get( 'chosen_shipping_methods', array() );
		if ( ! is_array( $chosen ) || ! isset( $chosen[0] ) || ! is_string( $chosen[0] ) || ! preg_match( '/^shipbg_econt_home_delivery(?:_[a-f0-9]+)?(?::\d+)?$/', $chosen[0] ) ) {
			return null;
		}

		$separate_shipping = ! empty( $data['ship_to_different_address'] );
		if ( empty( $data ) ) {
			$separate_shipping = (bool) \apply_filters( 'woocommerce_ship_to_different_address_checked', 'shipping' === \get_option( 'woocommerce_ship_to_destination' ) );
		}
		if ( 'billing_only' === \get_option( 'woocommerce_ship_to_destination' ) ) {
			$separate_shipping = false;
		}
		$section = $separate_shipping ? 'shipping' : 'billing';
		$key     = $section . '_country';
		if ( array_key_exists( $key, $data ) ) {
			$country = $data[ $key ];
		} elseif ( empty( $data ) && isset( \WC()->customer ) ) {
			$getter  = 'get_' . $key;
			$country = \WC()->customer->$getter();
		} else {
			return null;
		}

		return 'BG' === $country ? $section : null;
	}

	/**
	 * Whether the currently-chosen shipping method id is a pickup kind.
	 *
	 * See ShipBGShippingMethod::is_pickup_rate().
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

		return ShipBGShippingMethod::is_pickup_rate( (string) $chosen[0] );
	}
}
