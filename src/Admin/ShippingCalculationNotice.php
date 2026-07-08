<?php
/**
 * ShippingCalculationNotice file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

use ShipBG\WooCommerce\Services\DefaultCustomerLocation;

defined( 'ABSPATH' ) || exit;

/**
 * Admin notice requiring a deterministic WooCommerce default customer location.
 *
 * WooCommerce calls shipping methods before the customer enters an address.
 * ShipBG uses WooCommerce's default customer location for those initial rate
 * and pickup-point requests, so the setting must resolve to the shop base
 * address rather than "no location".
 *
 * Self-resolves when the setting is fixed. Dismissal hides this advisory
 * notice only; the setup wizard preflight check still reports the real state.
 *
 * @since 1.0.0
 */
class ShippingCalculationNotice {

	const WC_OPTION_KEY = DefaultCustomerLocation::OPTION_KEY;
	const AJAX_ACTION   = 'shipbg_use_shop_base_customer_location';
	const NOTICE_ID     = 'default_customer_location';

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

		if ( DefaultCustomerLocation::is_configured() ) {
			return;
		}

		if ( DismissibleNotices::is_dismissed( self::NOTICE_ID ) ) {
			return;
		}

		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=general' );
		$ajax_url     = admin_url( 'admin-ajax.php' );
		$nonce        = wp_create_nonce( self::AJAX_ACTION );

		$script = '(function($){'
			. '$(document).on("click",".shipbg-use-shop-base-location-btn",function(e){'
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
				<strong><?php esc_html_e( 'ShipBG: Set WooCommerce default customer location', 'shipbg-for-woocommerce' ); ?></strong>
			</p>
			<p>
				<?php esc_html_e( 'ShipBG needs WooCommerce to provide a default customer location before the customer enters an address. Set it to your shop base address so initial pickup options and rates stay selectable.', 'shipbg-for-woocommerce' ); ?>
			</p>
			<p>
				<?php esc_html_e( 'The setup wizard will keep this check incomplete until WooCommerce default customer location uses the shop base address.', 'shipbg-for-woocommerce' ); ?>
			</p>
			<p>
				<button type="button" class="button button-primary shipbg-use-shop-base-location-btn">
					<?php esc_html_e( 'Use shop base address', 'shipbg-for-woocommerce' ); ?>
				</button>
				<a href="<?php echo esc_url( $settings_url ); ?>" class="button button-secondary">
					<?php esc_html_e( 'Open WooCommerce settings', 'shipbg-for-woocommerce' ); ?>
				</a>
				<?php echo wp_kses_post( DismissibleNotices::dismiss_button() ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * AJAX handler — sets WooCommerce default customer location to shop base.
	 *
	 * @return void
	 */
	public function ajax_enable(): void {
		check_ajax_referer( self::AJAX_ACTION );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'shipbg-for-woocommerce' ) ), 403 );
		}

		DefaultCustomerLocation::use_shop_base_address();

		wp_send_json_success(
			array(
				'default_location_configured' => DefaultCustomerLocation::is_configured(),
			)
		);
	}
}
