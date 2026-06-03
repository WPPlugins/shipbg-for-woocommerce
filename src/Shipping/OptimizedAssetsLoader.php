<?php
/**
 * OptimizedAssetsLoader file.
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
 * OptimizedAssetsLoader.
 *
 * Enqueues `assets/css/frontend/checkout-optimized.css` and
 * `assets/js/checkout/optimized-classic.js` plus the body class
 * `shipbg-checkout-optimized` ONLY when:
 *   - We are on the WC checkout page (`is_checkout()` and not the order-
 *     received page), and
 *   - The shipbg_checkout_mode option is `optimized`.
 *
 * Classic mode pays zero asset cost. ClassicCheckoutHandler continues to
 * load its own assets independently.
 *
 * @since 1.0.0
 */
class OptimizedAssetsLoader {

	/**
	 * Register WC hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		\add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ), 20 );
		\add_filter( 'body_class', array( $this, 'add_body_class' ) );
	}

	/**
	 * Enqueue optimized-mode CSS + JS on the checkout page.
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		if ( ! $this->is_active() ) {
			return;
		}

		$plugin_dir = \plugin_dir_path( SHIPBG_PLUGIN_FILE );
		$plugin_url = \plugin_dir_url( SHIPBG_PLUGIN_FILE );

		$css_path = $plugin_dir . 'assets/css/frontend/checkout-optimized.css';
		$js_path  = $plugin_dir . 'assets/js/checkout/optimized-classic.js';

		$css_ver = file_exists( $css_path ) ? (string) filemtime( $css_path ) : SHIPBG_VERSION;
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : SHIPBG_VERSION;

		\wp_enqueue_style(
			'shipbg-checkout-optimized',
			$plugin_url . 'assets/css/frontend/checkout-optimized.css',
			array(),
			$css_ver
		);

		\wp_enqueue_script(
			'shipbg-checkout-optimized',
			$plugin_url . 'assets/js/checkout/optimized-classic.js',
			array( 'jquery', 'wc-checkout' ),
			$js_ver,
			true
		);
	}

	/**
	 * Add the body class so scoped CSS engages.
	 *
	 * @param  array<int, string> $classes  Body classes.
	 * @return array<int, string>
	 */
	public function add_body_class( $classes ): array {
		$classes = is_array( $classes ) ? $classes : array();

		if ( $this->is_active() ) {
			$classes[] = 'shipbg-checkout-optimized';
		}

		return $classes;
	}

	/**
	 * Whether optimized assets should load for the current request.
	 *
	 * @return bool
	 */
	private function is_active(): bool {
		if ( ! function_exists( 'is_checkout' ) ) {
			return false;
		}
		if ( ! \is_checkout() || \is_order_received_page() ) {
			return false;
		}
		return CheckoutModeSetting::is_optimized();
	}
}
