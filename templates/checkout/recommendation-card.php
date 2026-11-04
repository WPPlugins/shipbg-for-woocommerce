<?php
/**
 * ShipBG recommendation card — classic checkout.
 *
 * Renders a single clickable delivery option. The click handler in
 * classic-checkout.js reads `data-id` and calls SelectionController.select(id),
 * which updates hidden inputs and triggers update_checkout.
 *
 * Override by copying to `yourtheme/shipbg-for-woocommerce/checkout/recommendation-card.php`.
 *
 * @package ShipBG
 *
 * @var array<string,mixed> $option         Delivery option payload.
 * @var bool                $is_selected    Whether this option is the current selection.
 * @var array<string,string>$labels         Localized UI strings.
 * @var array<string,string>$carrier_icons  Map of carrier slug → icon URL.
 * @var array<string,mixed> $currency       Currency format settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$shipbg_option_id = isset( $option['id'] ) ? (string) $option['id'] : '';
$shipbg_carrier   = isset( $option['carrier'] ) ? (string) $option['carrier'] : '';
$shipbg_icon_src  = isset( $carrier_icons[ $shipbg_carrier ] ) ? $carrier_icons[ $shipbg_carrier ] : '';

$shipbg_carrier_label = \ShipBG\WooCommerce\Services\CarrierService::display_name( $shipbg_carrier );

// `_shipbg_name` is the backend's checkout name of a carrier service (set by
// ClassicCheckoutHandler::build_recommendations from contract 2026-10-28 on).
if ( ! empty( $option['_shipbg_name'] ) ) {
	$shipbg_location_name = (string) $option['_shipbg_name'];
} elseif ( ! empty( $option['location_name'] ) ) {
	$shipbg_location_name = (string) $option['location_name'];
} else {
	$shipbg_location_name = $shipbg_carrier_label;
}

// A card without a price is not shown: it would read as free shipping.
if ( ! isset( $option['price']['amount'] ) || ! is_numeric( $option['price']['amount'] ) ) {
	return;
}

// The classic checkout puts on each option the price its rate shows (with or
// without VAT, per the cart's tax display). An option without one shows none.
$shipbg_price_formatted = isset( $option['_shipbg_display_price'] )
	? wc_price( (float) $option['_shipbg_display_price'] )
	: '';

$shipbg_card_classes = array( 'shipbg-recommendation' );
if ( $is_selected ) {
	$shipbg_card_classes[] = 'shipbg-recommendation--selected';
}

// Recommendation tag: read from the backend's `tag` field (set by
// ClassicCheckoutHandler::build_recommendations into `_shipbg_tag`).
// One of: 'closest' | 'cheapest' | 'fastest' | 'recommended' | 'selected'.
$shipbg_tag_key   = '';
$shipbg_tag_label = '';
if ( ! empty( $option['_shipbg_tag'] ) ) {
	$shipbg_tag_key   = (string) $option['_shipbg_tag'];
	$shipbg_tag_label = isset( $labels[ 'tag_' . $shipbg_tag_key ] ) ? (string) $labels[ 'tag_' . $shipbg_tag_key ] : '';
}
$shipbg_tag_class = '' !== $shipbg_tag_key ? 'shipbg-recommendation__tag--' . $shipbg_tag_key : '';

$shipbg_distance = isset( $option['distance_formatted'] ) ? (string) $option['distance_formatted'] : '';
?>
<div
	class="<?php echo esc_attr( implode( ' ', $shipbg_card_classes ) ); ?>"
	data-id="<?php echo esc_attr( $shipbg_option_id ); ?>"
	data-testid="shipbg-recommendation"
	data-tag="<?php echo esc_attr( $shipbg_tag_key ); ?>"
	data-carrier="<?php echo esc_attr( $shipbg_carrier ); ?>"
	role="button"
	tabindex="0"
	aria-pressed="<?php echo $is_selected ? 'true' : 'false'; ?>">
	<div class="shipbg-recommendation__header">
		<span class="shipbg-recommendation__name">
			<?php if ( $is_selected ) : ?>
				<span class="shipbg-recommendation__check" aria-hidden="true">&#10003;</span>
			<?php endif; ?>
			<?php echo esc_html( $shipbg_location_name ); ?>
		</span>
		<?php if ( '' !== $shipbg_price_formatted ) : ?>
			<span class="shipbg-recommendation__price"><?php echo wp_kses_post( $shipbg_price_formatted ); ?></span>
		<?php endif; ?>
	</div>
	<div class="shipbg-recommendation__details">
		<?php if ( '' !== $shipbg_distance ) : ?>
			<span class="shipbg-recommendation__distance">&#128205; <?php echo esc_html( $shipbg_distance ); ?></span>
		<?php endif; ?>
		<span class="shipbg-recommendation__carrier-line">
			<?php if ( '' !== $shipbg_icon_src ) : ?>
				<img src="<?php echo esc_url( $shipbg_icon_src ); ?>" alt="" width="16" height="16" class="shipbg-recommendation__carrier-icon" />
			<?php endif; ?>
			<?php echo esc_html( $shipbg_carrier_label ); ?>
		</span>
		<?php if ( '' !== $shipbg_tag_label ) : ?>
			<span class="shipbg-recommendation__tag <?php echo esc_attr( $shipbg_tag_class ); ?>"><?php echo esc_html( $shipbg_tag_label ); ?></span>
		<?php endif; ?>
	</div>
</div>
