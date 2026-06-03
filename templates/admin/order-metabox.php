<?php
/**
 * Order Meta Box Template
 *
 * Renders the ShipBG Shipping meta box content on the order edit page.
 * Context-aware: shows create form, draft details, label info, or cancelled state.
 *
 * Overridable by themes via wc_get_template().
 *
 * @package ShipBG\WooCommerce\Templates
 * @since   1.0.0
 *
 * @var \WC_Order $order    The WooCommerce order.
 * @var string    $state    Current state: create, draft, label_generated, cancelled.
 * @var array     $defaults Pre-filled form default values.
 * @var array     $carriers Carrier slug => display name map.
 * @var array     $carrier_account_info Configured/sandbox carrier slugs.
 * @var array     $shipment Shipment data (id, tracking_code, label_url, carrier, service_type, status, rate_amount, rate_currency).
 * @var array      $tracking       Tracking data (events, status).
 * @var array      $return         Return data (id, tracking_code, label_url).
 * @var array|null $upgrade_notice Upgrade notice data (level, text, manage_url) or null.
 */

defined( 'ABSPATH' ) || exit;

$service_types = array(
	'door_to_door'     => __( 'Door to Door', 'shipbg-for-woocommerce' ),
	'door_to_office'   => __( 'Door to Office', 'shipbg-for-woocommerce' ),
	'office_to_door'   => __( 'Office to Door', 'shipbg-for-woocommerce' ),
	'office_to_office' => __( 'Office to Office', 'shipbg-for-woocommerce' ),
);

// Status badge colour map.
$status_colors = array(
	'delivered'        => 'green',
	'completed'        => 'green',
	'in_transit'       => 'blue',
	'out_for_delivery' => 'blue',
	'picked_up'        => 'blue',
	'pending'          => 'yellow',
	'draft'            => 'yellow',
	'rated'            => 'yellow',
	'label_generated'  => 'yellow',
	'failed'           => 'red',
	'cancelled'        => 'red',
	'returned'         => 'red',
	'failed_delivery'  => 'red',
);

// Statuses that allow cancellation.
$cancellable_statuses = array( 'draft', 'rated', 'label_generated' );

// Effective tracking status.
$effective_status = ! empty( $tracking['status'] ) ? $tracking['status'] : ( ! empty( $shipment['status'] ) ? $shipment['status'] : '' );
$status_color     = isset( $status_colors[ $effective_status ] ) ? $status_colors[ $effective_status ] : 'yellow';
$is_cancellable   = in_array( $effective_status, $cancellable_statuses, true )
|| ( '' === $effective_status && in_array( $state, array( 'draft', 'label_generated' ), true ) );
$is_delivered     = 'delivered' === $effective_status;
$has_return       = ! empty( $return['id'] );
$current_shipping = 0;
$has_return       = ! empty( $return['id'] );
$current_shipping = 0;
foreach ( $order->get_shipping_methods() as $item ) {
	$method_id = (string) $item->get_method_id();
	if ( 'shipbg' === $method_id || 0 === strpos( $method_id, 'shipbg_' ) ) {
		$current_shipping += (int) round( (float) $item->get_total() * 100 );
	}
}

$is_intentional_zero = \ShipBG\WooCommerce\Services\RateSnapshot::is_intentional_zero_rate( $order );
$can_create_shipment = $current_shipping > 0 || ( 0 === $current_shipping && $is_intentional_zero );
?>

