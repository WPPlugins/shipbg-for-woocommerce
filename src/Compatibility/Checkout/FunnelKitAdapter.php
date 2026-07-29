<?php
/**
 * FunnelKitAdapter file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.8.3
 */

namespace ShipBG\WooCommerce\Compatibility\Checkout;

use ShipBG\WooCommerce\Blocks\BlockCheckoutContext;
use ShipBG\WooCommerce\Settings\CheckoutModeSetting;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adapts FunnelKit's native fieldsets for Enhanced classic checkout.
 *
 * @since 1.8.3
 */
final class FunnelKitAdapter {

	/**
	 * Register compatibility hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		\add_filter( 'wfacp_get_fieldsets', array( $this, 'handle_wfacp_get_fieldsets' ) );
		\add_filter( 'shipbg_enhanced_checkout_render_identity_heading', array( $this, 'handle_render_shipbg_heading' ) );
		\add_filter( 'shipbg_enhanced_checkout_render_picker_slot', array( $this, 'handle_render_shipbg_heading' ) );
		\add_filter(
			'shipbg_enhanced_checkout_compatibility_adapters',
			array( $this, 'handle_shipbg_enhanced_checkout_compatibility_adapters' )
		);
	}

	/**
	 * Move FunnelKit's own shipping calculator before its shipping-address fields.
	 *
	 * FunnelKit continues to own and refresh the `.wfacp_shipping_options`
	 * fragment at the new server-rendered location.
	 *
	 * @internal
	 *
	 * @param mixed $fieldsets FunnelKit fieldsets grouped by checkout step.
	 * @return array<string, mixed>
	 */
	public function handle_wfacp_get_fieldsets( $fieldsets ): array {
		$fieldsets = is_array( $fieldsets ) ? $fieldsets : array();
		if ( ! $this->is_active() ) {
			return $fieldsets;
		}

		foreach ( $fieldsets as $step => $sections ) {
			if ( ! is_array( $sections ) ) {
				continue;
			}

			$calculator      = null;
			$calculator_key  = null;
			$calculator_html = null;
			$source_index    = null;
			$delivery_index  = null;
			$identity_index  = null;

			foreach ( $sections as $section_index => $section ) {
				if ( ! is_array( $section ) || ! isset( $section['fields'] ) || ! is_array( $section['fields'] ) ) {
					continue;
				}

				foreach ( $section['fields'] as $field_key => $field ) {
					if ( ! is_array( $field ) ) {
						continue;
					}

					$field_id = isset( $field['id'] ) ? (string) $field['id'] : '';
					if ( 'shipping_calculator' === $field_id ) {
						$calculator     = $field;
						$calculator_key = $field_key;
						$source_index   = $section_index;
					}
					if ( 'wfacp_divider_shipping' === $field_id ) {
						$delivery_index = $section_index;
					}
					if ( 'billing_email' === $field_id ) {
						$identity_index = $section_index;
					}
				}
			}

			if ( null === $calculator || null === $source_index || null === $delivery_index ) {
				continue;
			}

			if ( isset( $sections[ $source_index ]['html_fields'] ) && is_array( $sections[ $source_index ]['html_fields'] ) && array_key_exists( 'shipping_calculator', $sections[ $source_index ]['html_fields'] ) ) {
				$calculator_html = $sections[ $source_index ]['html_fields']['shipping_calculator'];
				unset( $sections[ $source_index ]['html_fields']['shipping_calculator'] );
			}

			if ( $source_index !== $delivery_index ) {
				unset( $sections[ $source_index ]['fields'][ $calculator_key ] );
				$sections[ $delivery_index ]['fields'] = array_merge(
					array( $calculator ),
					$sections[ $delivery_index ]['fields']
				);
			}

			if ( null !== $calculator_html ) {
				$delivery_html_fields                       = isset( $sections[ $delivery_index ]['html_fields'] ) && is_array( $sections[ $delivery_index ]['html_fields'] )
					? $sections[ $delivery_index ]['html_fields']
					: array();
				$sections[ $delivery_index ]['html_fields'] = array_merge(
					array( 'shipping_calculator' => $calculator_html ),
					$delivery_html_fields
				);
			}

			$delivery_class = isset( $sections[ $delivery_index ]['class'] )
				? (string) $sections[ $delivery_index ]['class']
				: '';
			if ( ! preg_match( '/(?:^|\s)shipbg-funnelkit-delivery-section(?:\s|$)/', $delivery_class ) ) {
				$delivery_class .= ' shipbg-funnelkit-delivery-section';
			}

			$sections[ $delivery_index ]['name']  = \__( 'Delivery method', 'shipbg-for-woocommerce' );
			$sections[ $delivery_index ]['class'] = trim( $delivery_class );

			if ( null !== $identity_index ) {
				$identity_name = isset( $sections[ $identity_index ]['name'] )
					? (string) $sections[ $identity_index ]['name']
					: '';
				if ( '' === trim( $identity_name ) ) {
					$sections[ $identity_index ]['name'] = \__( 'Your details', 'shipbg-for-woocommerce' );
				}
			}

			$fieldsets[ $step ] = $sections;
		}

		return $fieldsets;
	}

	/**
	 * Let FunnelKit's fieldset headings replace ShipBG's generic headings.
	 *
	 * @internal
	 *
	 * @param mixed $render Whether ShipBG should render the generic element.
	 * @return bool
	 */
	public function handle_render_shipbg_heading( $render ): bool {
		return $this->is_active() ? false : (bool) $render;
	}

	/**
	 * Add FunnelKit's checkout selectors when its checkout module is loaded.
	 *
	 * @internal
	 *
	 * @param mixed $adapters Registered compatibility adapters.
	 * @return array<int, array<string, mixed>>
	 */
	public function handle_shipbg_enhanced_checkout_compatibility_adapters( $adapters ): array {
		$adapters = is_array( $adapters ) ? array_values( $adapters ) : array();

		if ( ! \defined( 'WFACP_VERSION' ) || ! \class_exists( 'WFACP_Common' ) ) {
			return $adapters;
		}

		$adapters[] = array(
			'id'                                 => 'funnelkit',
			'root_selector'                      => '#wfacp_checkout_form',
			'shipping_selection_mirror_selector' => '.wfacp_hidden_shipping',
			'loading_target_selector'            => '.wfacp_shipping_options',
			'visible_loading_indicator'          => true,
			'required_address_field_selectors'   => array(
				'#shipping_address_1',
				'#shipping_city',
				'#shipping_postcode',
				'#shipping_country',
			),
			'recalculation_field_selectors'      => array(
				'#shipping_address_1',
				'#shipping_city',
				'#shipping_postcode',
			),
			'required_row_classes'               => array( 'wfacp_field_required' ),
		);

		return $adapters;
	}

	/**
	 * Whether FunnelKit owns the active Enhanced classic checkout request.
	 *
	 * @return bool
	 */
	private function is_active(): bool {
		if ( ! \defined( 'WFACP_VERSION' ) || ! \class_exists( 'WFACP_Common' ) ) {
			return false;
		}
		if ( ! CheckoutModeSetting::is_optimized() || ! \function_exists( 'is_checkout' ) || ! \is_checkout() ) {
			return false;
		}
		if ( \function_exists( 'is_order_received_page' ) && \is_order_received_page() ) {
			return false;
		}

		return ! BlockCheckoutContext::is_block_request();
	}
}
