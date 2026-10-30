<?php
/**
 * ShipBG pickup-point selector — classic checkout.
 *
 * Rendered inside the WooCommerce review-order fragment via
 * `woocommerce_review_order_after_shipping`. Every update_checkout AJAX call
 * re-renders this markup server-side, so the "is selected" highlight and the
 * visible delivery-type toggle always reflect session state without JS rendering.
 *
 * Override this template by copying it to
 * `yourtheme/shipbg-for-woocommerce/checkout/pickup-point-selector.php`.
 *
 * @package ShipBG
 *
 * @var string                            $delivery_type       Effective delivery type: 'address' | 'pickup'.
 * @var array<string,mixed>               $delivery_options    Current delivery options payload.
 * @var string                            $selected_option_id  Currently selected option ID (may be empty).
 * @var bool                              $is_shipbg_chosen    Whether the chosen WC shipping method is a shipbg rate.
 * @var bool                              $has_home            Whether any home_options exist.
 * @var bool                              $has_pickup          Whether any pickup_options exist.
 * @var array<int,array<string,mixed>>    $recommendations     Pre-computed recommendation cards (Closest/Cheapest/Fastest/etc).
 * @var array<string,string>              $labels              Localized UI strings.
 * @var array<string,string>              $carrier_icons       Map of carrier slug → icon URL.
 * @var array<string,mixed>               $currency            Currency format settings.
 * @var array<string,string>              $session             Session values for hidden inputs.
 * @var bool $is_fallback Whether the active delivery options are merchant fallback rates (backend down).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$is_fallback = isset( $is_fallback ) ? (bool) $is_fallback : false;

$shipbg_is_pickup     = 'pickup' === $delivery_type;
$shipbg_row_classes   = array( 'shipbg-delivery-row' );
$shipbg_row_classes[] = $shipbg_is_pickup ? 'shipbg-type-pickup' : 'shipbg-type-address';
if ( $is_shipbg_chosen ) {
	$shipbg_row_classes[] = 'shipbg-active';
}

$shipbg_data_options = wp_json_encode( $delivery_options );
if ( false === $shipbg_data_options ) {
	$shipbg_data_options = '{}';
}

// The first recommendation is the server's authoritative auto-select default:
// "Closest" for pickup mode, "Cheapest" for address mode (see
// ClassicCheckoutHandler::build_recommendations). Exposing its ID lets the JS
// pick the intended default instead of pickup_options[0], which is just
// whatever order the upstream API returned.
$shipbg_default_option_id = '';
if ( ! empty( $recommendations ) && isset( $recommendations[0]['id'] ) ) {
	$shipbg_default_option_id = (string) $recommendations[0]['id'];
}
?>
<tr class="<?php echo esc_attr( implode( ' ', $shipbg_row_classes ) ); ?>">
	<td colspan="2">
		<input type="hidden" name="shipbg_delivery_type" id="shipbg_delivery_type" value="<?php echo esc_attr( $delivery_type ); ?>" />
		<input type="hidden" name="shipbg_pickup_point_id" id="shipbg_pickup_point_id" value="<?php echo esc_attr( $session['shipbg_pickup_point_id'] ); ?>" />
		<?php /* carrier_point_id is the native carrier office ID (e.g. 12345); separate from the prefixed pickup_point_id. */ ?>
		<input type="hidden" name="shipbg_carrier_point_id" id="shipbg_carrier_point_id" value="<?php echo esc_attr( $session['shipbg_carrier_point_id'] ); ?>" />
		<?php if ( ! $is_fallback ) : ?>
			<input type="hidden" name="shipbg_pickup_point_name" id="shipbg_pickup_point_name" value="<?php echo esc_attr( $session['shipbg_pickup_point_name'] ); ?>" />
		<?php endif; ?>
		<input type="hidden" name="shipbg_selected_option_id" id="shipbg_selected_option_id" value="<?php echo esc_attr( $selected_option_id ); ?>" />
		<?php /* Plugin-resolved recipient coordinates; pre-warmed by JS so the backend doesn't block on Photon. */ ?>
		<input type="hidden" name="shipbg_recipient_lat" id="shipbg_recipient_lat" value="<?php echo esc_attr( $session['shipbg_recipient_lat'] ); ?>" />
		<input type="hidden" name="shipbg_recipient_lng" id="shipbg_recipient_lng" value="<?php echo esc_attr( $session['shipbg_recipient_lng'] ); ?>" />

		<div id="shipbg-delivery-container"
			class="shipbg-delivery-container"
			data-delivery-type="<?php echo esc_attr( $delivery_type ); ?>"
			data-selected-id="<?php echo esc_attr( $selected_option_id ); ?>"
			data-default-id="<?php echo esc_attr( $shipbg_default_option_id ); ?>"
			data-options="<?php echo esc_attr( $shipbg_data_options ); ?>">

			<?php /* Delivery type is controlled by the native WooCommerce shipping-method radios (shipbg_to_address vs shipbg_pickup_point); no extra toggle is rendered here. */ ?>

			<?php if ( ! $is_fallback && $shipbg_is_pickup && $has_pickup ) : ?>
				<?php
				wc_get_template(
					'checkout/pickup-search.php',
					array(
						'labels' => $labels,
					),
					'shipbg-for-woocommerce/',
					plugin_dir_path( SHIPBG_PLUGIN_FILE ) . 'templates/'
				);
				?>
			<?php endif; ?>

			<?php if ( ! empty( $recommendations ) ) : ?>
				<div class="shipbg-recommendations" data-testid="shipbg-recommendations">
					<?php foreach ( $recommendations as $shipbg_opt ) : ?>
						<?php
						wc_get_template(
							'checkout/recommendation-card.php',
							array(
								'option'        => $shipbg_opt,
								'is_selected'   => isset( $shipbg_opt['id'] ) && (string) $shipbg_opt['id'] === $selected_option_id,
								'labels'        => $labels,
								'carrier_icons' => $carrier_icons,
								'currency'      => $currency,
							),
							'shipbg-for-woocommerce/',
							plugin_dir_path( SHIPBG_PLUGIN_FILE ) . 'templates/'
						);
						?>
					<?php endforeach; ?>
				</div>
			<?php else : ?>
				<p class="shipbg-no-options"><?php echo esc_html( $labels['no_options'] ); ?></p>
			<?php endif; ?>

			<?php /* Fallback (backend down): office list can't be fetched, so the customer types the office as free text. Shown only in pickup mode, after the carrier cards. */ ?>
			<?php if ( $is_fallback && $shipbg_is_pickup ) : ?>
				<div class="shipbg-fallback-office" data-testid="shipbg-fallback-office">
					<label for="shipbg_fallback_office_name">
						<?php esc_html_e( 'Preferred pickup office', 'shipbg-for-woocommerce' ); ?>
						<abbr class="required" title="required">*</abbr>
					</label>
					<input
						type="text"
						id="shipbg_fallback_office_name"
						name="shipbg_pickup_point_name"
						class="input-text shipbg-fallback-office__input"
						value="<?php echo esc_attr( $session['shipbg_pickup_point_name'] ); ?>"
						placeholder="<?php esc_attr_e( 'e.g. Sofia, Econt Express office ul. Ivan Vazov 5', 'shipbg-for-woocommerce' ); ?>"
						autocomplete="off"
					/>
				</div>
			<?php endif; ?>
		</div>
	</td>
</tr>
