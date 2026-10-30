<?php
/**
 * Checkout view cards shared by General settings and the setup wizard.
 *
 * All three views are always shown. Which ones apply depends on the store's checkout page, which the
 * component learns from the REST state and marks on its root (`is-classic-store` / `is-blocks-store`).
 *
 * @var string $surface 'settings' or 'wizard'.
 * @package ShipBG\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

$checkout_edit_url = get_edit_post_link( wc_get_page_id( 'checkout' ), 'raw' );
$not_active        = __( 'Not active on your store', 'shipbg-for-woocommerce' );
$choices           = array(
	'classic'   => array(
		'title'  => __( 'Standard view', 'shipbg-for-woocommerce' ),
		'desc'   => __( 'The customer enters their address first. Then WooCommerce shows the delivery options and prices for that address.', 'shipbg-for-woocommerce' ),
		'states' => array(
			'blocks' => array( $not_active, __( 'These work only with the classic checkout. Your checkout page uses the Checkout block.', 'shipbg-for-woocommerce' ), true ),
		),
	),
	'optimized' => array(
		'title'  => __( 'Optimized view', 'shipbg-for-woocommerce' ),
		'desc'   => __( 'The customer chooses how to receive the order before typing an address. For delivery to an address, they enter the address. For an office or locker, they only pick it from the list or the map.', 'shipbg-for-woocommerce' ),
		'states' => array(
			'blocks' => array( $not_active, __( 'These work only with the classic checkout. Your checkout page uses the Checkout block.', 'shipbg-for-woocommerce' ), true ),
		),
	),
	'blocks'    => array(
		'title'  => __( 'WooCommerce block checkout', 'shipbg-for-woocommerce' ),
		'desc'   => __( 'Customers choose delivery and an office inside the WooCommerce Checkout block.', 'shipbg-for-woocommerce' ),
		'states' => array(
			'classic' => array( $not_active, __( 'Your checkout page uses the classic checkout.', 'shipbg-for-woocommerce' ), true ),
			'blocks'  => array( __( 'Active on your store', 'shipbg-for-woocommerce' ), '', false ),
		),
	),
);
?>
<div id="shipbg-checkout-experience" class="shipbg-checkout-experience<?php echo 'settings' === $surface ? ' shipbg-settings-appearance' : ''; ?>">
	<fieldset id="shipbg-checkout-choices" class="shipbg-checkout-choices" hidden>
		<legend class="screen-reader-text"><?php esc_html_e( 'Checkout page appearance', 'shipbg-for-woocommerce' ); ?></legend>
		<div class="shipbg-checkout-grid">
			<?php foreach ( $choices as $checkout_mode => $choice ) { ?>
				<div class="card shipbg-checkout-card" data-mode="<?php echo esc_attr( $checkout_mode ); ?>">
					<?php if ( 'blocks' !== $checkout_mode ) { ?>
					<label class="shipbg-checkout-card-label">
						<span class="shipbg-checkout-card-heading">
							<input type="radio" class="shipbg-checkout-choice" name="shipbg-checkout-mode" value="<?php echo esc_attr( $checkout_mode ); ?>" data-mode="<?php echo esc_attr( $checkout_mode ); ?>" aria-labelledby="shipbg-checkout-label-<?php echo esc_attr( $checkout_mode ); ?>" aria-describedby="shipbg-checkout-desc-<?php echo esc_attr( $checkout_mode ); ?> shipbg-checkout-state-<?php echo esc_attr( $checkout_mode ); ?>">
							<span class="spinner shipbg-save-spinner" aria-hidden="true"></span>
							<strong id="shipbg-checkout-label-<?php echo esc_attr( $checkout_mode ); ?>"><?php echo esc_html( $choice['title'] ); ?></strong>
						</span>
						<span id="shipbg-checkout-desc-<?php echo esc_attr( $checkout_mode ); ?>" class="description"><?php echo esc_html( $choice['desc'] ); ?></span>
					</label>
					<?php } else { ?>
					<div class="shipbg-checkout-card-label">
						<span class="shipbg-checkout-card-heading"><strong><?php echo esc_html( $choice['title'] ); ?></strong></span>
						<span class="description"><?php echo esc_html( $choice['desc'] ); ?></span>
					</div>
					<?php } ?>
					<div id="shipbg-checkout-state-<?php echo esc_attr( $checkout_mode ); ?>" class="shipbg-checkout-card-state">
						<?php foreach ( $choice['states'] as $store => $state ) { ?>
							<p class="shipbg-checkout-state" data-store="<?php echo esc_attr( $store ); ?>">
								<span class="shipbg-checkout-badge<?php echo $state[2] ? '' : ' is-active'; ?>"><?php echo esc_html( $state[0] ); ?></span>
								<?php if ( '' !== $state[1] ) { ?>
									<span class="shipbg-checkout-state-text"><?php echo esc_html( $state[1] ); ?></span>
								<?php } ?>
								<?php if ( $state[2] && $checkout_edit_url ) { ?>
									<a href="<?php echo esc_url( $checkout_edit_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the checkout page', 'shipbg-for-woocommerce' ); ?></a>
								<?php } ?>
							</p>
						<?php } ?>
					</div>
					<?php \ShipBG\WooCommerce\Admin\CheckoutExperience::render_video( $checkout_mode ); ?>
				</div>
			<?php } ?>
		</div>
		<?php if ( 'settings' === $surface ) { ?>
		<p class="description shipbg-checkout-note">
			<?php
			$support_phrase = __( 'contact our support', 'shipbg-for-woocommerce' );
			echo wp_kses_post(
				str_replace(
					esc_html( $support_phrase ),
					'<a href="https://shipbg.com/contacts" target="_blank" rel="noopener">' . esc_html( $support_phrase ) . '</a>',
					esc_html__( "Recordings use the Storefront theme. Your checkout may look different with your theme. If something doesn't work with your theme, contact our support and we'll add compatibility for free.", 'shipbg-for-woocommerce' )
				)
			);
			?>
		</p>
		<?php } ?>
	</fieldset>
	<p id="shipbg-checkout-status" class="description" role="status"></p>
	<div id="shipbg-checkout-error" class="<?php echo 'settings' === $surface ? 'notice notice-error inline' : 'shipbg-checkout-error'; ?>" role="alert" hidden></div>
</div>
