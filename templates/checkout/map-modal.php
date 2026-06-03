<?php
/**
 * ShipBG map modal — classic checkout.
 *
 * Printed once in the page footer (outside the review-order fragment) so
 * Leaflet state is never destroyed on update_checkout. The modal is hidden
 * by default and shown by classic-checkout.js when the "Browse on map"
 * button is clicked.
 *
 * Override by copying to `yourtheme/shipbg-for-woocommerce/checkout/map-modal.php`.
 *
 * @package ShipBG
 *
 * @var array<string,string> $labels  Localized UI strings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div
	id="shipbg-map-modal"
	class="shipbg-map-modal"
	style="display:none"
	role="dialog"
	aria-modal="true"
	aria-labelledby="shipbg-map-modal-title"
	data-testid="shipbg-map-modal">
	<div class="shipbg-map-overlay"></div>
	<div class="shipbg-map-container">
		<div class="shipbg-map-header">
			<div class="shipbg-map-header-top">
				<h3 id="shipbg-map-modal-title"><?php echo esc_html( $labels['select_point'] ); ?></h3>
				<button
					type="button"
					class="shipbg-map-close"
					aria-label="<?php echo esc_attr( $labels['close'] ); ?>">
					&times;
				</button>
			</div>
			<div class="shipbg-map-smart-search">
				<span class="shipbg-smart-search-icon" aria-hidden="true">&#128269;</span>
				<input
					type="text"
					class="shipbg-smart-search-input"
					placeholder="<?php echo esc_attr( $labels['search_or_address'] ); ?>">
				<button type="button" class="shipbg-map-search-btn button">
					<?php echo esc_html( $labels['search'] ); ?>
				</button>
				<div class="shipbg-smart-search-results"></div>
			</div>
		</div>
		<div class="shipbg-map-toggle">
			<button type="button" class="shipbg-toggle-list active" data-view="list">
				<span aria-hidden="true">&#128203;</span> <?php echo esc_html( $labels['list'] ); ?>
			</button>
			<button type="button" class="shipbg-toggle-map" data-view="map">
				<span aria-hidden="true">&#128506;&#65039;</span> <?php echo esc_html( $labels['map'] ); ?>
			</button>
		</div>
		<div class="shipbg-map-body">
			<div class="shipbg-map-sidebar">
				<div
					class="shipbg-map-fallback-hint"
					data-testid="shipbg-map-fallback-hint"
					hidden></div>
				<div class="shipbg-map-points-list"></div>
			</div>
			<div class="shipbg-map-canvas" id="shipbg-leaflet-map"></div>
		</div>
	</div>
</div>
