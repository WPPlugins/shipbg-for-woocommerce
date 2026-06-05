<?php
/**
 * OptimizedSubFormRenderer file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Settings\CheckoutModeSetting;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OptimizedSubFormRenderer.
 *
 * Active only when mode === optimized. Renders ONE package-level pickup
 * sub-form below the native WC shipping methods list, bound to the
 * currently-chosen rate. When the chosen rate is a pickup kind, the
 * sub-form exposes the pickup-point search input + "Show on map" button
 * (re-using the existing MapModal JS). When the chosen rate is an address
 * kind, the sub-form is hidden via CSS and WC's native address fields are
 * the input surface.
 *
 * Hooks `woocommerce_review_order_after_shipping` — the same hook
 * ClassicCheckoutHandler uses for the overlay picker. In optimized mode
 * ClassicCheckoutHandler short-circuits so only this renderer fires.
 *
 * @since 1.0.0
 */
class OptimizedSubFormRenderer {

	/**
	 * Register WC hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		\add_action( 'woocommerce_review_order_after_shipping', array( $this, 'render' ), 5 );
		\add_action( 'woocommerce_after_checkout_billing_form', array( $this, 'render_picker_slot' ), 5 );
	}

	/**
	 * Render an empty picker slot inside #customer_details so optimized-classic.js
	 * can relocate the native WC shipping-method radio list into it (left column).
	 *
	 * @return void
	 */
	public function render_picker_slot(): void {
		if ( ! CheckoutModeSetting::is_optimized() ) {
			return;
		}

		echo '<div id="shipbg-optimized-picker-slot" class="shipbg-optimized-picker-slot" data-testid="shipbg-optimized-picker-slot" aria-live="polite"></div>';
	}

