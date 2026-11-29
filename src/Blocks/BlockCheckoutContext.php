<?php
/**
 * BlockCheckoutContext file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Detects whether the current request is serving the block (Gutenberg) checkout.
 *
 * Single source of truth shared by the rate emitter (which delivery-type-filtered
 * per-carrier shape to emit) and the shipping-package hash discriminator (which
 * keeps block-context rates in a separate WooCommerce rate cache from classic).
 * Without the separate cache, classic and block produce the same package hash and
 * whichever surface computes first leaks its rate shape to the other.
 */
class BlockCheckoutContext {

	/**
	 * Request-scoped flag: the checkout block is being rendered this request.
	 *
	 * Set from ShipBGBlocksExtend::maybe_mark_block_render() on `template_redirect`,
	 * when the queried page contains the checkout block. This is the reliable signal
	 * for the initial page render — get_post()/has_block() are unstable inside
	 * the cart-preload's internal REST dispatch, but this flag is set earlier in
	 * the same request (during block render) and stays set through the preload.
	 *
	 * @var bool
	 */
	private static $is_block_render = false;

	/**
	 * Mark that the checkout block is rendering on this request.
	 */
	public static function mark_block_render(): void {
		self::$is_block_render = true;
	}

	/**
	 * True when this request is a full page load of the checkout block.
	 *
	 * Never a Store API request, never the order-received page. The block comes
	 * from the rendered page's content, or from the saved template / Checkout
	 * page of the store's Checkout (see {@see self::checkout_block_is_default()}).
	 */
	public static function is_block_checkout_page_load(): bool {
		if ( self::is_store_api_request() || ( \function_exists( 'is_order_received_page' ) && \is_order_received_page() ) ) {
			return false;
		}

		if ( self::$is_block_render ) {
			return true;
		}

		return \function_exists( 'is_checkout' ) && \is_checkout() && self::checkout_block_is_default();
	}

	/**
	 * True when rate calc is being performed for the block checkout.
	 *
	 * Three signals, any of which means "the block checkout is the surface":
	 *
	 *  1. A WooCommerce Store API request — every block extensionCartUpdate /
	 *     cart fetch (the re-quote path).
	 *  2. The store's configured Checkout page IS the checkout block — the
	 *     canonical production case; needed because the initial page render
	 *     preloads the cart in a NON-Store-API context.
	 *  3. The page currently being rendered contains the checkout block — covers
	 *     a checkout block placed on a non-default page.
	 *
	 * Classic-checkout stores match none of these.
	 */
	public static function is_block_request(): bool {
		if ( self::$is_block_render ) {
			return true;
		}

		if ( self::is_store_api_request() ) {
			return true;
		}

		if ( self::checkout_block_is_default() ) {
			return true;
		}

		if ( \function_exists( 'has_block' ) && \function_exists( 'get_post' ) ) {
			$post = \get_post();
			if ( null !== $post && \has_block( 'woocommerce/checkout', $post ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * True when the store's Checkout is the checkout block.
	 *
	 * What WooCommerce's CartCheckoutUtils::is_checkout_block_default() does from 8.8:
	 * on a block theme a saved `checkout` / `page-checkout` template with the block
	 * wins, otherwise the Checkout page's content decides. WooCommerce 8.0-8.7
	 * answered true for a block theme with no saved template without reading the page,
	 * so a classic [woocommerce_checkout] page was taken for the Blocks checkout; that
	 * shortcut is deliberately not copied.
	 */
	private static function checkout_block_is_default(): bool {
		if ( \function_exists( 'wp_is_block_theme' ) && \wp_is_block_theme() ) {
			$saved = new \WP_Query(
				array(
					'post_type'      => 'wp_template',
					'post_status'    => 'publish',
					'post_name__in'  => array( 'checkout', 'page-checkout' ),
					'posts_per_page' => -1,
					'no_found_rows'  => true,
					'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the theme's saved templates, as WooCommerce reads them.
						array(
							'taxonomy' => 'wp_theme',
							'field'    => 'name',
							'terms'    => array( 'woocommerce', 'woocommerce/woocommerce', \get_stylesheet() ),
						),
					),
				)
			);
			foreach ( $saved->posts as $template ) {
				if ( $template instanceof \WP_Post && \has_block( 'woocommerce/checkout', $template->post_content ) ) {
					return true;
				}
			}
		}

		$checkout_page_id = \function_exists( 'wc_get_page_id' ) ? (int) \wc_get_page_id( 'checkout' ) : 0;
		return $checkout_page_id > 0 && \has_block( 'woocommerce/checkout', $checkout_page_id );
	}

	/**
	 * True for a WooCommerce Store API request.
	 *
	 * WC()->is_store_api_request() exists from WooCommerce 8.9; the plugin
	 * supports WooCommerce from 8.0. Without it a Store API re-quote of a checkout
	 * block that is not on the store's Checkout page matched no signal and got the
	 * standard checkout's `shipbg_to_address` / `shipbg_pickup_point` rates. The
	 * request is therefore also read here: the pretty-permalink path WooCommerce
	 * tests, and the `rest_route` query a site with plain permalinks sends, which
	 * WooCommerce's own test does not see.
	 */
	private static function is_store_api_request(): bool {
		if ( \function_exists( 'WC' ) ) {
			$wc = \call_user_func( 'WC' );
			if ( \is_object( $wc ) && \method_exists( $wc, 'is_store_api_request' ) && (bool) $wc->is_store_api_request() ) {
				return true;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only route prefix test.
		$rest_route = isset( $_GET['rest_route'] ) && \is_string( $_GET['rest_route'] ) ? $_GET['rest_route'] : '';
		if ( 0 === \strpos( '/' . \ltrim( $rest_route, '/' ), '/wc/store/' ) ) {
			return true;
		}

		if ( empty( $_SERVER['REQUEST_URI'] ) || ! \function_exists( 'rest_get_url_prefix' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- substring test only, as WooCommerce does.
		return false !== \strpos( (string) $_SERVER['REQUEST_URI'], \trailingslashit( \rest_get_url_prefix() ) . 'wc/store/' );
	}
}
