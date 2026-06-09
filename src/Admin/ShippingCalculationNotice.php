<?php
/**
 * ShippingCalculationNotice file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Admin notice recommending the WooCommerce "Hide shipping costs until an
 * address is entered" setting, with a one-click AJAX enable button.
 *
 * Without this setting, WooCommerce calls every registered shipping method
 * (including ShipBG) as soon as the cart loads. The backend then queries
 * carriers against an empty / store-default address and surfaces pickup
 * points that match no real customer location. Enabling the WC option
 * short-circuits calculate_shipping_for_package() until country + postcode
 * are present.
 *
 * Self-resolves the moment the option flips to 'yes' (either via the inline
 * button or directly in WC settings) — no manual dismiss flow needed.
 *
 * @since 1.0.0
 */
class ShippingCalculationNotice {

	const WC_OPTION_KEY = 'woocommerce_shipping_cost_requires_address';
	const AJAX_ACTION   = 'shipbg_enable_shipping_cost_requires_address';
	const NOTICE_ID     = 'shipping_calc';

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'admin_notices', array( $this, 'maybe_show_notice' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_enable' ) );
	}

	/**
	 * Render the recommendation notice if the WC option is off.
	 *
	 * @return void
	 */
	public function maybe_show_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( 'yes' === get_option( self::WC_OPTION_KEY, 'no' ) ) {
			return;
		}

		// Some merchants deliberately keep the WC option off and don't want to
		// be nagged. Honour a persistent dismissal.
		if ( DismissibleNotices::is_dismissed( self::NOTICE_ID ) ) {
			return;
		}

		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=shipping&section=options' );
		$ajax_url     = admin_url( 'admin-ajax.php' );
		$nonce        = wp_create_nonce( self::AJAX_ACTION );

		$script = '(function($){'
			. '$(document).on("click",".shipbg-enable-requires-address-btn",function(e){'
			. 'e.preventDefault();'
			. 'var $btn=$(this);'
			. 'var original=$btn.text();'
			. '$btn.text(' . wp_json_encode( __( 'Enabling…', 'shipbg-for-woocommerce' ) ) . ').prop("disabled",true);'
			. '$.post(' . wp_json_encode( $ajax_url ) . ',{'
			. 'action:' . wp_json_encode( self::AJAX_ACTION ) . ','
			. '_wpnonce:' . wp_json_encode( $nonce )
			. '}).done(function(res){'
			. 'if(res&&res.success){window.location.reload();return;}'
			. '$btn.text(original).prop("disabled",false);'
			. '}).fail(function(){$btn.text(original).prop("disabled",false);});'
			. '});'
			. '}(jQuery));';

		$handle = 'shipbg-shipping-calc-notice';
		wp_register_script( $handle, false, array( 'jquery' ), defined( 'SHIPBG_VERSION' ) ? SHIPBG_VERSION : '1.0.0', true );
		wp_enqueue_script( $handle );
		wp_add_inline_script( $handle, $script );

		?>
		<div class="notice notice-warning" <?php echo wp_kses_post( DismissibleNotices::container_attrs( self::NOTICE_ID ) ); ?>>
			<p>
				<strong><?php esc_html_e( 'ShipBG: Shipping rates may show a wrong default location at checkout', 'shipbg-for-woocommerce' ); ?></strong>
			</p>
			<p>
				<?php esc_html_e( 'WooCommerce calculates shipping as soon as the cart loads — even before the customer has entered an address. ShipBG then queries carriers (Econt, Speedy…) against your store\'s default location, so customers may briefly see a pickup office in the wrong city.', 'shipbg-for-woocommerce' ); ?>
			</p>
			<p>
				<?php esc_html_e( 'Recommended: enable "Hide shipping costs until an address is entered" in WooCommerce → Settings → Shipping → Shipping options.', 'shipbg-for-woocommerce' ); ?>
			</p>
			<p>
				<button type="button" class="button button-primary shipbg-enable-requires-address-btn">
					<?php esc_html_e( 'Enable for me', 'shipbg-for-woocommerce' ); ?>
				</button>
				<a href="<?php echo esc_url( $settings_url ); ?>" class="button button-secondary">
					<?php esc_html_e( 'Or open shipping options', 'shipbg-for-woocommerce' ); ?>
				</a>
				<?php echo wp_kses_post( DismissibleNotices::dismiss_button() ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Affects Classic Checkout only — Blocks Checkout always calculates on load.', 'shipbg-for-woocommerce' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * AJAX handler — flips the WC option to 'yes'.
	 *
	 * @return void
	 */
	public function ajax_enable(): void {
		check_ajax_referer( self::AJAX_ACTION );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'shipbg-for-woocommerce' ) ), 403 );
		}

		update_option( self::WC_OPTION_KEY, 'yes' );

		wp_send_json_success();
	}
}