	/**
	 * Render the package-level sub-form.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! CheckoutModeSetting::is_optimized() ) {
			return;
		}

		$chosen_method  = $this->chosen_method_id();
		$is_pickup_kind = $this->is_pickup_kind( $chosen_method );

		$pickup_point_id   = $this->session_value( 'shipbg_pickup_point_id' );
		$pickup_point_name = $this->session_value( 'shipbg_pickup_point_name' );
		$carrier_point_id  = $this->session_value( 'shipbg_carrier_point_id' );

		$delivery_options = array();
		if ( \function_exists( 'WC' ) && \is_object( \WC() ) && isset( \WC()->session ) ) {
			$stored           = \WC()->session->get( 'shipbg_delivery_options', array() );
			$delivery_options = is_array( $stored ) ? $stored : array();
		}
		$is_fallback = ! empty( $delivery_options['is_fallback'] );

		$hidden_attr = $is_pickup_kind ? '' : ' hidden';

		echo '<tr class="shipbg-optimized-subform-row" data-testid="shipbg-optimized-subform-row"' . $hidden_attr . '><td colspan="2">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $hidden_attr is a fixed literal.

		echo '<div class="shipbg-optimized-subform" data-testid="shipbg-optimized-subform" data-chosen-method="' . \esc_attr( $chosen_method ) . '" data-pickup-active="' . ( $is_pickup_kind ? '1' : '0' ) . '">';

		echo '<div class="shipbg-optimized-subform__pickup">';

		if ( $is_fallback ) {
			echo '<label class="shipbg-optimized-subform__label" for="shipbg-fallback-office">';
			\esc_html_e( 'Preferred pickup office', 'shipbg-for-woocommerce' );
			echo ' <abbr class="required" title="required">*</abbr></label>';
			echo '<input type="text" id="shipbg-fallback-office" class="shipbg-optimized-subform__search" name="shipbg_pickup_point_name" autocomplete="off" value="' . \esc_attr( $pickup_point_name ) . '" placeholder="' . \esc_attr__( 'e.g. Sofia, Econt office ul. Ivan Vazov 5', 'shipbg-for-woocommerce' ) . '" />';
		} else {
			echo '<label class="shipbg-optimized-subform__label" for="shipbg-pickup-search">';
			\esc_html_e( 'Choose a pickup point', 'shipbg-for-woocommerce' );
			echo '</label>';

			echo '<div class="shipbg-optimized-subform__inputs">';
			echo '<input type="text" id="shipbg-pickup-search" class="shipbg-optimized-subform__search" autocomplete="off" placeholder="' . \esc_attr__( 'Search by office name or address...', 'shipbg-for-woocommerce' ) . '" />';
			echo '<button type="button" class="button shipbg-browse-map-btn shipbg-optimized-subform__map-button" data-action="open-map">';
			\esc_html_e( 'Show on map', 'shipbg-for-woocommerce' );
			echo '</button>';
			echo '</div>';

			echo '<div class="shipbg-optimized-subform__selected"' . ( '' === $pickup_point_name ? ' hidden' : '' ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hidden attr is a fixed literal.
			echo '<span class="shipbg-optimized-subform__selected-label">' . \esc_html__( 'Selected:', 'shipbg-for-woocommerce' ) . '</span> ';
			echo '<span class="shipbg-optimized-subform__selected-name">' . \esc_html( $pickup_point_name ) . '</span>';
			echo '</div>';
		}

		echo '</div>';

		// Hidden inputs use id= (alongside name=) so the classic SelectionController's
		// MapModal point-select dispatch (#shipbg_* selectors) writes here too —
		// optimized-classic.js then triggers update_checkout on the change.
		echo '<input type="hidden" id="shipbg_delivery_type" name="shipbg_delivery_type" value="' . \esc_attr( $is_pickup_kind ? 'pickup' : 'address' ) . '" />';
		echo '<input type="hidden" id="shipbg_pickup_point_id" name="shipbg_pickup_point_id" value="' . \esc_attr( $pickup_point_id ) . '" />';
		if ( ! $is_fallback ) {
			echo '<input type="hidden" id="shipbg_pickup_point_name" name="shipbg_pickup_point_name" value="' . \esc_attr( $pickup_point_name ) . '" />';
		}
		echo '<input type="hidden" id="shipbg_carrier_point_id" name="shipbg_carrier_point_id" value="' . \esc_attr( $carrier_point_id ) . '" />';
		echo '<input type="hidden" id="shipbg_selected_option_id" name="shipbg_selected_option_id" value="' . \esc_attr( $this->derive_selected_option_id( $chosen_method, $pickup_point_id ) ) . '" />';

		echo '</div>';
		echo '</td></tr>';
	}

	/**
	 * Get the chosen shipping method id, stripped of the `:N` instance suffix.
	 *
	 * @return string
	 */
	private function chosen_method_id(): string {
		if ( ! function_exists( 'WC' ) || ! is_object( \WC() ) || ! isset( \WC()->session ) ) {
			return '';
		}

		$chosen = \WC()->session->get( 'chosen_shipping_methods', array() );
		if ( ! is_array( $chosen ) || empty( $chosen[0] ) ) {
			return '';
		}

		return (string) preg_replace( '/:\d+$/', '', (string) $chosen[0] );
	}

	/**
	 * Whether the given rate id encodes a pickup-style delivery type.
	 *
	 * @param  string $method_id  Rate id (no instance suffix).
	 * @return bool
	 */
	private function is_pickup_kind( string $method_id ): bool {
		if ( 0 !== strpos( $method_id, 'shipbg_' ) ) {
			return false;
		}

		$parts         = explode( '_', $method_id );
		$delivery_type = (string) end( $parts );

		return in_array( $delivery_type, array( 'office', 'locker', 'postbox' ), true );
	}

	/**
	 * Read a session value as a string, returning empty when unset.
	 *
	 * @param  string $key  Session key.
	 * @return string
	 */
	private function session_value( string $key ): string {
		if ( ! function_exists( 'WC' ) || ! is_object( \WC() ) || ! isset( \WC()->session ) ) {
			return '';
		}

		$value = \WC()->session->get( $key, '' );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Build the optimized-mode `shipbg_selected_option_id` hidden input value.
	 *
	 * In optimized mode the rate id already encodes (carrier, delivery_type),
	 * so the only additional component is the pickup_point_id. We compose
	 * `<rate_id>:<pickup_point_id>` so server-side carrier-account routing
	 * has a single string to parse.
	 *
	 * @param  string $rate_id          Chosen rate id (no instance suffix).
	 * @param  string $pickup_point_id  Selected pickup point id (may be empty).
	 * @return string
	 */
	private function derive_selected_option_id( string $rate_id, string $pickup_point_id ): string {
		if ( '' === $rate_id ) {
			return '';
		}

		return '' === $pickup_point_id ? $rate_id : $rate_id . ':' . $pickup_point_id;
	}
}