<div id="shipbg-metabox-wrapper"
	data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>"
	data-state="<?php echo esc_attr( $state ); ?>"
	data-shipment-id="<?php echo esc_attr( (string) ( $shipment['id'] ?? '' ) ); ?>"
	data-tracking-code="<?php echo esc_attr( (string) ( $shipment['tracking_code'] ?? '' ) ); ?>"
	data-payment-method="<?php echo esc_attr( $order->get_payment_method() ); ?>">

	<div class="panel-wrap">
		<ul class="wc-tabs">
			<li class="general_tab <?php echo 'create' === $state ? 'active' : ''; ?>">
				<a href="#shipbg_general"><span><?php esc_html_e( 'General', 'shipbg-for-woocommerce' ); ?></span></a>
			</li>
			<li class="recipient_tab">
				<a href="#shipbg_recipient"><span><?php esc_html_e( 'Recipient', 'shipbg-for-woocommerce' ); ?></span></a>
			</li>
			<li class="carrier_options_tab">
				<a href="#shipbg_carrier_options"><span><?php esc_html_e( 'Carrier Options', 'shipbg-for-woocommerce' ); ?></span></a>
			</li>
			<?php if ( 'create' !== $state ) : ?>
			<li class="shipping_tracking_tab active">
				<a href="#shipbg_shipping_tracking"><span><?php esc_html_e( 'Shipping & Tracking', 'shipbg-for-woocommerce' ); ?></span></a>
			</li>
			<?php endif; ?>
			<?php if ( 'create' !== $state ) : ?>
			<li class="shipbg-status-tab">
				<span class="shipbg-status shipbg-status--<?php echo esc_attr( $status_color ); ?>" id="shipbg-status-badge">
					<?php
					if ( 'draft' === $state ) {
						esc_html_e( 'Draft', 'shipbg-for-woocommerce' );
					} elseif ( 'cancelled' === $state ) {
						esc_html_e( 'Cancelled', 'shipbg-for-woocommerce' );
					} else {
						echo esc_html( ucwords( str_replace( '_', ' ', $effective_status ? $effective_status : 'label_generated' ) ) );
					}
					?>
				</span>
				<?php if ( ! empty( $shipment['tracking_code'] ) ) : ?>
				<span class="shipbg-status-tab__tracking">
					<code><?php echo esc_html( (string) $shipment['tracking_code'] ); ?></code>
					<button type="button" class="shipbg-copy-btn" id="shipbg-copy-tracking" title="<?php esc_attr_e( 'Copy', 'shipbg-for-woocommerce' ); ?>">&#128203;</button>
				</span>
				<?php endif; ?>
			</li>
			<?php endif; ?>
		</ul>

		<!-- General Panel -->
		<div id="shipbg_general" class="panel woocommerce_options_panel <?php echo 'create' !== $state ? 'hidden' : ''; ?>">
			<div class="options_group">
				<p class="form-field">
					<label for="shipbg-carrier"><?php esc_html_e( 'Carrier', 'shipbg-for-woocommerce' ); ?> <span class="required">*</span></label>
					<select id="shipbg-carrier" name="shipbg_carrier" class="short" data-shipbg-scope="root" data-shipbg-key="courier" <?php echo 'create' !== $state ? 'disabled' : ''; ?> required>
						<option value=""><?php esc_html_e( 'Select carrier...', 'shipbg-for-woocommerce' ); ?></option>
						<?php
						$cfg_carriers = $carrier_account_info['configured'] ?? array();
						$sbx_carriers = $carrier_account_info['sandbox'] ?? array();
						foreach ( $carriers as $slug => $label ) :
							$is_configured = empty( $cfg_carriers ) || in_array( $slug, $cfg_carriers, true );
							$is_sandbox    = in_array( $slug, $sbx_carriers, true );
							$suffix        = '';
							if ( ! $is_configured ) {
								$suffix = ' — ' . __( 'Not configured', 'shipbg-for-woocommerce' );
							} elseif ( $is_sandbox ) {
								$suffix = ' — ' . __( 'Sandbox', 'shipbg-for-woocommerce' );
							}
							?>
							<option value="<?php echo esc_attr( $slug ); ?>"
								<?php selected( $defaults['carrier'], $slug ); ?>
								<?php echo ! $is_configured ? 'disabled' : ''; ?>>
								<?php echo esc_html( $label . $suffix ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-service-type"><?php esc_html_e( 'Service Type', 'shipbg-for-woocommerce' ); ?> <span class="required">*</span></label>
					<select id="shipbg-service-type" name="shipbg_service_type" class="short" data-shipbg-scope="root" data-shipbg-key="service_type" <?php echo 'create' !== $state ? 'disabled' : ''; ?> required>
						<?php foreach ( $service_types as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $defaults['service_type'], $value ); ?>>
								<?php echo esc_html( $label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</p>
				<input type="hidden" id="shipbg-service-code" name="shipbg_service_code" data-shipbg-scope="root" data-shipbg-key="service_code" value="<?php echo esc_attr( $defaults['service_code'] ?? '' ); ?>" />
			</div>

			<?php
			$saved_settings    = $order->get_meta( '_shipbg_metabox_settings' );
			$saved_settings    = is_array( $saved_settings ) ? $saved_settings : array();
			$saved_pickup_id   = isset( $saved_settings['pickup_point_id'] ) ? (string) $saved_settings['pickup_point_id'] : '';
			$saved_pickup_name = isset( $saved_settings['pickup_point_name'] ) ? (string) $saved_settings['pickup_point_name'] : '';
			if ( '' === $saved_pickup_id && ! empty( $defaults['pickup_point_id'] ) ) {
				$saved_pickup_id   = (string) $defaults['pickup_point_id'];
				$saved_pickup_name = ! empty( $defaults['pickup_point_name'] ) ? (string) $defaults['pickup_point_name'] : $saved_pickup_id;
			}
			$is_office_service = in_array( $defaults['service_type'], array( 'door_to_office', 'office_to_office' ), true );
			?>
			<div id="shipbg-pickup-selector-wrap" class="options_group"
				style="<?php echo esc_attr( ( 'create' === $state && $is_office_service ) ? '' : 'display:none;' ); ?>">
			<p class="form-field">
				<label for="shipbg-pickup-point-select"><?php esc_html_e( 'Pickup Location', 'shipbg-for-woocommerce' ); ?> <span class="required">*</span></label>
				<select id="shipbg-pickup-point-select"
					class="shipbg-pickup-point-search short"
					data-carrier="<?php echo esc_attr( $defaults['carrier'] ?? '' ); ?>"
					data-placeholder="<?php esc_attr_e( 'Search pickup points…', 'shipbg-for-woocommerce' ); ?>"
					<?php echo 'create' !== $state ? 'disabled' : ''; ?>>
					<?php if ( ! empty( $saved_pickup_id ) ) : ?>
					<option value="<?php echo esc_attr( $saved_pickup_id ); ?>" selected="selected"
						data-name="<?php echo esc_attr( $saved_pickup_name ); ?>"
						data-address=""
						data-carrier="<?php echo esc_attr( $defaults['carrier'] ?? '' ); ?>"><?php echo esc_html( $saved_pickup_name ); ?></option>
					<?php endif; ?>
				</select>
				<input type="hidden" id="shipbg-pickup-point-id" name="shipbg_pickup_point_id"
					data-shipbg-scope="root" data-shipbg-key="pickup_point_id"
					value="<?php echo esc_attr( $saved_pickup_id ); ?>">
				<input type="hidden" id="shipbg-pickup-point-name" name="shipbg_pickup_point_name"
					data-shipbg-scope="root" data-shipbg-key="pickup_point_name"
					value="<?php echo esc_attr( $saved_pickup_name ); ?>">
			</p>
			</div>

			<div class="options_group">
				<p class="form-field">
					<label for="shipbg-weight"><?php /* translators: %s: weight unit */ printf( esc_html__( 'Weight (%s)', 'shipbg-for-woocommerce' ), esc_html( get_option( 'woocommerce_weight_unit', 'kg' ) ) ); ?> <span class="required">*</span></label>
					<input type="number" id="shipbg-weight" name="shipbg_weight" class="short" data-shipbg-scope="parcel" data-shipbg-key="weight"
						value="<?php echo esc_attr( (string) $defaults['weight'] ); ?>"
						step="0.01" min="0.01" <?php echo 'create' !== $state ? 'disabled' : ''; ?> required>
				</p>
				<p class="form-field">
					<label for="shipbg-count"><?php esc_html_e( 'Count', 'shipbg-for-woocommerce' ); ?></label>
					<input type="number" id="shipbg-count" name="shipbg_count" class="short" data-shipbg-scope="parcel" data-shipbg-key="count"
						value="<?php echo esc_attr( (string) $defaults['count'] ); ?>"
						min="1" max="100" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg-length"><?php /* translators: %s: dimension unit */ printf( esc_html__( 'Length (%s)', 'shipbg-for-woocommerce' ), esc_html( get_option( 'woocommerce_dimension_unit', 'cm' ) ) ); ?></label>
					<input type="number" id="shipbg-length" name="shipbg_length" class="short" data-shipbg-scope="parcel" data-shipbg-key="length"
						value="<?php echo esc_attr( (string) $defaults['length'] ); ?>"
						step="0.1" min="0" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg-width"><?php /* translators: %s: dimension unit */ printf( esc_html__( 'Width (%s)', 'shipbg-for-woocommerce' ), esc_html( get_option( 'woocommerce_dimension_unit', 'cm' ) ) ); ?></label>
					<input type="number" id="shipbg-width" name="shipbg_width" class="short" data-shipbg-scope="parcel" data-shipbg-key="width"
						value="<?php echo esc_attr( (string) $defaults['width'] ); ?>"
						step="0.1" min="0" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg-height"><?php /* translators: %s: dimension unit */ printf( esc_html__( 'Height (%s)', 'shipbg-for-woocommerce' ), esc_html( get_option( 'woocommerce_dimension_unit', 'cm' ) ) ); ?></label>
					<input type="number" id="shipbg-height" name="shipbg_height" class="short" data-shipbg-scope="parcel" data-shipbg-key="height"
						value="<?php echo esc_attr( (string) $defaults['height'] ); ?>"
						step="0.1" min="0" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
			</div>

			<div class="options_group">
				<p class="form-field">
					<label for="shipbg-cod-amount"><?php esc_html_e( 'COD Amount', 'shipbg-for-woocommerce' ); ?></label>
					<input type="number" id="shipbg-cod-amount" name="shipbg_cod_amount" class="short" data-shipbg-scope="options" data-shipbg-key="cod_amount"
						value="<?php echo esc_attr( (string) $defaults['cod_amount'] ); ?>"
						step="0.01" min="0" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg-declared-value"><?php esc_html_e( 'Declared Value', 'shipbg-for-woocommerce' ); ?></label>
					<input type="number" id="shipbg-declared-value" name="shipbg_declared_value" class="short" data-shipbg-scope="options" data-shipbg-key="declared_value"
						value="<?php echo esc_attr( (string) $defaults['declared_value'] ); ?>"
						step="0.01" min="0" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg-fragile">
						<input type="checkbox" id="shipbg-fragile" name="shipbg_fragile" data-shipbg-scope="options" data-shipbg-key="fragile"
							<?php checked( $defaults['fragile'] ); ?> <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<?php esc_html_e( 'Fragile', 'shipbg-for-woocommerce' ); ?>
					</label>
				</p>
				<p class="form-field">
					<label for="shipbg-note"><?php esc_html_e( 'Note', 'shipbg-for-woocommerce' ); ?></label>
					<textarea id="shipbg-note" name="shipbg_note" class="short" rows="2" data-shipbg-scope="options" data-shipbg-key="note" <?php echo 'create' !== $state ? 'disabled' : ''; ?>><?php echo esc_textarea( $defaults['note'] ); ?></textarea>
				</p>
			</div>

		</div>
		<!-- Recipient Panel -->
		<div id="shipbg_recipient" class="panel woocommerce_options_panel hidden">
			<?php if ( in_array( $state, array( 'create', 'draft' ), true ) ) : ?>
			<div class="options_group">
				<p class="form-field">
					<span class="shipbg-notice shipbg-notice--info">
					<?php
					$edit_url = admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $order->get_id() );
					/* translators: %s: URL to edit the order shipping address */
					$recipient_notice = __( 'These fields mirror the order\'s shipping address. To change the recipient, <a href="%s">edit the order shipping address</a> and reload this page.', 'shipbg-for-woocommerce' );
					printf(
						wp_kses( $recipient_notice, array( 'a' => array( 'href' => array() ) ) ),
						esc_url( $edit_url )
					);
					?>
					</span>
				</p>
			</div>
			<?php endif; ?>
			<div class="options_group">
				<?php if ( ! empty( $defaults['recipient']['name'] ) ) : ?>
				<p class="form-field">
					<label><?php esc_html_e( 'Name', 'shipbg-for-woocommerce' ); ?></label>
					<span class="shipbg-readonly-value"><?php echo esc_html( $defaults['recipient']['name'] ); ?></span>
				</p>
				<?php endif; ?>
				<?php if ( ! empty( $defaults['recipient']['phone'] ) ) : ?>
				<p class="form-field">
					<label><?php esc_html_e( 'Phone', 'shipbg-for-woocommerce' ); ?></label>
					<span class="shipbg-readonly-value"><?php echo esc_html( $defaults['recipient']['phone'] ); ?></span>
				</p>
				<?php endif; ?>
				<?php if ( ! empty( $defaults['recipient']['email'] ) ) : ?>
				<p class="form-field">
					<label><?php esc_html_e( 'Email', 'shipbg-for-woocommerce' ); ?></label>
					<span class="shipbg-readonly-value"><?php echo esc_html( $defaults['recipient']['email'] ); ?></span>
				</p>
				<?php endif; ?>
				<?php if ( ! empty( $defaults['recipient']['company'] ) ) : ?>
				<p class="form-field">
					<label><?php esc_html_e( 'Company', 'shipbg-for-woocommerce' ); ?></label>
					<span class="shipbg-readonly-value"><?php echo esc_html( $defaults['recipient']['company'] ); ?></span>
				</p>
				<?php endif; ?>
				<?php if ( ! empty( $defaults['recipient']['street'] ) ) : ?>
				<p class="form-field">
					<label><?php esc_html_e( 'Address', 'shipbg-for-woocommerce' ); ?></label>
					<span class="shipbg-readonly-value">
						<?php echo esc_html( $defaults['recipient']['street'] ); ?>
						<?php if ( ! empty( $defaults['recipient']['street_2'] ) ) : ?>
							, <?php echo esc_html( $defaults['recipient']['street_2'] ); ?>
						<?php endif; ?>
					</span>
				</p>
				<?php endif; ?>
				<?php if ( ! empty( $defaults['recipient']['city'] ) ) : ?>
				<p class="form-field">
					<label><?php esc_html_e( 'City', 'shipbg-for-woocommerce' ); ?></label>
					<span class="shipbg-readonly-value">
						<?php echo esc_html( $defaults['recipient']['city'] ); ?>
						<?php if ( ! empty( $defaults['recipient']['postal_code'] ) ) : ?>
							&nbsp;<?php echo esc_html( $defaults['recipient']['postal_code'] ); ?>
						<?php endif; ?>
					</span>
				</p>
				<?php endif; ?>
				<?php if ( ! empty( $defaults['recipient']['country_code'] ) ) : ?>
				<p class="form-field">
					<label><?php esc_html_e( 'Country', 'shipbg-for-woocommerce' ); ?></label>
					<span class="shipbg-readonly-value"><?php echo esc_html( $defaults['recipient']['country_code'] ); ?></span>
				</p>
				<?php endif; ?>
			</div>

			<!-- PostOne Receiver Details (shown when PostOne carrier selected) -->
			<div id="shipbg-recipient-postone-section" class="options_group" style="display:none;">
				<p class="form-field">
					<label for="shipbg-receiver-vat-number"><?php esc_html_e( 'Receiver VAT Number', 'shipbg-for-woocommerce' ); ?></label>
					<input type="text" id="shipbg-receiver-vat-number" name="shipbg_receiver_vat_number" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="receiver_vat_number" data-shipbg-no-recalc="1" placeholder="BG205037136" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
			</div>
		</div>

		<!-- Carrier Options Panel -->
		<div id="shipbg_carrier_options" class="panel woocommerce_options_panel hidden">

		<!-- Speedy Options (shown when Speedy carrier selected) -->
		<div id="shipbg-speedy-section" class="options_group" style="display:none;">
			<?php $speedy_defaults = isset( $defaults['speedy_defaults'] ) && is_array( $defaults['speedy_defaults'] ) ? $defaults['speedy_defaults'] : array(); ?>
				<?php
				$is_office_service = in_array( $defaults['service_type'] ?? '', array( 'office_to_office', 'office_to_door' ), true );
				?>
				<p class="form-field shipbg-sender-office-wrap" style="<?php echo esc_attr( $is_office_service ? '' : 'display:none;' ); ?>">
					<label for="shipbg-speedy-sender-office-override"><?php esc_html_e( 'Sender Office', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-speedy-sender-office-override" name="shipbg_speedy_sender_office_id" class="short" data-shipbg-scope="carrier:speedy" data-shipbg-key="sender_office_id" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<?php if ( ! empty( $speedy_defaults['sender_office_id'] ) ) : ?>
							<option value="<?php echo esc_attr( $speedy_defaults['sender_office_id'] ); ?>" selected>
								<?php echo esc_html( sprintf( /* translators: %s: office ID number */ __( 'Office #%s (default)', 'shipbg-for-woocommerce' ), $speedy_defaults['sender_office_id'] ) ); ?>
							</option>
						<?php endif; ?>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-speedy-payer"><?php esc_html_e( 'Courier Service Payer', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-speedy-payer" name="shipbg_speedy_payer" class="short" data-shipbg-scope="carrier:speedy" data-shipbg-key="payer" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value="" <?php selected( $speedy_defaults['payer'] ?? '', '' ); ?>><?php esc_html_e( '— Default —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="SENDER" <?php selected( $speedy_defaults['payer'] ?? '', 'SENDER' ); ?>><?php esc_html_e( 'Sender', 'shipbg-for-woocommerce' ); ?></option>
						<option value="RECIPIENT" <?php selected( $speedy_defaults['payer'] ?? '', 'RECIPIENT' ); ?>><?php esc_html_e( 'Recipient', 'shipbg-for-woocommerce' ); ?></option>
					</select>
					<span class="description"><?php esc_html_e( 'Who pays the shipping fee.', 'shipbg-for-woocommerce' ); ?></span>
				</p>
				<p class="form-field">
					<label for="shipbg-speedy-cod-payer"><?php esc_html_e( 'COD Fee Payer', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-speedy-cod-payer" name="shipbg_speedy_cod_payer" class="short" data-shipbg-scope="carrier:speedy" data-shipbg-key="cod_payer" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value="" <?php selected( $speedy_defaults['cod_payer'] ?? '', '' ); ?>><?php esc_html_e( '— Default —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="SENDER" <?php selected( $speedy_defaults['cod_payer'] ?? '', 'SENDER' ); ?>><?php esc_html_e( 'Sender', 'shipbg-for-woocommerce' ); ?></option>
						<option value="RECIPIENT" <?php selected( $speedy_defaults['cod_payer'] ?? '', 'RECIPIENT' ); ?>><?php esc_html_e( 'Recipient', 'shipbg-for-woocommerce' ); ?></option>
					</select>
					<span class="description"><?php esc_html_e( 'Who pays the cash-on-delivery commission.', 'shipbg-for-woocommerce' ); ?></span>
				</p>
				<p class="form-field">
					<label for="shipbg-speedy-declared-value-payer"><?php esc_html_e( 'Insurance Payer', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-speedy-declared-value-payer" name="shipbg_speedy_declared_value_payer" class="short" data-shipbg-scope="carrier:speedy" data-shipbg-key="declared_value_payer" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value="" <?php selected( $speedy_defaults['declared_value_payer'] ?? '', '' ); ?>><?php esc_html_e( '— Default —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="SENDER" <?php selected( $speedy_defaults['declared_value_payer'] ?? '', 'SENDER' ); ?>><?php esc_html_e( 'Sender', 'shipbg-for-woocommerce' ); ?></option>
						<option value="RECIPIENT" <?php selected( $speedy_defaults['declared_value_payer'] ?? '', 'RECIPIENT' ); ?>><?php esc_html_e( 'Recipient', 'shipbg-for-woocommerce' ); ?></option>
					</select>
					<span class="description"><?php esc_html_e( 'Who pays the declared-value insurance premium.', 'shipbg-for-woocommerce' ); ?></span>
				</p>
				<p class="form-field">
					<label for="shipbg-speedy-cod-type"><?php esc_html_e( 'COD Processing', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-speedy-cod-type" name="shipbg_speedy_cod_processing_type" class="short" data-shipbg-scope="carrier:speedy" data-shipbg-key="cod_processing_type" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value="" <?php selected( $speedy_defaults['cod_processing_type'] ?? '', '' ); ?>><?php esc_html_e( '— Default —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="CASH" <?php selected( $speedy_defaults['cod_processing_type'] ?? '', 'CASH' ); ?>>CASH</option>
						<option value="POSTAL_MONEY_TRANSFER" <?php selected( $speedy_defaults['cod_processing_type'] ?? '', 'POSTAL_MONEY_TRANSFER' ); ?>>POSTAL_MONEY_TRANSFER</option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-speedy-obp"><?php esc_html_e( 'Open Before Pay', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-speedy-obp" name="shipbg_speedy_obp_option" class="short" data-shipbg-scope="carrier:speedy" data-shipbg-key="obp_option" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value="" <?php selected( $speedy_defaults['obp_option'] ?? '', '' ); ?>><?php esc_html_e( '— Default —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="OPEN" <?php selected( $speedy_defaults['obp_option'] ?? '', 'OPEN' ); ?>>OPEN</option>
						<option value="TEST" <?php selected( $speedy_defaults['obp_option'] ?? '', 'TEST' ); ?>>TEST</option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-speedy-package"><?php esc_html_e( 'Package Type', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-speedy-package" name="shipbg_speedy_package_type" class="short" data-shipbg-scope="carrier:speedy" data-shipbg-key="package_type" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value="" <?php selected( $speedy_defaults['default_package_type'] ?? '', '' ); ?>><?php esc_html_e( '— Default —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="BOX" <?php selected( $speedy_defaults['default_package_type'] ?? '', 'BOX' ); ?>><?php esc_html_e( 'Box', 'shipbg-for-woocommerce' ); ?></option>
						<option value="ENVELOPE" <?php selected( $speedy_defaults['default_package_type'] ?? '', 'ENVELOPE' ); ?>><?php esc_html_e( 'Envelope', 'shipbg-for-woocommerce' ); ?></option>
						<option value="PALLET" <?php selected( $speedy_defaults['default_package_type'] ?? '', 'PALLET' ); ?>><?php esc_html_e( 'Pallet', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-speedy-saturday">
						<input type="checkbox" id="shipbg-speedy-saturday" name="shipbg_speedy_saturday_delivery" data-shipbg-scope="carrier:speedy" data-shipbg-key="saturday_delivery"
							<?php checked( ! empty( $speedy_defaults['saturday_delivery'] ) ); ?> <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<?php esc_html_e( 'Saturday Delivery', 'shipbg-for-woocommerce' ); ?>
					</label>
				</p>
				<p class="form-field">
					<label for="shipbg-speedy-ref1"><?php esc_html_e( 'Order Reference (ref1)', 'shipbg-for-woocommerce' ); ?></label>
					<input type="text" id="shipbg-speedy-ref1"
						data-shipbg-scope="carrier:speedy"
						data-shipbg-key="ref1"
						value="<?php echo esc_attr( $order->get_order_number() ); ?>"
						class="widefat" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label>
						<input type="checkbox" id="shipbg-speedy-include-shipping-price"
							data-shipbg-scope="carrier:speedy"
							data-shipbg-key="include_shipping_price"
							<?php checked( ! empty( $speedy_defaults['include_shipping_price'] ) ); ?> <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<?php esc_html_e( 'Include shipping price in COD', 'shipbg-for-woocommerce' ); ?>
					</label>
				</p>
				<p class="form-field">
					<label>
						<input type="checkbox" id="shipbg-speedy-card-payment-forbidden"
							data-shipbg-scope="carrier:speedy"
							data-shipbg-key="card_payment_forbidden"
							<?php checked( ! empty( $speedy_defaults['card_payment_forbidden'] ) ); ?> <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<?php esc_html_e( 'Forbid card payment', 'shipbg-for-woocommerce' ); ?>
					</label>
				</p>
				<p class="form-field">
					<label>
						<input type="checkbox" id="shipbg-speedy-delivery-to-floor"
							data-shipbg-scope="carrier:speedy"
							data-shipbg-key="delivery_to_floor"
							<?php checked( ! empty( $speedy_defaults['delivery_to_floor'] ) ); ?> <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<?php esc_html_e( 'Delivery to floor', 'shipbg-for-woocommerce' ); ?>
					</label>
				</p>
				<p class="form-field">
					<label for="shipbg-speedy-fixed-time-delivery"><?php esc_html_e( 'Fixed time delivery', 'shipbg-for-woocommerce' ); ?></label>
					<?php
					$ftd_raw  = $speedy_defaults['default_fixed_time_delivery'] ?? '';
					$ftd_hhmm = '';
					if ( '' !== $ftd_raw && is_numeric( $ftd_raw ) ) {
						$ftd_int = (int) $ftd_raw;
						if ( $ftd_int > 0 && $ftd_int <= 2359 ) {
							$ftd_hhmm = sprintf( '%02d:%02d', intdiv( $ftd_int, 100 ), $ftd_int % 100 );
						}
					}
					?>
					<input type="time" id="shipbg-speedy-fixed-time-delivery"
						data-shipbg-scope="carrier:speedy"
						data-shipbg-key="fixed_time_delivery"
						value="<?php echo esc_attr( $ftd_hhmm ); ?>"
						class="short" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
					<span class="description"><?php esc_html_e( 'Optional. Leave empty for no fixed delivery time.', 'shipbg-for-woocommerce' ); ?></span>
				</p>
				<p class="form-field shipbg-speedy-parcels-header">
					<label><?php esc_html_e( 'Multi-parcel breakdown', 'shipbg-for-woocommerce' ); ?></label>
					<button type="button" class="button" id="shipbg-speedy-add-parcel" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						+ <?php esc_html_e( 'Add parcel', 'shipbg-for-woocommerce' ); ?>
					</button>
					<span class="description"><?php esc_html_e( 'Leave empty for a single parcel using the totals above.', 'shipbg-for-woocommerce' ); ?></span>
				</p>
				<div id="shipbg-speedy-parcels" class="shipbg-speedy-parcels-list"></div>
			</div>

		<!-- Econt Options (shown when Econt carrier selected) -->
		<div id="shipbg-econt-section" class="options_group" style="display:none;">
			<?php $econt_defaults = isset( $defaults['econt_defaults'] ) && is_array( $defaults['econt_defaults'] ) ? $defaults['econt_defaults'] : array(); ?>
			<p class="form-field">
					<label for="shipbg_econt_payment_side"><?php esc_html_e( 'Payment Side', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg_econt_payment_side" name="shipbg_econt_payment_side" class="short" data-shipbg-scope="carrier:econt" data-shipbg-key="payment_side" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value="" <?php selected( $econt_defaults['payment_side'] ?? '', '' ); ?>><?php esc_html_e( '— Default —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="SENDER" <?php selected( $econt_defaults['payment_side'] ?? '', 'SENDER' ); ?>><?php esc_html_e( 'Sender pays', 'shipbg-for-woocommerce' ); ?></option>
						<option value="RECEIVER" <?php selected( $econt_defaults['payment_side'] ?? '', 'RECEIVER' ); ?>><?php esc_html_e( 'Receiver pays', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg_econt_payment_method"><?php esc_html_e( 'Payment Method', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg_econt_payment_method" name="shipbg_econt_payment_method" class="short" data-shipbg-scope="carrier:econt" data-shipbg-key="payment_method" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value="" <?php selected( $econt_defaults['payment_method'] ?? '', '' ); ?>><?php esc_html_e( '— Default —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="cash" <?php selected( $econt_defaults['payment_method'] ?? '', 'cash' ); ?>><?php esc_html_e( 'Cash', 'shipbg-for-woocommerce' ); ?></option>
						<option value="credit" <?php selected( $econt_defaults['payment_method'] ?? '', 'credit' ); ?>><?php esc_html_e( 'Credit', 'shipbg-for-woocommerce' ); ?></option>
						<option value="voucher" <?php selected( $econt_defaults['payment_method'] ?? '', 'voucher' ); ?>><?php esc_html_e( 'Voucher (sender only)', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg_econt_sms_notification">
						<input type="checkbox" id="shipbg_econt_sms_notification" name="shipbg_econt_sms_notification" value="1" data-shipbg-scope="carrier:econt" data-shipbg-key="sms_notification" <?php checked( ! empty( $econt_defaults['sms_notification'] ) ); ?> <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<?php esc_html_e( 'SMS notification to receiver', 'shipbg-for-woocommerce' ); ?>
					</label>
				</p>
				<p class="form-field">
					<label for="shipbg_econt_delivery_time"><?php esc_html_e( 'Delivery Time Window', 'shipbg-for-woocommerce' ); ?></label>
					<input type="datetime-local" id="shipbg_econt_delivery_time" name="shipbg_econt_delivery_time"
						data-shipbg-scope="carrier:econt" data-shipbg-key="delivery_time"
						value="<?php echo esc_attr( $econt_defaults['delivery_time'] ?? '' ); ?>" class="short" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg_econt_partial_delivery">
						<input type="checkbox" id="shipbg_econt_partial_delivery" name="shipbg_econt_partial_delivery"
							value="1" data-shipbg-scope="carrier:econt" data-shipbg-key="partial_delivery"
							<?php checked( ! empty( $econt_defaults['partial_delivery'] ) ); ?> <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<?php esc_html_e( 'Allow partial delivery', 'shipbg-for-woocommerce' ); ?>
					</label>
				</p>
				<p class="form-field">
					<label for="shipbg_econt_pay_after"><?php esc_html_e( 'Pay After', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg_econt_pay_after" name="shipbg_econt_pay_after" class="short" data-shipbg-scope="carrier:econt" data-shipbg-key="pay_after" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value="" <?php selected( $econt_defaults['pay_after'] ?? '', '' ); ?>><?php esc_html_e( 'None', 'shipbg-for-woocommerce' ); ?></option>
						<option value="accept" <?php selected( $econt_defaults['pay_after'] ?? '', 'accept' ); ?>><?php esc_html_e( 'Inspect before paying', 'shipbg-for-woocommerce' ); ?></option>
						<option value="test" <?php selected( $econt_defaults['pay_after'] ?? '', 'test' ); ?>><?php esc_html_e( 'Test before paying', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field shipbg-sender-office-wrap" style="<?php echo esc_attr( $is_office_service ? '' : 'display:none;' ); ?>">
					<label for="shipbg_econt_sender_office_code"><?php esc_html_e( 'Sender Office Code', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg_econt_sender_office_code" name="shipbg_econt_sender_office_code" class="short" data-shipbg-scope="carrier:econt" data-shipbg-key="sender_office_code" <?php echo 'create' !== $state ? 'disabled' : ''; ?>></select>
				</p>
				<p class="form-field">
					<label for="shipbg_econt_cod_agreement_num"><?php esc_html_e( 'COD Agreement Number', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg_econt_cod_agreement_num" name="shipbg_econt_cod_agreement_num" class="short" data-shipbg-scope="carrier:econt" data-shipbg-key="cod_agreement_num" data-selected-value="<?php echo esc_attr( $econt_defaults['cod_agreement_num'] ?? '' ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value=""><?php esc_html_e( 'None', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg_econt_include_shipping_in_cod">
						<input type="checkbox" id="shipbg_econt_include_shipping_in_cod" name="shipbg_econt_include_shipping_in_cod" value="1" data-shipbg-scope="carrier:econt" data-shipbg-key="include_shipping_in_cod" <?php checked( ! isset( $econt_defaults['include_shipping_in_cod'] ) || ! empty( $econt_defaults['include_shipping_in_cod'] ) ); ?> <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<?php esc_html_e( 'Include shipping cost in COD amount', 'shipbg-for-woocommerce' ); ?>
					</label>
				</p>
				<p class="form-field">
					<label for="shipbg_econt_delivery_to_floor">
						<input type="checkbox" id="shipbg_econt_delivery_to_floor" name="shipbg_econt_delivery_to_floor" value="1" data-shipbg-scope="carrier:econt" data-shipbg-key="delivery_to_floor" <?php checked( ! empty( $econt_defaults['delivery_to_floor'] ) ); ?> <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<?php esc_html_e( 'Delivery to floor', 'shipbg-for-woocommerce' ); ?>
					</label>
				</p>
				<p class="form-field">
					<label for="shipbg_econt_holiday_delivery_day"><?php esc_html_e( 'Holiday Delivery', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg_econt_holiday_delivery_day" name="shipbg_econt_holiday_delivery_day" class="short" data-shipbg-scope="carrier:econt" data-shipbg-key="holiday_delivery_day" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value="workday" <?php selected( $econt_defaults['holiday_delivery_day'] ?? 'workday', 'workday' ); ?>><?php esc_html_e( 'Workday', 'shipbg-for-woocommerce' ); ?></option>
						<option value="halfday" <?php selected( $econt_defaults['holiday_delivery_day'] ?? '', 'halfday' ); ?>><?php esc_html_e( 'Half-workday', 'shipbg-for-woocommerce' ); ?></option>
						<option value="holiday" <?php selected( $econt_defaults['holiday_delivery_day'] ?? '', 'holiday' ); ?>><?php esc_html_e( 'Holiday', 'shipbg-for-woocommerce' ); ?></option>
					</select>
					<span class="description"><?php esc_html_e( 'Which kind of day the recipient prefers for delivery.', 'shipbg-for-woocommerce' ); ?></span>
				</p>
			</div>

		<!-- Sameday Options (shown when Sameday carrier selected) -->
		<?php $sameday_defaults = isset( $defaults['sameday_defaults'] ) && is_array( $defaults['sameday_defaults'] ) ? $defaults['sameday_defaults'] : array(); ?>
		<div id="shipbg-sameday-section" class="options_group" style="display:none;">
			<p class="form-field">
				<label for="shipbg-sameday-observation"><?php esc_html_e( 'Driver Observation', 'shipbg-for-woocommerce' ); ?></label>
				<input type="text" id="shipbg-sameday-observation"
					data-shipbg-scope="carrier:sameday" data-shipbg-key="order.observation"
					value="<?php echo esc_attr( $sameday_defaults['observation'] ?? '' ); ?>"
					class="widefat" maxlength="250" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
			</p>
			<p class="form-field">
				<label for="shipbg-sameday-client-ref"><?php esc_html_e( 'Internal Reference', 'shipbg-for-woocommerce' ); ?></label>
				<input type="text" id="shipbg-sameday-client-ref"
					data-shipbg-scope="carrier:sameday" data-shipbg-key="order.client_internal_reference"
					value="<?php echo esc_attr( $sameday_defaults['client_internal_reference'] ?? '' ); ?>"
					class="short" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
			</p>
			<p class="form-field">
				<label for="shipbg-sameday-cod-returns"><?php esc_html_e( 'COD on Returns', 'shipbg-for-woocommerce' ); ?></label>
				<input type="number" id="shipbg-sameday-cod-returns"
					data-shipbg-scope="carrier:sameday" data-shipbg-key="order.cash_on_delivery_returns"
					min="0" step="1"
					value="<?php echo esc_attr( $sameday_defaults['cash_on_delivery_returns'] ?? '' ); ?>"
					class="short" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
			</p>
			<p class="form-field">
				<label for="shipbg-sameday-insured-value"><?php esc_html_e( 'Insured Value', 'shipbg-for-woocommerce' ); ?></label>
				<input type="number" id="shipbg-sameday-insured-value"
					data-shipbg-scope="carrier:sameday" data-shipbg-key="order.insured_value"
					min="0" step="0.01"
					value="<?php echo esc_attr( $sameday_defaults['insured_value'] ?? '' ); ?>"
					class="short" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
			</p>
			<p class="form-field">
				<label for="shipbg-sameday-third-party"><?php esc_html_e( 'Third-party Pickup', 'shipbg-for-woocommerce' ); ?></label>
				<input type="number" id="shipbg-sameday-third-party"
					data-shipbg-scope="carrier:sameday" data-shipbg-key="order.third_party_pickup"
					min="0" step="1" placeholder="0"
					value="<?php echo esc_attr( $sameday_defaults['third_party_pickup'] ?? '' ); ?>"
					class="short" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
			</p>
			<p class="form-field">
				<label for="shipbg-sameday-locker-last-mile"><?php esc_html_e( 'Last-mile Locker ID', 'shipbg-for-woocommerce' ); ?></label>
				<input type="text" id="shipbg-sameday-locker-last-mile"
					data-shipbg-scope="carrier:sameday" data-shipbg-key="order.locker_last_mile"
					value="<?php echo esc_attr( $sameday_defaults['locker_last_mile'] ?? '' ); ?>"
					class="short" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
			</p>
		</div>

		<!-- PostOne / Customs Options (shown when PostOne carrier selected) -->
		<?php $pt = $defaults['postone_defaults'] ?? array(); ?>
		<div id="shipbg-customs-section" class="options_group" style="display:none;">
			<p class="form-field">
					<label for="shipbg-postone-content"><?php esc_html_e( 'Shipment Content Description', 'shipbg-for-woocommerce' ); ?></label>
					<input type="text" id="shipbg-postone-content" name="shipbg_postone_content" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="content" data-shipbg-no-recalc="1" placeholder="e.g. Cosmetic Products" value="<?php echo esc_attr( $pt['default_content'] ?? '' ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg-postone-insurance"><?php esc_html_e( 'Insurance', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-postone-insurance" name="shipbg_postone_insurance" class="short shipbg-postone-insurance-select" data-shipbg-scope="carrier:postone" data-shipbg-key="insurance" data-shipbg-saved-value="<?php echo esc_attr( $pt['insurance'] ?? ( $pt['default_insurance'] ?? '' ) ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value=""><?php esc_html_e( '— No insurance —', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-hs-code"><?php esc_html_e( 'HS Tariff Code', 'shipbg-for-woocommerce' ); ?></label>
					<select
						id="shipbg-hs-code"
						name="shipbg_hs_code"
						class="wc-enhanced-select"
						data-shipbg-scope="carrier:postone"
						data-shipbg-key="hs_code"
						data-shipbg-no-recalc="1"
						style="min-width:300px;"
						<?php echo 'create' !== $state ? 'disabled' : ''; ?>
					></select>
				</p>
				<p class="form-field">
					<label for="shipbg-receiver-vat"><?php esc_html_e( 'Receiver VAT Number', 'shipbg-for-woocommerce' ); ?></label>
					<input type="text" id="shipbg-receiver-vat" name="shipbg_receiver_vat_number" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="receiver_vat_number" data-shipbg-no-recalc="1" value="<?php echo esc_attr( $pt['receiver_vat_number'] ?? '' ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg-origin-country"><?php esc_html_e( 'Country of Origin', 'shipbg-for-woocommerce' ); ?></label>
					<input type="text" id="shipbg-origin-country" name="shipbg_origin_country" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="origin_country" data-shipbg-no-recalc="1" maxlength="2" placeholder="BG" value="<?php echo esc_attr( $pt['origin_country'] ?? '' ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg-unit-value"><?php esc_html_e( 'Unit Value', 'shipbg-for-woocommerce' ); ?></label>
					<input type="number" id="shipbg-unit-value" name="shipbg_unit_value" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="unit_value" data-shipbg-no-recalc="1" step="0.01" value="<?php echo esc_attr( $pt['unit_value'] ?? '' ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg-currency"><?php esc_html_e( 'Unit Value Currency', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-currency" name="shipbg_currency" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="currency" data-shipbg-no-recalc="1" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value=""><?php esc_html_e( '— Default (EUR) —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="EUR" <?php selected( $pt['currency'] ?? '', 'EUR' ); ?>>EUR</option>
						<option value="BGN" <?php selected( $pt['currency'] ?? '', 'BGN' ); ?>>BGN</option>
						<option value="USD" <?php selected( $pt['currency'] ?? '', 'USD' ); ?>>USD</option>
						<option value="GBP" <?php selected( $pt['currency'] ?? '', 'GBP' ); ?>>GBP</option>
						<option value="CHF" <?php selected( $pt['currency'] ?? '', 'CHF' ); ?>>CHF</option>
						<option value="JPY" <?php selected( $pt['currency'] ?? '', 'JPY' ); ?>>JPY</option>
						<option value="RUB" <?php selected( $pt['currency'] ?? '', 'RUB' ); ?>>RUB</option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-customs-quantity"><?php esc_html_e( 'Quantity', 'shipbg-for-woocommerce' ); ?></label>
					<input type="number" id="shipbg-customs-quantity" name="shipbg_customs_quantity" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="quantity" data-shipbg-no-recalc="1" min="1" value="<?php echo esc_attr( $pt['quantity'] ?? '1' ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg-goods-type"><?php esc_html_e( 'Goods Type', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-goods-type" name="shipbg_goods_type" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="goods_type" data-shipbg-no-recalc="1" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value=""><?php esc_html_e( '— Default —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="GOODS" <?php selected( $pt['goods_type'] ?? '', 'GOODS' ); ?>><?php esc_html_e( 'Goods', 'shipbg-for-woocommerce' ); ?></option>
						<option value="SAMPLE" <?php selected( $pt['goods_type'] ?? '', 'SAMPLE' ); ?>><?php esc_html_e( 'Sample', 'shipbg-for-woocommerce' ); ?></option>
						<option value="DOCUMENTS" <?php selected( $pt['goods_type'] ?? '', 'DOCUMENTS' ); ?>><?php esc_html_e( 'Documents', 'shipbg-for-woocommerce' ); ?></option>
						<option value="GIFT" <?php selected( $pt['goods_type'] ?? '', 'GIFT' ); ?>><?php esc_html_e( 'Gift', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-incoterm"><?php esc_html_e( 'Terms of Delivery', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-incoterm" name="shipbg_incoterm" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="terms_of_delivery" data-shipbg-no-recalc="1" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value=""><?php esc_html_e( '— Default —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="DAP" <?php selected( $pt['terms_of_delivery'] ?? '', 'DAP' ); ?>><?php esc_html_e( 'DAP (Delivered at Place)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="DDP" <?php selected( $pt['terms_of_delivery'] ?? '', 'DDP' ); ?>><?php esc_html_e( 'DDP (Delivered Duty Paid)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="EXW" <?php selected( $pt['terms_of_delivery'] ?? '', 'EXW' ); ?>><?php esc_html_e( 'EXW (Ex Works)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="FCA" <?php selected( $pt['terms_of_delivery'] ?? '', 'FCA' ); ?>><?php esc_html_e( 'FCA (Free Carrier)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="FAS" <?php selected( $pt['terms_of_delivery'] ?? '', 'FAS' ); ?>><?php esc_html_e( 'FAS (Free Alongside Ship)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="FOB" <?php selected( $pt['terms_of_delivery'] ?? '', 'FOB' ); ?>><?php esc_html_e( 'FOB (Free on Board)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="CFR" <?php selected( $pt['terms_of_delivery'] ?? '', 'CFR' ); ?>><?php esc_html_e( 'CFR (Cost and Freight)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="CIF" <?php selected( $pt['terms_of_delivery'] ?? '', 'CIF' ); ?>><?php esc_html_e( 'CIF (Cost, Insurance & Freight)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="CPT" <?php selected( $pt['terms_of_delivery'] ?? '', 'CPT' ); ?>><?php esc_html_e( 'CPT (Carriage Paid To)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="CIP" <?php selected( $pt['terms_of_delivery'] ?? '', 'CIP' ); ?>><?php esc_html_e( 'CIP (Carriage & Insurance Paid)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="DAT" <?php selected( $pt['terms_of_delivery'] ?? '', 'DAT' ); ?>><?php esc_html_e( 'DAT (Delivered at Terminal)', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-regulated-goods"><?php esc_html_e( 'Regulated Goods', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-regulated-goods" name="shipbg_regulated_goods" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="regulated_goods" data-shipbg-no-recalc="1" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value=""><?php esc_html_e( '— None —', 'shipbg-for-woocommerce' ); ?></option>
						<option value="LQ" <?php selected( $pt['regulated_goods'] ?? '', 'LQ' ); ?>><?php esc_html_e( 'LQ — Liquids & Gels (non-flammable)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="FL" <?php selected( $pt['regulated_goods'] ?? '', 'FL' ); ?>><?php esc_html_e( 'FL — Flammable liquids', 'shipbg-for-woocommerce' ); ?></option>
						<option value="BN" <?php selected( $pt['regulated_goods'] ?? '', 'BN' ); ?>><?php esc_html_e( 'BN — Batteries (non-lithium)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="BL" <?php selected( $pt['regulated_goods'] ?? '', 'BL' ); ?>><?php esc_html_e( 'BL — Batteries (lithium)', 'shipbg-for-woocommerce' ); ?></option>
						<option value="AE" <?php selected( $pt['regulated_goods'] ?? '', 'AE' ); ?>><?php esc_html_e( 'AE — Aerosols', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-notify-receiver">
						<input type="checkbox" id="shipbg-notify-receiver" name="shipbg_notify_receiver" data-shipbg-scope="carrier:postone" data-shipbg-key="notify_receiver" data-shipbg-no-recalc="1" <?php checked( ! empty( $pt['notify_receiver'] ) ); ?> <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<?php esc_html_e( 'Notify Receiver', 'shipbg-for-woocommerce' ); ?>
					</label>
				</p>
				<p class="form-field">
					<label for="shipbg-local-vat-number"><?php esc_html_e( 'Local VAT Number', 'shipbg-for-woocommerce' ); ?></label>
					<input type="text" id="shipbg-local-vat-number" name="shipbg_local_vat_number" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="local_vat_number" data-shipbg-no-recalc="1" placeholder="GB123456789" value="<?php echo esc_attr( $pt['local_vat_number'] ?? '' ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
				<p class="form-field">
					<label for="shipbg-external-shipping-cost"><?php esc_html_e( 'External Shipping Cost', 'shipbg-for-woocommerce' ); ?></label>
					<input type="number" id="shipbg-external-shipping-cost" name="shipbg_external_shipping_cost" class="short" data-shipbg-scope="carrier:postone" data-shipbg-key="external_shipping_cost" data-shipbg-no-recalc="1" step="0.01" min="0" value="<?php echo esc_attr( $pt['external_shipping_cost'] ?? '' ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
				</p>
			</div>

		</div>

		<!-- Shipping & Tracking Panel -->
		<?php if ( 'create' !== $state ) : ?>
		<div id="shipbg_shipping_tracking" class="panel woocommerce_options_panel">

			<?php if ( 'draft' === $state ) : ?>
				<!-- Draft state: show shipment info -->
				<div class="options_group">
					<dl class="shipbg-shipment-info">
						<dt><?php esc_html_e( 'Shipment ID', 'shipbg-for-woocommerce' ); ?></dt>
						<dd><code><?php echo esc_html( (string) $shipment['id'] ); ?></code></dd>

					<?php if ( ! empty( $shipment['carrier'] ) ) : ?>
						<dt><?php esc_html_e( 'Carrier', 'shipbg-for-woocommerce' ); ?></dt>
						<dd>
							<?php
							$carrier_name = isset( $carriers[ $shipment['carrier'] ] ) ? $carriers[ $shipment['carrier'] ] : $shipment['carrier'];
							echo esc_html( $carrier_name );
							?>
						</dd>
					<?php endif; ?>
				</dl>
			</div>

		<?php elseif ( 'label_generated' === $state ) : ?>
			<!-- Label Generated state: shipment details, events, return -->
			<div class="options_group">
				<dl class="shipbg-shipment-info">
					<?php if ( ! empty( $shipment['carrier'] ) ) : ?>
						<dt><?php esc_html_e( 'Carrier', 'shipbg-for-woocommerce' ); ?></dt>
						<dd>
							<?php
							$carrier_name = isset( $carriers[ $shipment['carrier'] ] ) ? $carriers[ $shipment['carrier'] ] : $shipment['carrier'];
							echo esc_html( $carrier_name );
							?>
						</dd>
					<?php endif; ?>

					<?php if ( ! empty( $shipment['service_type'] ) ) : ?>
						<dt><?php esc_html_e( 'Service', 'shipbg-for-woocommerce' ); ?></dt>
						<dd>
							<?php
							$service_label = isset( $service_types[ $shipment['service_type'] ] ) ? $service_types[ $shipment['service_type'] ] : $shipment['service_type'];
							echo esc_html( $service_label );
							?>
						</dd>
					<?php endif; ?>

					<?php if ( ! empty( $shipment['rate_amount'] ) ) : ?>
						<dt><?php esc_html_e( 'Rate', 'shipbg-for-woocommerce' ); ?></dt>
						<dd>
							<?php
							$currency = ! empty( $shipment['rate_currency'] ) ? $shipment['rate_currency'] : $order->get_currency();
							echo esc_html( number_format( (float) $shipment['rate_amount'], 2 ) . ' ' . $currency );
							?>
						</dd>
					<?php endif; ?>

				</dl>
			</div>

				<!-- Tracking events -->
				<div class="options_group" id="shipbg-tracking-section">
					<p class="form-field">
						<label>
							<?php esc_html_e( 'Tracking', 'shipbg-for-woocommerce' ); ?>
							<button type="button" class="shipbg-copy-btn" id="shipbg-refresh-tracking"
								style="float: right; font-size: 11px;"
								title="<?php esc_attr_e( 'Refresh', 'shipbg-for-woocommerce' ); ?>">
								&#8635; <?php esc_html_e( 'Refresh', 'shipbg-for-woocommerce' ); ?>
								<span class="spinner shipbg-spinner"></span>
							</button>
						</label>
					</p>
					<?php
					$events      = ! empty( $tracking['events'] ) ? $tracking['events'] : array();
					$event_count = count( $events );
					$events      = array_reverse( $events );
					?>
					<ul class="shipbg-tracking-events" id="shipbg-tracking-events">
						<?php if ( $event_count > 0 ) : ?>
							<?php foreach ( $events as $index => $event ) : ?>
								<?php
								$event_status = isset( $event['status'] ) ? (string) $event['status'] : '';
								$hidden_class = $index >= 3 ? ' shipbg-tracking-hidden' : '';
								$icons        = array(
									'delivered'        => '&#9989;',
									'in_transit'       => '&#128666;',
									'out_for_delivery' => '&#128230;',
									'picked_up'        => '&#128229;',
									'pending'          => '&#9203;',
									'failed'           => '&#10060;',
									'failed_delivery'  => '&#10060;',
									'returned'         => '&#128260;',
									'cancelled'        => '&#128683;',
								);
								$icon         = isset( $icons[ $event_status ] ) ? $icons[ $event_status ] : '&#128204;';
								?>
								<li class="shipbg-tracking-event<?php echo esc_attr( $hidden_class ); ?>">
								<span class="shipbg-tracking-icon"><?php echo esc_html( html_entity_decode( $icon, ENT_QUOTES, 'UTF-8' ) ); ?></span>
									<div class="shipbg-tracking-detail">
										<div class="shipbg-tracking-desc">
											<?php echo esc_html( isset( $event['description'] ) ? $event['description'] : ucwords( str_replace( '_', ' ', $event_status ) ) ); ?>
										</div>
										<div class="shipbg-tracking-meta">
											<?php if ( ! empty( $event['location'] ) ) : ?>
												<?php echo esc_html( $event['location'] ); ?> &middot;
											<?php endif; ?>
											<?php if ( ! empty( $event['occurred_at'] ) ) : ?>
												<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $event['occurred_at'] ) ) ); ?>
											<?php endif; ?>
										</div>
									</div>
								</li>
							<?php endforeach; ?>
						<?php else : ?>
							<li class="shipbg-tracking-event">
								<span class="shipbg-tracking-icon">&#9203;</span>
								<div class="shipbg-tracking-detail">
									<div class="shipbg-tracking-desc"><?php esc_html_e( 'No tracking events yet.', 'shipbg-for-woocommerce' ); ?></div>
								</div>
							</li>
						<?php endif; ?>
					</ul>
					<?php if ( $event_count > 3 ) : ?>
						<button type="button" class="shipbg-tracking-toggle" id="shipbg-toggle-events">
							<?php
							printf(
								/* translators: %d: number of hidden tracking events. */
								esc_html__( 'Show all events (%d)', 'shipbg-for-woocommerce' ),
								(int) $event_count
							);
							?>
						</button>
					<?php endif; ?>
				</div>

				<!-- Return section -->
				<?php if ( $is_delivered && ! $has_return ) : ?>
				<div class="options_group">
					<button type="button" class="shipbg-action-link shipbg-action-link--return" id="shipbg-show-return-form">
						<?php esc_html_e( 'Create Return', 'shipbg-for-woocommerce' ); ?>
					</button>
					<div class="shipbg-return-form" id="shipbg-return-form">
						<p class="form-field">
							<label for="shipbg-return-reason"><?php esc_html_e( 'Return Reason', 'shipbg-for-woocommerce' ); ?> <span class="required">*</span></label>
							<textarea id="shipbg-return-reason" class="short" rows="2" data-shipbg-scope="return" data-shipbg-key="reason" placeholder="<?php esc_attr_e( 'Why is this being returned?', 'shipbg-for-woocommerce' ); ?>" required></textarea>
						</p>
						<p class="form-field">
							<label for="shipbg-return-notes"><?php esc_html_e( 'Notes', 'shipbg-for-woocommerce' ); ?></label>
							<textarea id="shipbg-return-notes" class="short" rows="1" data-shipbg-scope="return" data-shipbg-key="notes" placeholder="<?php esc_attr_e( 'Optional notes', 'shipbg-for-woocommerce' ); ?>"></textarea>
						</p>
						<button type="button" class="button button-primary" id="shipbg-submit-return" style="width: 100%;">
							<?php esc_html_e( 'Submit Return', 'shipbg-for-woocommerce' ); ?>
							<span class="spinner shipbg-spinner"></span>
						</button>
					</div>
					<div class="shipbg-return-info" id="shipbg-return-info">
						<dl class="shipbg-shipment-info">
							<dt><?php esc_html_e( 'Return Tracking', 'shipbg-for-woocommerce' ); ?></dt>
							<dd><code id="shipbg-return-tracking"></code></dd>
						</dl>
						<a href="#" class="button" id="shipbg-return-label-download" target="_blank" rel="noopener noreferrer" style="margin-top: 6px; display: inline-block;">
							<?php esc_html_e( 'Download Return Label', 'shipbg-for-woocommerce' ); ?>
						</a>
					</div>
				</div>
				<?php endif; ?>

				<?php if ( $has_return ) : ?>
				<div class="options_group">
					<dl class="shipbg-shipment-info">
						<dt><?php esc_html_e( 'Return Tracking', 'shipbg-for-woocommerce' ); ?></dt>
						<dd>
							<span class="shipbg-copy-wrap">
								<code><?php echo esc_html( (string) $return['tracking_code'] ); ?></code>
								<button type="button" class="shipbg-copy-btn" id="shipbg-copy-return-tracking" title="<?php esc_attr_e( 'Copy', 'shipbg-for-woocommerce' ); ?>">&#128203;</button>
							</span>
						</dd>
						<dt><?php esc_html_e( 'Status', 'shipbg-for-woocommerce' ); ?></dt>
						<dd><span class="shipbg-status shipbg-status--blue"><?php esc_html_e( 'Return Created', 'shipbg-for-woocommerce' ); ?></span></dd>
					</dl>
					<a href="<?php echo esc_url( rest_url( 'shipbg/v1/returns/' . $return['id'] . '/label' ) ); ?>"
						class="button" target="_blank" rel="noopener noreferrer" style="margin-top: 6px; display: inline-block;">
						<?php esc_html_e( 'Download Return Label', 'shipbg-for-woocommerce' ); ?>
					</a>
				</div>
				<?php endif; ?>

		<?php elseif ( 'cancelled' === $state ) : ?>
			<!-- Cancelled state -->
			<div class="options_group">
				<dl class="shipbg-shipment-info">
					<dt><?php esc_html_e( 'Shipment ID', 'shipbg-for-woocommerce' ); ?></dt>
					<dd><code><?php echo esc_html( (string) $shipment['id'] ); ?></code></dd>

					<?php if ( ! empty( $shipment['carrier'] ) ) : ?>
						<dt><?php esc_html_e( 'Carrier', 'shipbg-for-woocommerce' ); ?></dt>
						<dd>
							<?php
							$carrier_name = isset( $carriers[ $shipment['carrier'] ] ) ? $carriers[ $shipment['carrier'] ] : $shipment['carrier'];
							echo esc_html( $carrier_name );
							?>
						</dd>
					<?php endif; ?>
				</dl>
			</div>

			<?php endif; ?>

		</div>
		<?php endif; ?>

		<div class="clear"></div>
	</div>

	<div class="shipbg-metabox-notices">
		<?php if ( ! empty( $upgrade_notice ) ) : ?>
			<div class="shipbg-notice shipbg-notice--info" style="display: flex; align-items: center; justify-content: space-between;">
				<span><?php echo esc_html( $upgrade_notice['text'] ); ?></span>
				<?php if ( ! empty( $upgrade_notice['manage_url'] ) ) : ?>
					<a href="<?php echo esc_url( $upgrade_notice['manage_url'] ); ?>" target="_blank" rel="noopener noreferrer" style="white-space: nowrap; font-weight: 600;">
						<?php esc_html_e( 'View plans', 'shipbg-for-woocommerce' ); ?> &rarr;
					</a>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</div>

	<!-- Footer Bar -->
	<div class="shipbg-footer-bar">
		<?php
		$applied_rules = \ShipBG\WooCommerce\Services\RateSnapshot::get_applied_rules( $order );
		if ( ! empty( $applied_rules ) ) :
			?>
			<span class="shipbg-applied-rule-pill" style="margin-right: auto; display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; font-size: 12px; border-radius: 12px; background: #f0f6fc; border: 1px solid #c3d4e8; color: #1d2327;">
				<span style="color: #2271b1;">●</span>
				<strong><?php esc_html_e( 'Pricing rule:', 'shipbg-for-woocommerce' ); ?></strong>
				<?php foreach ( $applied_rules as $i => $rule ) : ?>
					<?php
					if ( $i > 0 ) :
						?>
						<span style="color:#646970;">·</span><?php endif; ?>
					<span title="<?php echo esc_attr( $rule['rule_id'] ); ?>">
						<?php echo esc_html( $rule['label'] ); ?>
						<em style="color: #646970; font-style: normal;">(<?php echo esc_html( str_replace( '_', ' ', $rule['action_type'] ) ); ?>)</em>
					</span>
				<?php endforeach; ?>
			</span>
		<?php endif; ?>
		<?php if ( 'create' === $state ) : ?>
			<button type="button" class="button button-primary" id="shipbg-create-shipment"
				<?php echo ! $can_create_shipment ? 'disabled' : ''; ?>>
				<?php esc_html_e( 'Create Shipment', 'shipbg-for-woocommerce' ); ?>
				<span class="spinner shipbg-spinner"></span>
			</button>
			<button type="button" class="button" id="shipbg-calculate-rates-footer">
				<?php esc_html_e( 'Recalculate', 'shipbg-for-woocommerce' ); ?>
				<span class="spinner shipbg-spinner" id="shipbg-rates-spinner-footer"></span>
			</button>
		<?php elseif ( 'draft' === $state ) : ?>
			<?php if ( $is_cancellable ) : ?>
				<button type="button" class="shipbg-action-link" id="shipbg-cancel-shipment" style="margin-right: auto;">
					<?php esc_html_e( 'Cancel Shipment', 'shipbg-for-woocommerce' ); ?>
					<span class="spinner shipbg-spinner"></span>
				</button>
			<?php endif; ?>
			<button type="button" class="button button-primary" id="shipbg-generate-label">
				<?php esc_html_e( 'Generate Label', 'shipbg-for-woocommerce' ); ?>
				<span class="spinner shipbg-spinner"></span>
			</button>

		<?php elseif ( 'label_generated' === $state ) : ?>
			<?php if ( $is_cancellable ) : ?>
				<button type="button" class="shipbg-action-link" id="shipbg-cancel-shipment" style="margin-right: auto;">
					<?php esc_html_e( 'Cancel Shipment', 'shipbg-for-woocommerce' ); ?>
					<span class="spinner shipbg-spinner"></span>
				</button>
			<?php endif; ?>
			<?php
			$label_download_url = wp_nonce_url(
				rest_url( 'shipbg/v1/shipments/' . $shipment['id'] . '/label?download=1' ),
				'wp_rest'
			);
			$label_print_url    = wp_nonce_url(
				rest_url( 'shipbg/v1/shipments/' . $shipment['id'] . '/label?download=1&inline=1' ),
				'wp_rest'
			);
			?>
			<a href="<?php echo esc_url( $label_download_url ); ?>"
				class="button" id="shipbg-download-label" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'Download Label', 'shipbg-for-woocommerce' ); ?>
			</a>
			<a href="<?php echo esc_url( $label_print_url ); ?>"
				class="button button-primary" id="shipbg-print-label" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'Print Label', 'shipbg-for-woocommerce' ); ?>
			</a>
			<?php if ( ! empty( $carrier_admin_url ) ) : ?>
				<a href="<?php echo esc_url( $carrier_admin_url ); ?>"
					class="button" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'View in Carrier Admin', 'shipbg-for-woocommerce' ); ?>
				</a>
			<?php endif; ?>

		<?php elseif ( 'cancelled' === $state ) : ?>
			<button type="button" class="button button-primary" id="shipbg-create-new-shipment">
				<?php esc_html_e( 'Create New Shipment', 'shipbg-for-woocommerce' ); ?>
				<span class="spinner shipbg-spinner"></span>
			</button>

		<?php endif; ?>
	</div>


</div>

<script type="text/html" id="tmpl-shipbg-price-comparison">
	<div class="wc-backbone-modal">
		<div class="wc-backbone-modal-content">
			<section class="wc-backbone-modal-main" role="main">
				<header class="wc-backbone-modal-header">
					<h1><?php esc_html_e( 'Shipping Price Changed', 'shipbg-for-woocommerce' ); ?></h1>
					<button class="modal-close modal-close-link dashicons dashicons-no-alt">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'shipbg-for-woocommerce' ); ?></span>
					</button>
				</header>
				<article>
					<form action="" method="post">
						<table class="widefat" style="margin-bottom: 1em;">
							<tbody>
								<tr>
									<td><strong><?php esc_html_e( 'Current', 'shipbg-for-woocommerce' ); ?></strong></td>
									<td>{{ data.old_price_display }}</td>
								</tr>
								<tr>
									<td><strong><?php esc_html_e( 'New', 'shipbg-for-woocommerce' ); ?></strong></td>
									<td>{{ data.new_price_display }}</td>
								</tr>
								<tr>
									<td><strong><?php esc_html_e( 'Difference', 'shipbg-for-woocommerce' ); ?></strong></td>
									<td><strong>{{ data.delta_display }}</strong></td>
								</tr>
							</tbody>
						</table>

						<# if ( data.show_actions ) { #>
							<fieldset>
								<legend><strong><?php esc_html_e( 'How to handle the price difference:', 'shipbg-for-woocommerce' ); ?></strong></legend>
								<ul style="list-style: none; padding: 0; margin: 0.5em 0;">
									<li><label><input type="radio" name="financial_action" value="update_total" checked="checked" /> <?php esc_html_e( 'Update order total', 'shipbg-for-woocommerce' ); ?></label></li>
									<# if ( data.delta < 0 ) { #>
										<li><label><input type="radio" name="financial_action" value="refund" /> {{ data.refund_label }}</label></li>
										<li><label><input type="radio" name="financial_action" value="credit" /> {{ data.credit_label }}</label></li>
									<# } #>
									<li><label><input type="radio" name="financial_action" value="absorb" /> <?php esc_html_e( 'Absorb (merchant keeps difference)', 'shipbg-for-woocommerce' ); ?></label></li>
								</ul>
							</fieldset>
						<# } else { #>
							<p><em>{{ data.simple_message }}</em></p>
							<input type="hidden" name="financial_action" value="update_total" />
						<# } #>
					</form>
				</article>
				<footer>
					<div class="inner">
						<button id="btn-ok" class="button button-primary button-large"><?php esc_html_e( 'Apply Change', 'shipbg-for-woocommerce' ); ?></button>
					</div>
				</footer>
			</section>
		</div>
	</div>
	<div class="wc-backbone-modal-backdrop modal-close"></div>
</script>
