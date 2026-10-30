<?php
/**
 * Shared checkout appearance controls for General settings and the setup wizard.
 *
 * @package ShipBG\WooCommerce
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders and loads the checkout appearance component on both admin surfaces.
 */
final class CheckoutExperience {

	/**
	 * Enqueue the checkout view cards on either surface.
	 *
	 * @return void
	 */
	public static function enqueue_assets(): void {
		wp_enqueue_style(
			'shipbg-checkout-experience',
			SHIPBG_PLUGIN_URL . 'assets/css/admin/checkout-experience.css',
			array( 'woocommerce_admin_styles' ),
			(string) filemtime( SHIPBG_PLUGIN_DIR . 'assets/css/admin/checkout-experience.css' )
		);
		self::enqueue_script();
	}

	/**
	 * Enqueue checkout-mode loading and saving for either presentation.
	 *
	 * @return void
	 */
	private static function enqueue_script(): void {
		wp_enqueue_style(
			'shipbg-checkout-recording',
			SHIPBG_PLUGIN_URL . 'assets/css/admin/checkout-recording.css',
			array(),
			(string) filemtime( SHIPBG_PLUGIN_DIR . 'assets/css/admin/checkout-recording.css' )
		);
		wp_enqueue_script(
			'shipbg-checkout-recording',
			SHIPBG_PLUGIN_URL . 'assets/js/admin/checkout-recording.js',
			array(),
			(string) filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/admin/checkout-recording.js' ),
			true
		);
		wp_localize_script(
			'shipbg-checkout-recording',
			'shipbgCheckoutRecording',
			array(
				'play'    => __( 'Play', 'shipbg-for-woocommerce' ),
				'replay'  => __( 'Replay', 'shipbg-for-woocommerce' ),
				'loading' => __( 'Loading…', 'shipbg-for-woocommerce' ),
				'error'   => __( 'Could not play this recording. Try again.', 'shipbg-for-woocommerce' ),
			)
		);
		wp_enqueue_script(
			'shipbg-checkout-settings',
			SHIPBG_PLUGIN_URL . 'assets/js/admin/checkout-settings.js',
			array( 'jquery', 'shipbg-rest-client', 'shipbg-checkout-recording' ),
			(string) filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/admin/checkout-settings.js' ),
			true
		);
		wp_localize_script(
			'shipbg-checkout-settings',
			'shipbgCheckoutExperience',
			array(
				'loading' => __( 'Loading…', 'shipbg-for-woocommerce' ),
			)
		);
	}

	/**
	 * Render the checkout view cards.
	 *
	 * @param string $surface 'wizard' or 'settings' (the latter adds the recordings note).
	 * @return void
	 */
	public static function render( string $surface = 'wizard' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The template reads $surface.
		require SHIPBG_PLUGIN_DIR . 'templates/admin/partials/checkout-experience.php';
	}

	/**
	 * Render the same on-demand player inside either surface's card.
	 *
	 * @param string $mode Classic, optimized, or blocks presentation.
	 * @return void
	 */
	public static function render_video( string $mode ): void {
		$recordings = array(
			'classic'   => array(
				array(
					'file' => 'standard',
					'name' => __( 'Standard checkout preview', 'shipbg-for-woocommerce' ),
				),
			),
			'optimized' => array(
				array(
					'file'  => 'optimized-office',
					'name'  => __( 'Office delivery preview', 'shipbg-for-woocommerce' ),
					'label' => __( 'Office', 'shipbg-for-woocommerce' ),
				),
				array(
					'file'  => 'optimized-address',
					'name'  => __( 'Address delivery preview', 'shipbg-for-woocommerce' ),
					'label' => __( 'Address', 'shipbg-for-woocommerce' ),
				),
			),
			'blocks'    => array(
				array(
					'file' => 'blocks',
					'name' => __( 'Blocks checkout preview', 'shipbg-for-woocommerce' ),
				),
			),
		);
		$clips      = $recordings[ $mode ];
		$media_url  = SHIPBG_PLUGIN_URL . 'assets/videos/checkout/';
		require SHIPBG_PLUGIN_DIR . 'templates/admin/partials/checkout-recording.php';
	}
}
