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

$shipbg_price       = isset( $option['price'] ) && is_array( $option['price'] ) ? $option['price'] : array();
$shipbg_price_cents = isset( $shipbg_price['amount'] ) ? (int) $shipbg_price['amount'] : 0;
$shipbg_price_value = $shipbg_price_cents / 100;

$shipbg_wc   = function_exists( 'WC' ) ? WC() : null;
$shipbg_cart = is_object( $shipbg_wc ) && isset( $shipbg_wc->cart ) ? $shipbg_wc->cart : null;
if (
	function_exists( 'wc_tax_enabled' )
	&& wc_tax_enabled()
	&& is_object( $shipbg_cart )
	&& method_exists( $shipbg_cart, 'display_prices_including_tax' )
	&& $shipbg_cart->display_prices_including_tax()
	&& class_exists( 'WC_Tax' )
) {
	$shipbg_price_value += array_sum( \WC_Tax::calc_shipping_tax( $shipbg_price_value, \WC_Tax::get_shipping_tax_rates() ) );
}

// Format the price using WC helpers so it picks up the site's currency format.
$shipbg_price_formatted = wc_price( $shipbg_price_value );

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
		<span class="shipbg-recommendation__price"><?php echo wp_kses_post( $shipbg_price_formatted ); ?></span>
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
