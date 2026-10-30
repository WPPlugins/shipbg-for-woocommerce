<?php
/**
 * Speedy multi-parcel repeater partial.
 *
 * Injected into the manifest-driven 'parcels' custom field container
 * (data-shipbg-render="speedy_parcels") via the
 * `shipbg_render_carrier_field_speedy_parcels` action.
 *
 * Saved rows ($speedy_parcels, from the saved parcels.<i>.<dim> metabox
 * settings) are re-rendered here; new rows are built client-side
 * (order-metabox.js addSpeedyParcelRow) with the same
 * data-shipbg-key="parcels.<i>.<dim>" inputs. The element IDs (#shipbg-speedy-add-parcel / #shipbg-speedy-parcels) are load-
 * bearing for that JS and must not change.
 *
 * Required variables (provided by OrderMetaBox::register_custom_field_partials()):
 *   $is_create (bool) — whether the metabox is in the create state.
 *   $speedy_parcels (array) — saved rows, index => weight/width/depth/height.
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
<div id="shipbg-speedy-parcels" class="shipbg-speedy-parcels-list">
	<?php foreach ( $speedy_parcels as $index => $parcel ) : ?>
		<div class="shipbg-speedy-parcel-row" data-parcel-index="<?php echo esc_attr( (string) $index ); ?>">
			<input type="text" inputmode="decimal" autocomplete="off" placeholder="kg" class="short shipbg-parcel-field" value="<?php echo esc_attr( \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $parcel['weight'] ?? '' ) ) ); ?>" data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.<?php echo esc_attr( (string) $index ); ?>.weight">
			<input type="text" inputmode="decimal" autocomplete="off" placeholder="W cm" class="short shipbg-parcel-field" value="<?php echo esc_attr( \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $parcel['width'] ?? '' ) ) ); ?>" data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.<?php echo esc_attr( (string) $index ); ?>.width">
			<input type="text" inputmode="decimal" autocomplete="off" placeholder="D cm" class="short shipbg-parcel-field" value="<?php echo esc_attr( \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $parcel['depth'] ?? '' ) ) ); ?>" data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.<?php echo esc_attr( (string) $index ); ?>.depth">
			<input type="text" inputmode="decimal" autocomplete="off" placeholder="H cm" class="short shipbg-parcel-field" value="<?php echo esc_attr( \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $parcel['height'] ?? '' ) ) ); ?>" data-shipbg-scope="carrier:speedy" data-shipbg-key="parcels.<?php echo esc_attr( (string) $index ); ?>.height">
			<button type="button" class="button-link-delete shipbg-speedy-parcel-remove">&times;</button>
		</div>
	<?php endforeach; ?>
</div>
