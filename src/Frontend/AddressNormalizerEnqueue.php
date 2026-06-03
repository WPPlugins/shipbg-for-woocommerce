<?php
/**
 * AddressNormalizerEnqueue file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Frontend;

defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\Services\AddressNormalizationService;

/**
 * Enqueues the classic-checkout address normalization JS + i18n payload
 * when (a) the customer is on a checkout-like page AND (b) the merchant
 * has explicitly enabled the "Did you mean?" toggle in plugin settings.
 *
 * Blocks-based checkout integration is deliberately out of scope for the
 * current slice; see task 07-ai-address-normalization.md for follow-up.
 *
 * @since 1.0.0
 */
final class AddressNormalizerEnqueue {

	const HANDLE = 'shipbg-address-normalize';

	/**
	 * Register WP hooks.
	 */
	public function init(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Enqueue script + localize REST settings when conditions are met.
	 */
	public function enqueue_assets(): void {
		if ( ! AddressNormalizationService::is_checkout_enabled() ) {
			return;
		}

		// Only on checkout-style pages; cart/account/etc. don't render billing fields.
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}

		$plugin_url = trailingslashit( plugins_url( '/', SHIPBG_PLUGIN_FILE ) );
		$version    = defined( 'SHIPBG_VERSION' ) ? SHIPBG_VERSION : '1.0.0';

		wp_enqueue_style(
			self::HANDLE,
			$plugin_url . 'assets/css/frontend/address-normalize.css',
			array(),
			$version
		);

		wp_enqueue_script(
			self::HANDLE,
			$plugin_url . 'assets/js/checkout/address-normalize.js',
			array( 'jquery' ),
			$version,
			true
		);

		wp_localize_script(
			self::HANDLE,
			'shipbgAddressNormalize',
			array(
				'endpoint'  => esc_url_raw( rest_url( 'shipbg/v1/address/normalize' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'threshold' => 0.85,
				'i18n'      => array(
					'did_you_mean'  => esc_html__( 'Did you mean?', 'shipbg-for-woocommerce' ),
					'accept'        => esc_html__( 'Use this address', 'shipbg-for-woocommerce' ),
					'reject'        => esc_html__( 'Keep what I typed', 'shipbg-for-woocommerce' ),
					/* translators: %s = AI provider name (e.g. claude, openai, gemini, cloudflare). */
					'provider_note' => esc_html__( 'Suggested by AI normalization (%s).', 'shipbg-for-woocommerce' ),
				),
			)
		);
	}
}
