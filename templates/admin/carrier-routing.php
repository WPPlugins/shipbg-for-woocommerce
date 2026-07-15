<?php
/**
 * Carrier Routing Admin Page Template
 *
 * Renders the ShipBG Carrier Routing management page with sortable
 * carrier lists per delivery type and enable/disable toggles.
 *
 * @package ShipBG\WooCommerce\Templates
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap" id="shipbg-carrier-routing-wrap">
	<h1><?php esc_html_e( 'Carrier Routing', 'shipbg-for-woocommerce' ); ?></h1>
	<p class="description"><?php esc_html_e( 'Configure which carriers are available for each delivery type. Drag to reorder priority within each type.', 'shipbg-for-woocommerce' ); ?></p>

	<div id="shipbg-routing-notices"></div>

	<div id="shipbg-carrier-routing-app">
		<p><?php esc_html_e( 'Loading…', 'shipbg-for-woocommerce' ); ?></p>
	</div>

	<p class="submit" id="shipbg-routing-save-bar">
		<button type="button" id="shipbg-routing-save" class="button button-primary" disabled>
			<?php esc_html_e( 'Save', 'shipbg-for-woocommerce' ); ?>
		</button>
		<span id="shipbg-routing-status" style="margin-left:10px;font-style:italic;color:#646970;"></span>
	</p>
</div>
