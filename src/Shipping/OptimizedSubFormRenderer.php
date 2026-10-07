<?php
/**
 * OptimizedSubFormRenderer file.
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
 * OptimizedSubFormRenderer.
 *
 * Active only when mode === optimized. Renders ONE package-level pickup
 * sub-form below the native WC shipping methods list, bound to the
 * currently-chosen rate. When the chosen rate is a pickup kind, the
 * sub-form exposes one WooCommerce SelectWoo pickup field. When the chosen
 * rate is an address kind, the sub-form is hidden via CSS and WC's native
 * address fields are the input surface.
 *
 * Hooks `woocommerce_review_order_after_shipping` — the same hook
 * ClassicCheckoutHandler uses for the overlay picker. In optimized mode
 * ClassicCheckoutHandler short-circuits so only this renderer fires.
 *
 * @since 1.0.0
 */
class OptimizedSubFormRenderer {

	/**
	 * Effective features shared with the field mutator.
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
		if ( ! CheckoutModeSetting::is_optimized() || BlockCheckoutContext::is_block_request() ) {
			return;
		}

		/**
		 * Filters whether ShipBG should render its generic picker slot.
		 *
		 * Checkout builders may return false when they place the native
		 * WooCommerce shipping fragment through their server-side field API.
		 *
		 * @param bool $render Whether to render the generic picker slot.
		 *
		 * @since 1.8.3
		 */
		if ( ! \apply_filters( 'shipbg_enhanced_checkout_render_picker_slot', true ) ) {
			return;
		}

		echo '<section class="shipbg-enhanced-delivery" data-testid="shipbg-enhanced-delivery">';
		echo '<h3 class="shipbg-enhanced-section-title">' . \esc_html__( 'Delivery method', 'shipbg-for-woocommerce' ) . '</h3>';
		echo '<div id="shipbg-optimized-picker-slot" class="shipbg-optimized-picker-slot" data-testid="shipbg-optimized-picker-slot" aria-live="polite"></div>';
		echo '</section>';
	}

	/**
	 * Render the package-level sub-form.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! CheckoutModeSetting::is_optimized() || BlockCheckoutContext::is_block_request() ) {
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

		echo '<div class="shipbg-optimized-subform" data-testid="shipbg-optimized-subform" data-chosen-method="' . \esc_attr( $chosen_method ) . '" data-pickup-active="' . ( $is_pickup_kind ? '1' : '0' ) . '" data-econt-bg-city-postcode="' . ( $this->features->econt_bg_city_postcode_enabled() ? '1' : '0' ) . '">';

		echo '<div class="shipbg-optimized-subform__pickup">';

		if ( $is_fallback ) {
			echo '<label class="shipbg-optimized-subform__label" for="shipbg-fallback-office">';
			echo \esc_html__( 'Preferred pickup office', 'shipbg-for-woocommerce' );
			echo ' <abbr class="required" title="required">*</abbr></label>';
			echo '<input type="text" id="shipbg-fallback-office" class="shipbg-optimized-subform__search" name="shipbg_pickup_point_name" autocomplete="off" value="' . \esc_attr( $pickup_point_name ) . '" placeholder="' . \esc_attr( \__( 'e.g. Sofia, Econt office ul. Ivan Vazov 5', 'shipbg-for-woocommerce' ) ) . '" />';
		} else {
			echo '<label class="shipbg-optimized-subform__label" for="shipbg-pickup-select">';
			echo \esc_html__( 'Choose a pickup point', 'shipbg-for-woocommerce' );
			echo '</label>';
			$required_attr = $is_pickup_kind ? ' aria-required="true" required' : '';
			echo '<select id="shipbg-pickup-select" class="shipbg-optimized-subform__select" data-placeholder="' . \esc_attr( \__( 'Search by city, office name or address...', 'shipbg-for-woocommerce' ) ) . '"' . $required_attr . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $required_attr is a fixed literal.
			echo '<option value=""></option>';
			if ( '' !== $pickup_point_id && '' !== $pickup_point_name ) {
				echo '<option value="' . \esc_attr( $pickup_point_id ) . '" data-carrier-point-id="' . \esc_attr( $carrier_point_id ) . '" selected>' . \esc_html( $pickup_point_name ) . '</option>';
			}
			echo '</select>';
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
}
