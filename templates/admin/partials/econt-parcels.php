<?php
/**
 * Econt multi-parcel repeater partial.
 *
 * Injected into the manifest-driven 'parcels' custom field container
 * (data-shipbg-render="econt_parcels") via the
 * `shipbg_render_carrier_field_econt_parcels` action.
 *
 * Parcel rows are built client-side by order-metabox.js with
 * data-shipbg-key="parcels.<i>.<dimension>" inputs.
 *
 * Required variables:
 *   $is_create (bool) Whether the metabox is in the create state.
 *
 * @package ShipBG\WooCommerce\Templates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<p class="form-field shipbg-speedy-parcels-header">
	<label><?php esc_html_e( 'Multi-parcel breakdown', 'shipbg-for-woocommerce' ); ?></label>
	<button type="button" class="button" id="shipbg-econt-add-parcel" <?php echo ! $is_create ? 'disabled' : ''; ?>>
		+ <?php esc_html_e( 'Add parcel', 'shipbg-for-woocommerce' ); ?>
	</button>
	<span class="description"><?php esc_html_e( 'Leave empty for a single parcel using the totals above.', 'shipbg-for-woocommerce' ); ?></span>
</p>
<div id="shipbg-econt-parcels" class="shipbg-speedy-parcels-list">
	<?php foreach ( $econt_parcels as $index => $parcel ) : ?>
		<div class="shipbg-econt-parcel-row" data-parcel-index="<?php echo esc_attr( (string) $index ); ?>">
			<input type="text" inputmode="decimal" autocomplete="off" placeholder="kg" class="short shipbg-parcel-field" value="<?php echo esc_attr( \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $parcel['weight'] ?? '' ) ) ); ?>" data-shipbg-scope="carrier:econt" data-shipbg-key="parcels.<?php echo esc_attr( (string) $index ); ?>.weight">
			<input type="text" inputmode="decimal" autocomplete="off" placeholder="W cm" class="short shipbg-parcel-field" value="<?php echo esc_attr( \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $parcel['width'] ?? '' ) ) ); ?>" data-shipbg-scope="carrier:econt" data-shipbg-key="parcels.<?php echo esc_attr( (string) $index ); ?>.width">
			<input type="text" inputmode="decimal" autocomplete="off" placeholder="L cm" class="short shipbg-parcel-field" value="<?php echo esc_attr( \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $parcel['length'] ?? '' ) ) ); ?>" data-shipbg-scope="carrier:econt" data-shipbg-key="parcels.<?php echo esc_attr( (string) $index ); ?>.length">
			<input type="text" inputmode="decimal" autocomplete="off" placeholder="H cm" class="short shipbg-parcel-field" value="<?php echo esc_attr( \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $parcel['height'] ?? '' ) ) ); ?>" data-shipbg-scope="carrier:econt" data-shipbg-key="parcels.<?php echo esc_attr( (string) $index ); ?>.height">
			<button type="button" class="button-link-delete shipbg-econt-parcel-remove">&times;</button>
		</div>
	<?php endforeach; ?>
</div>
