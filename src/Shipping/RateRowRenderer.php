<?php
/**
 * RateRowRenderer file.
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
 * RateRowRenderer.
 *
 * Active only when mode === optimized. Hooks `woocommerce_after_shipping_rate`
 * (fired by templates/cart/cart-shipping.php) to inject visual extras into
 * each ShipBG shipping rate row: the matching packaged carrier icon and a
 * native-text badge for free delivery.
 *
 * If a theme has overridden cart-shipping.php and dropped the `do_action`
 * call, this action simply never fires and the native WooCommerce rate label
 * remains fully usable.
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
	 * Inject packaged carrier artwork after the native rate label.
	 *
	 * @param  \WC_Shipping_Rate $method  Rate.
	 * @param  int               $index   Package index.
	 * @return void
	 */
	public function render( $method, $index ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! CheckoutModeSetting::is_optimized() || BlockCheckoutContext::is_block_request() ) {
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
		}

		if ( '' === $carrier || '' === $delivery_type ) {
			return;
		}

		$icon_url = $this->resolve_icon_url( $carrier );

		echo '<div class="shipbg-rate-extras" data-carrier="' . \esc_attr( $carrier ) . '" data-delivery-type="' . \esc_attr( $delivery_type ) . '">';

		if ( '' !== $icon_url ) {
			echo '<img class="shipbg-rate-extras__icon" data-testid="shipbg-carrier-icon" src="' . \esc_url( $icon_url ) . '" alt="" />';
		}

		if ( '' !== $service_code ) {
			echo '<meta itemprop="serviceCode" content="' . \esc_attr( $service_code ) . '" />';
		}

		echo '</div>';
	}

	/**
	 * Find an icon URL for the given carrier slug.
	 *
	 * Uses the same packaged carrier artwork as Classic and Blocks checkout.
	 * Missing artwork leaves the native rate label untouched; it is never
	 * replaced with a generic carrier icon.
	 *
	 * @param  string $carrier  Carrier slug (lowercase).
	 * @return string
	 */
	private function resolve_icon_url( string $carrier ): string {
		if ( ! defined( 'SHIPBG_PLUGIN_FILE' ) ) {
			return '';
		}

		$path = 'assets/images/carriers/' . \sanitize_key( $carrier ) . '.png';
		if ( ! file_exists( \plugin_dir_path( SHIPBG_PLUGIN_FILE ) . $path ) ) {
			return '';
		}

		return \plugin_dir_url( SHIPBG_PLUGIN_FILE ) . $path;
	}
}
