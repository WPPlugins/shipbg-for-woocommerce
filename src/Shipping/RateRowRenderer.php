<?php
/**
 * RateRowRenderer file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Core\Plugin;
use ShipBG\WooCommerce\Settings\CheckoutModeSetting;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * RateRowRenderer.
 *
 * Active only when mode === optimized. Hooks `woocommerce_after_shipping_rate`
 * (fired by templates/cart/cart-shipping.php) to inject visual extras into
 * each shipping rate row: carrier icon, carrier name, delivery-type label,
 * estimated days, COD support badge.
 *
 * Icons come from the `/checkout/options` response cached in
 * `WC()->session->shipbg_delivery_options.carrier_icons`. If a theme has
 * overridden cart-shipping.php and dropped the `do_action` call, this
 * action simply never fires — fall back rendering lives in
 * OptimizedSubFormRenderer's "render below the list" path.
 *
 * @since 1.0.0
 */
class RateRowRenderer {

	/**
	 * Register WC hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		\add_action( 'woocommerce_after_shipping_rate', array( $this, 'render' ), 10, 2 );
	}

	/**
	 * Inject icon + carrier name + ETA + COD badge after the rate label.
	 *
	 * @param  \WC_Shipping_Rate $method  Rate.
	 * @param  int               $index   Package index.
	 * @return void
	 */
	public function render( $method, $index ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! CheckoutModeSetting::is_optimized() ) {
			return;
		}

		if ( ! is_object( $method ) || ! method_exists( $method, 'get_id' ) ) {
			return;
		}

		$rate_id = (string) $method->get_id();
		$rate_id = (string) preg_replace( '/:\d+$/', '', $rate_id );

		if ( 0 !== strpos( $rate_id, 'shipbg_' ) ) {
			return;
		}

		$carrier       = '';
		$delivery_type = '';
		$service_code  = '';
		$estimated     = 0;
		$supports_cod  = false;

		if ( method_exists( $method, 'get_meta_data' ) ) {
			$meta = (array) $method->get_meta_data();
			if ( isset( $meta['_shipbg_carrier'] ) ) {
				$carrier = (string) $meta['_shipbg_carrier'];
			}
			if ( isset( $meta['_shipbg_delivery_type'] ) ) {
				$delivery_type = (string) $meta['_shipbg_delivery_type'];
			}
			if ( isset( $meta['_shipbg_service_code'] ) ) {
				$service_code = (string) $meta['_shipbg_service_code'];
			}
			if ( isset( $meta['estimated_days'] ) ) {
				$estimated = (int) $meta['estimated_days'];
			}
		}

		if ( '' === $carrier || '' === $delivery_type ) {
			// Fall back to rate-id parsing when meta is missing.
			$parts         = explode( '_', $rate_id );
			$carrier       = isset( $parts[1] ) ? (string) $parts[1] : '';
			$delivery_type = isset( $parts[2] ) ? (string) $parts[2] : '';
		}

		if ( '' === $carrier ) {
			return;
		}

		$icon_url = $this->resolve_icon_url( $carrier );

		echo '<div class="shipbg-rate-extras" data-carrier="' . \esc_attr( $carrier ) . '" data-delivery-type="' . \esc_attr( $delivery_type ) . '">';

		if ( '' !== $icon_url ) {
			echo '<img class="shipbg-rate-extras__icon" src="' . \esc_url( $icon_url ) . '" alt="' . \esc_attr( $carrier ) . '" />';
		}

		echo '<span class="shipbg-rate-extras__carrier">' . \esc_html( \ucfirst( $carrier ) ) . '</span>';

		if ( '' !== $delivery_type ) {
			echo '<span class="shipbg-rate-extras__delivery-type">' . \esc_html( $this->humanize_delivery_type( $delivery_type ) ) . '</span>';
		}

		if ( $estimated > 0 ) {
			$days_text = \sprintf(
				/* translators: %d: number of days */
				\_n( '%d day', '%d days', $estimated, 'shipbg-for-woocommerce' ),
				$estimated
			);
			echo '<span class="shipbg-rate-extras__eta">' . \esc_html( $days_text ) . '</span>';
		}

		if ( $supports_cod ) {
			echo '<span class="shipbg-rate-extras__badge shipbg-rate-extras__badge--cod">' . \esc_html__( 'COD', 'shipbg-for-woocommerce' ) . '</span>';
		}

		if ( '' !== $service_code ) {
			echo '<meta itemprop="serviceCode" content="' . \esc_attr( $service_code ) . '" />';
		}

		echo '</div>';
	}

	/**
	 * Find an icon URL for the given carrier slug.
	 *
	 * Checks `shipbg_delivery_options.carrier_icons` in the WC session — that
	 * map is populated by `BuildCheckoutOptionsAction::buildCarrierIcons()` on
	 * the backend and persisted into session by
	 * `ShipBGShippingMethod::process_delivery_options()`. When unavailable
	 * (fresh page before first AJAX cycle), returns empty string and the
	 * caller renders without an icon — degraded but functional.
	 *
	 * @param  string $carrier  Carrier slug (lowercase).
	 * @return string
	 */
	private function resolve_icon_url( string $carrier ): string {
		if ( ! function_exists( 'WC' ) || ! is_object( \WC() ) || ! isset( \WC()->session ) ) {
			return '';
		}

		$delivery_options = \WC()->session->get( 'shipbg_delivery_options', null );
		if ( ! is_array( $delivery_options ) || empty( $delivery_options['carrier_icons'] ) || ! is_array( $delivery_options['carrier_icons'] ) ) {
			return '';
		}

		$icons = $delivery_options['carrier_icons'];
		if ( ! isset( $icons[ $carrier ] ) ) {
			return '';
		}

		$icon = (string) $icons[ $carrier ];
		if ( '' === $icon ) {
			return '';
		}

		// Backend returns icons as relative paths like `/static/carriers/speedy.svg`.
		// The browser would resolve those against the WP host (404). Prefix with
		// the backend origin derived from the configured API URL (strip `/api/v1`).
		if ( 0 === strpos( $icon, 'http://' ) || 0 === strpos( $icon, 'https://' ) ) {
			return $icon;
		}

		$api_url = Plugin::get_api_url();
		if ( '' === $api_url ) {
			return '';
		}

		$origin = (string) preg_replace( '#/api/v\d+/?$#', '', $api_url );

		return rtrim( $origin, '/' ) . '/' . ltrim( $icon, '/' );
	}

	/**
	 * Human-readable label for a delivery_type slug.
	 *
	 * @param  string $delivery_type  Raw slug.
	 * @return string
	 */
	private function humanize_delivery_type( string $delivery_type ): string {
		switch ( $delivery_type ) {
			case 'office':
				return \__( 'Office', 'shipbg-for-woocommerce' );
			case 'locker':
				return \__( 'Locker', 'shipbg-for-woocommerce' );
			case 'postbox':
				return \__( 'Post box', 'shipbg-for-woocommerce' );
			case 'door':
			case 'home':
			case 'home_delivery':
				return \__( 'Door delivery', 'shipbg-for-woocommerce' );
			default:
				return \ucfirst( str_replace( '_', ' ', $delivery_type ) );
		}
	}
}
