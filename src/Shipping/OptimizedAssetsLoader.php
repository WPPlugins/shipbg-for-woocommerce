<?php
/**
 * OptimizedAssetsLoader file.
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
 * OptimizedAssetsLoader.
 *
 * Enqueues `assets/css/frontend/checkout-optimized.css` and
 * `assets/js/checkout/optimized-classic.js` plus the body class
 * `shipbg-checkout-optimized` ONLY when:
 *   - We are on the WC checkout page (`is_checkout()` and not the order-
 *     received page), and
 *   - The shipbg_checkout_mode option is `optimized`.
 *
 * Classic mode pays zero optimized-asset cost. ClassicCheckoutHandler owns
 * the separate map/geocoding bundle and skips it whenever this mode is active.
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
			array( 'select2' ),
			$css_ver
		);

		ClassicCheckoutHandler::register_extend_script();

		\wp_enqueue_script(
			'shipbg-checkout-optimized',
			$plugin_url . 'assets/js/checkout/optimized-classic.js',
			array( 'jquery', 'wc-checkout', 'selectWoo', 'shipbg-extend', 'shipbg-pickup-locality' ),
			$js_ver,
			true
		);

		/**
		 * Filters additive checkout-presentation compatibility adapters.
		 *
		 * @param array<int, array<string, mixed>> $adapters Adapter selector configurations.
		 *
		 * @since 1.8.3
		 */
		$compatibility_adapters = \apply_filters( 'shipbg_enhanced_checkout_compatibility_adapters', array() );
		$compatibility_adapters = is_array( $compatibility_adapters ) ? array_values( $compatibility_adapters ) : array();

		\wp_localize_script(
			'shipbg-checkout-optimized',
			'shipbg_checkout_params',
			array(
				'pickup_points_url'      => \get_rest_url( null, 'shipbg/v1/pickup-points' ),
				'rest_nonce'             => \wp_create_nonce( 'wp_rest' ),
				'compatibility_adapters' => $compatibility_adapters,
				'labels'                 => array(
					'searching'      => \__( 'Searching…', 'shipbg-for-woocommerce' ),
					'no_results'     => \__( 'No pickup points found.', 'shipbg-for-woocommerce' ),
					'search_point'   => \__( 'Search for a pickup point', 'shipbg-for-woocommerce' ),
					'updating_rates' => \__( 'Updating delivery prices…', 'shipbg-for-woocommerce' ),
				),
			)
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
			$classes[] = 'shipbg-checkout-enhanced';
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

		return CheckoutModeSetting::is_optimized() && ! BlockCheckoutContext::is_block_request();
	}
}
