<?php
/**
 * ShipBG pickup search — classic checkout.
 *
 * Renders the master-branch design: an inline autocomplete input with an
 * absolute-positioned "Browse on map" button and a dropdown results panel
 * underneath. Results are filtered client-side against the current
 * `pickup_options` array, so every visible row maps to a priced delivery
 * option and SelectionController.select(id) resolves it directly.
 *
 * Override by copying to `yourtheme/shipbg-for-woocommerce/checkout/pickup-search.php`.
 *
 * @package ShipBG
 *
 * @var array<string,string> $labels  Localized UI strings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="shipbg-pickup-search" data-testid="shipbg-pickup-search">
	<input
		type="text"
		class="shipbg-pickup-autocomplete"
		placeholder="<?php echo esc_attr( $labels['search_placeholder'] ); ?>"
		autocomplete="off"
		spellcheck="false" />
	<button
		type="button"
		class="shipbg-browse-map-btn"
		data-testid="shipbg-browse-map-btn">
		<span aria-hidden="true">&#128506;&#65039;</span>
		<?php echo esc_html( $labels['browse_map'] ); ?>
	</button>
	<div class="shipbg-pickup-search-results" role="listbox"></div>
</div>
