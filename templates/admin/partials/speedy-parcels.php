<?php
/**
 * Speedy multi-parcel repeater partial.
 *
 * Injected into the manifest-driven 'parcels' custom field container
 * (data-shipbg-render="speedy_parcels") via the
 * `shipbg_render_carrier_field_speedy_parcels` action.
 *
 * The parcel rows themselves are built client-side (order-metabox.js
 * addSpeedyParcelRow) with data-shipbg-key="parcels.<i>.<dim>" inputs; the
 * element IDs (#shipbg-speedy-add-parcel / #shipbg-speedy-parcels) are load-
 * bearing for that JS and must not change.
 *
 * Required variables (provided by OrderMetaBox::register_custom_field_partials()):
 *   $is_create (bool) — whether the metabox is in the create state.
 *
 * @package ShipBG\WooCommerce\Templates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<p class="form-field shipbg-speedy-parcels-header">
	<label><?php esc_html_e( 'Multi-parcel breakdown', 'shipbg-for-woocommerce' ); ?></label>
	<button type="button" class="button" id="shipbg-speedy-add-parcel" <?php echo ! $is_create ? 'disabled' : ''; ?>>
		+ <?php esc_html_e( 'Add parcel', 'shipbg-for-woocommerce' ); ?>
	</button>
	<span class="description"><?php esc_html_e( 'Leave empty for a single parcel using the totals above.', 'shipbg-for-woocommerce' ); ?></span>
</p>
<div id="shipbg-speedy-parcels" class="shipbg-speedy-parcels-list"></div>
