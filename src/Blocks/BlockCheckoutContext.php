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
	 * Set from ShipBGBlocksIntegration::initialize(), which WooCommerce Blocks
	 * calls ONLY while the checkout block renders. This is the reliable signal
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

		if ( \function_exists( 'WC' ) ) {
			$wc = \call_user_func( 'WC' );
			if ( \is_object( $wc ) && \method_exists( $wc, 'is_store_api_request' ) && (bool) $wc->is_store_api_request() ) {
				return true;
			}
		}

		$utils = '\\Automattic\\WooCommerce\\Blocks\\Utils\\CartCheckoutUtils';
		if ( \class_exists( $utils ) && \method_exists( $utils, 'is_checkout_block_default' ) && (bool) $utils::is_checkout_block_default() ) {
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
}
