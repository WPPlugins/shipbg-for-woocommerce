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

	<?php
	$is_create                = ( 'create' === $state );
	$shipbg_office_request    = (string) $order->get_meta( '_shipbg_fallback_office_request', true );
	$shipbg_fallback_point_id = (string) $order->get_meta( '_shipbg_pickup_point_id', true );
	$shipbg_is_fallback       = 'yes' === (string) $order->get_meta( '_shipbg_pickup_fallback', true );
	$shipbg_is_unresolved     = $shipbg_is_fallback && '' === trim( $shipbg_fallback_point_id );

	// Warning: only while the fallback office is still UNRESOLVED.
	if ( $shipbg_is_unresolved ) {
		echo '<div class="notice notice-warning inline shipbg-fallback-office-notice" style="margin:8px 0;padding:8px;">';
		echo '<strong>' . esc_html__( 'Fallback pickup — office not resolved', 'shipbg-for-woocommerce' ) . '</strong><br/>';
		echo esc_html__( 'Select the matching carrier office below before creating the shipment.', 'shipbg-for-woocommerce' );
		echo '</div>';
	}
	?>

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
				<?php
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg-service-type',
						'name'              => 'shipbg_service_type',
						'label'             => esc_html__( 'Service Type', 'shipbg-for-woocommerce' ) . ' <span class="required">*</span>',
						'value'             => (string) ( $defaults['service_type'] ?? '' ),
						'options'           => $service_types,
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'root', 'service_type', $is_create, array( 'required' => 'required' ) ),
					)
				);
				?>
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
			<?php if ( $shipbg_is_fallback && '' !== $shipbg_office_request ) : ?>
			<p class="form-field shipbg-fallback-office-request">
				<label for="shipbg-fallback-office-request"><?php esc_html_e( "Customer's requested office", 'shipbg-for-woocommerce' ); ?></label>
				<textarea id="shipbg-fallback-office-request" rows="2" readonly><?php echo esc_textarea( $shipbg_office_request ); ?></textarea>
			</p>
			<?php endif; ?>
			<p class="form-field">
				<label for="shipbg-pickup-point-select"><?php esc_html_e( 'Pickup Location', 'shipbg-for-woocommerce' ); ?> <span class="required">*</span></label>
				<select id="shipbg-pickup-point-select"
					class="shipbg-pickup-point-search short"
					data-carrier="<?php echo esc_attr( $defaults['carrier'] ?? '' ); ?>"
					data-placeholder="<?php echo esc_attr__( 'Search pickup points…', 'shipbg-for-woocommerce' ); ?>"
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

			<?php
			$shipbg_weight_unit = get_option( 'woocommerce_weight_unit', 'kg' );
			$shipbg_dim_unit    = get_option( 'woocommerce_dimension_unit', 'cm' );
			?>
			<div class="options_group">
				<?php
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-weight',
						'name'              => 'shipbg_weight',
						'type'              => 'number',
						/* translators: %s: weight unit */
						'label'             => sprintf( esc_html__( 'Weight (%s)', 'shipbg-for-woocommerce' ), esc_html( $shipbg_weight_unit ) ) . ' <span class="required">*</span>',
						'value'             => (string) $defaults['weight'],
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'parcel',
							'weight',
							$is_create,
							array(
								'step'     => '0.01',
								'min'      => '0.01',
								'required' => 'required',
							)
						),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-count',
						'name'              => 'shipbg_count',
						'type'              => 'number',
						'label'             => esc_html__( 'Count', 'shipbg-for-woocommerce' ),
						'value'             => (string) $defaults['count'],
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'parcel',
							'count',
							$is_create,
							array(
								'min' => '1',
								'max' => '100',
							)
						),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-length',
						'name'              => 'shipbg_length',
						'type'              => 'number',
						/* translators: %s: dimension unit */
						'label'             => sprintf( esc_html__( 'Length (%s)', 'shipbg-for-woocommerce' ), esc_html( $shipbg_dim_unit ) ),
						'value'             => (string) $defaults['length'],
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'parcel',
							'length',
							$is_create,
							array(
								'step' => '0.1',
								'min'  => '0',
							)
						),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-width',
						'name'              => 'shipbg_width',
						'type'              => 'number',
						/* translators: %s: dimension unit */
						'label'             => sprintf( esc_html__( 'Width (%s)', 'shipbg-for-woocommerce' ), esc_html( $shipbg_dim_unit ) ),
						'value'             => (string) $defaults['width'],
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'parcel',
							'width',
							$is_create,
							array(
								'step' => '0.1',
								'min'  => '0',
							)
						),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-height',
						'name'              => 'shipbg_height',
						'type'              => 'number',
						/* translators: %s: dimension unit */
						'label'             => sprintf( esc_html__( 'Height (%s)', 'shipbg-for-woocommerce' ), esc_html( $shipbg_dim_unit ) ),
						'value'             => (string) $defaults['height'],
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'parcel',
							'height',
							$is_create,
							array(
								'step' => '0.1',
								'min'  => '0',
							)
						),
					)
				);
				?>
			</div>

			<div class="options_group">
				<?php
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-cod-amount',
						'name'              => 'shipbg_cod_amount',
						'type'              => 'number',
						'label'             => esc_html__( 'COD Amount', 'shipbg-for-woocommerce' ),
						'value'             => (string) $defaults['cod_amount'],
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'options',
							'cod_amount',
							$is_create,
							array(
								'step' => '0.01',
								'min'  => '0',
							)
						),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-declared-value',
						'name'              => 'shipbg_declared_value',
						'type'              => 'number',
						'label'             => esc_html__( 'Declared Value', 'shipbg-for-woocommerce' ),
						'value'             => (string) $defaults['declared_value'],
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'options',
							'declared_value',
							$is_create,
							array(
								'step' => '0.01',
								'min'  => '0',
							)
						),
					)
				);
				woocommerce_wp_checkbox(
					array(
						'id'                => 'shipbg-fragile',
						'name'              => 'shipbg_fragile',
						'label'             => esc_html__( 'Fragile', 'shipbg-for-woocommerce' ),
						'value'             => ! empty( $defaults['fragile'] ) ? '1' : '',
						'cbvalue'           => '1',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'options', 'fragile', $is_create ),
					)
				);
				woocommerce_wp_textarea_input(
					array(
						'id'                => 'shipbg-note',
						'name'              => 'shipbg_note',
						'label'             => esc_html__( 'Note', 'shipbg-for-woocommerce' ),
						'value'             => (string) $defaults['note'],
						'rows'              => 2,
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'options', 'note', $is_create ),
					)
				);
				?>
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
				<?php
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-receiver-vat-number',
						'name'              => 'shipbg_receiver_vat_number',
						'label'             => esc_html__( 'Receiver VAT Number', 'shipbg-for-woocommerce' ),
						'placeholder'       => 'BG205037136',
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:postone', 'receiver_vat_number', $is_create, array( 'data-shipbg-no-recalc' => '1' ) ),
					)
				);
				?>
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
				<?php
				$speedy_payer_options = array(
					''          => __( '— Default —', 'shipbg-for-woocommerce' ),
					'SENDER'    => __( 'Sender', 'shipbg-for-woocommerce' ),
					'RECIPIENT' => __( 'Recipient', 'shipbg-for-woocommerce' ),
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg-speedy-payer',
						'name'              => 'shipbg_speedy_payer',
						'label'             => esc_html__( 'Courier Service Payer', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $speedy_defaults['payer'] ?? '' ),
						'options'           => $speedy_payer_options,
						'class'             => 'short',
						'description'       => esc_html__( 'Who pays the shipping fee.', 'shipbg-for-woocommerce' ),
						'desc_tip'          => false,
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'payer', $is_create ),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg-speedy-cod-payer',
						'name'              => 'shipbg_speedy_cod_payer',
						'label'             => esc_html__( 'COD Fee Payer', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $speedy_defaults['cod_payer'] ?? '' ),
						'options'           => $speedy_payer_options,
						'class'             => 'short',
						'description'       => esc_html__( 'Who pays the cash-on-delivery commission.', 'shipbg-for-woocommerce' ),
						'desc_tip'          => false,
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'cod_payer', $is_create ),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg-speedy-declared-value-payer',
						'name'              => 'shipbg_speedy_declared_value_payer',
						'label'             => esc_html__( 'Insurance Payer', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $speedy_defaults['declared_value_payer'] ?? '' ),
						'options'           => $speedy_payer_options,
						'class'             => 'short',
						'description'       => esc_html__( 'Who pays the declared-value insurance premium.', 'shipbg-for-woocommerce' ),
						'desc_tip'          => false,
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'declared_value_payer', $is_create ),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg-speedy-cod-type',
						'name'              => 'shipbg_speedy_cod_processing_type',
						'label'             => esc_html__( 'COD Processing', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $speedy_defaults['cod_processing_type'] ?? '' ),
						'options'           => array(
							''                      => __( '— Default —', 'shipbg-for-woocommerce' ),
							'CASH'                  => 'CASH',
							'POSTAL_MONEY_TRANSFER' => 'POSTAL_MONEY_TRANSFER',
						),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'cod_processing_type', $is_create ),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg-speedy-obp',
						'name'              => 'shipbg_speedy_obp_option',
						'label'             => esc_html__( 'Open Before Pay', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $speedy_defaults['obp_option'] ?? '' ),
						'options'           => array(
							''     => __( '— Default —', 'shipbg-for-woocommerce' ),
							'OPEN' => 'OPEN',
							'TEST' => 'TEST',
						),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'obp_option', $is_create ),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg-speedy-package',
						'name'              => 'shipbg_speedy_package_type',
						'label'             => esc_html__( 'Package Type', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $speedy_defaults['default_package_type'] ?? '' ),
						'options'           => array(
							''         => __( '— Default —', 'shipbg-for-woocommerce' ),
							'BOX'      => __( 'Box', 'shipbg-for-woocommerce' ),
							'ENVELOPE' => __( 'Envelope', 'shipbg-for-woocommerce' ),
							'PALLET'   => __( 'Pallet', 'shipbg-for-woocommerce' ),
						),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'package_type', $is_create ),
					)
				);
				?>
				<?php
				woocommerce_wp_checkbox(
					array(
						'id'                => 'shipbg-speedy-saturday',
						'name'              => 'shipbg_speedy_saturday_delivery',
						'label'             => esc_html__( 'Saturday Delivery', 'shipbg-for-woocommerce' ),
						'value'             => ! empty( $speedy_defaults['saturday_delivery'] ) ? '1' : '',
						'cbvalue'           => '1',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'saturday_delivery', $is_create ),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-speedy-ref1',
						'label'             => esc_html__( 'Order Reference (ref1)', 'shipbg-for-woocommerce' ),
						'value'             => (string) $order->get_order_number(),
						'class'             => 'widefat',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'ref1', $is_create ),
					)
				);
				woocommerce_wp_checkbox(
					array(
						'id'                => 'shipbg-speedy-include-shipping-price',
						'label'             => esc_html__( 'Include shipping price in COD', 'shipbg-for-woocommerce' ),
						'value'             => ! empty( $speedy_defaults['include_shipping_price'] ) ? '1' : '',
						'cbvalue'           => '1',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'include_shipping_price', $is_create ),
					)
				);
				woocommerce_wp_checkbox(
					array(
						'id'                => 'shipbg-speedy-card-payment-forbidden',
						'label'             => esc_html__( 'Forbid card payment', 'shipbg-for-woocommerce' ),
						'value'             => ! empty( $speedy_defaults['card_payment_forbidden'] ) ? '1' : '',
						'cbvalue'           => '1',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'card_payment_forbidden', $is_create ),
					)
				);
				woocommerce_wp_checkbox(
					array(
						'id'                => 'shipbg-speedy-delivery-to-floor',
						'label'             => esc_html__( 'Delivery to floor', 'shipbg-for-woocommerce' ),
						'value'             => ! empty( $speedy_defaults['delivery_to_floor'] ) ? '1' : '',
						'cbvalue'           => '1',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'delivery_to_floor', $is_create ),
					)
				);
				$ftd_raw  = $speedy_defaults['default_fixed_time_delivery'] ?? '';
				$ftd_hhmm = '';
				if ( '' !== $ftd_raw && is_numeric( $ftd_raw ) ) {
					$ftd_int = (int) $ftd_raw;
					if ( $ftd_int > 0 && $ftd_int <= 2359 ) {
						$ftd_hhmm = sprintf( '%02d:%02d', intdiv( $ftd_int, 100 ), $ftd_int % 100 );
					}
				}
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-speedy-fixed-time-delivery',
						'type'              => 'time',
						'label'             => esc_html__( 'Fixed time delivery', 'shipbg-for-woocommerce' ),
						'value'             => $ftd_hhmm,
						'class'             => 'short',
						'description'       => esc_html__( 'Optional. Leave empty for no fixed delivery time.', 'shipbg-for-woocommerce' ),
						'desc_tip'          => false,
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'fixed_time_delivery', $is_create ),
					)
				);
				?>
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
			<?php
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg_econt_payment_side',
						'name'              => 'shipbg_econt_payment_side',
						'label'             => esc_html__( 'Payment Side', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $econt_defaults['payment_side'] ?? '' ),
						'options'           => array(
							''         => __( '— Default —', 'shipbg-for-woocommerce' ),
							'SENDER'   => __( 'Sender pays', 'shipbg-for-woocommerce' ),
							'RECEIVER' => __( 'Receiver pays', 'shipbg-for-woocommerce' ),
						),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:econt', 'payment_side', $is_create ),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg_econt_payment_method',
						'name'              => 'shipbg_econt_payment_method',
						'label'             => esc_html__( 'Payment Method', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $econt_defaults['payment_method'] ?? '' ),
						'options'           => array(
							''        => __( '— Default —', 'shipbg-for-woocommerce' ),
							'cash'    => __( 'Cash', 'shipbg-for-woocommerce' ),
							'credit'  => __( 'Credit', 'shipbg-for-woocommerce' ),
							'voucher' => __( 'Voucher (sender only)', 'shipbg-for-woocommerce' ),
						),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:econt', 'payment_method', $is_create ),
					)
				);
				woocommerce_wp_checkbox(
					array(
						'id'                => 'shipbg_econt_sms_notification',
						'name'              => 'shipbg_econt_sms_notification',
						'label'             => esc_html__( 'SMS notification to receiver', 'shipbg-for-woocommerce' ),
						'value'             => ! empty( $econt_defaults['sms_notification'] ) ? '1' : '',
						'cbvalue'           => '1',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:econt', 'sms_notification', $is_create ),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg_econt_delivery_time',
						'name'              => 'shipbg_econt_delivery_time',
						'type'              => 'datetime-local',
						'label'             => esc_html__( 'Delivery Time Window', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $econt_defaults['delivery_time'] ?? '' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:econt', 'delivery_time', $is_create ),
					)
				);
				woocommerce_wp_checkbox(
					array(
						'id'                => 'shipbg_econt_partial_delivery',
						'name'              => 'shipbg_econt_partial_delivery',
						'label'             => esc_html__( 'Allow partial delivery', 'shipbg-for-woocommerce' ),
						'value'             => ! empty( $econt_defaults['partial_delivery'] ) ? '1' : '',
						'cbvalue'           => '1',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:econt', 'partial_delivery', $is_create ),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg_econt_pay_after',
						'name'              => 'shipbg_econt_pay_after',
						'label'             => esc_html__( 'Pay After', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $econt_defaults['pay_after'] ?? '' ),
						'options'           => array(
							''       => __( 'None', 'shipbg-for-woocommerce' ),
							'accept' => __( 'Inspect before paying', 'shipbg-for-woocommerce' ),
							'test'   => __( 'Test before paying', 'shipbg-for-woocommerce' ),
						),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:econt', 'pay_after', $is_create ),
					)
				);
				?>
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
				<?php
				woocommerce_wp_checkbox(
					array(
						'id'                => 'shipbg_econt_include_shipping_in_cod',
						'name'              => 'shipbg_econt_include_shipping_in_cod',
						'label'             => esc_html__( 'Include shipping cost in COD amount', 'shipbg-for-woocommerce' ),
						'value'             => ( ! isset( $econt_defaults['include_shipping_in_cod'] ) || ! empty( $econt_defaults['include_shipping_in_cod'] ) ) ? '1' : '',
						'cbvalue'           => '1',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:econt', 'include_shipping_in_cod', $is_create ),
					)
				);
				woocommerce_wp_checkbox(
					array(
						'id'                => 'shipbg_econt_delivery_to_floor',
						'name'              => 'shipbg_econt_delivery_to_floor',
						'label'             => esc_html__( 'Delivery to floor', 'shipbg-for-woocommerce' ),
						'value'             => ! empty( $econt_defaults['delivery_to_floor'] ) ? '1' : '',
						'cbvalue'           => '1',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:econt', 'delivery_to_floor', $is_create ),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg_econt_holiday_delivery_day',
						'name'              => 'shipbg_econt_holiday_delivery_day',
						'label'             => esc_html__( 'Holiday Delivery', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $econt_defaults['holiday_delivery_day'] ?? 'workday' ),
						'options'           => array(
							'workday' => __( 'Workday', 'shipbg-for-woocommerce' ),
							'halfday' => __( 'Half-workday', 'shipbg-for-woocommerce' ),
							'holiday' => __( 'Holiday', 'shipbg-for-woocommerce' ),
						),
						'class'             => 'short',
						'description'       => esc_html__( 'Which kind of day the recipient prefers for delivery.', 'shipbg-for-woocommerce' ),
						'desc_tip'          => false,
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:econt', 'holiday_delivery_day', $is_create ),
					)
				);
				?>
			</div>

		<!-- Pigeon Options (shown when Pigeon carrier selected) -->
		<?php $pigeon_defaults = isset( $defaults['pigeon_defaults'] ) && is_array( $defaults['pigeon_defaults'] ) ? $defaults['pigeon_defaults'] : array(); ?>
		<div id="shipbg-pigeon-section" class="options_group" style="display:none;">
			<?php
			woocommerce_wp_select(
				array(
					'id'                => 'shipbg_pigeon_who_pays',
					'name'              => 'shipbg_pigeon_who_pays',
					'label'             => esc_html__( 'Who Pays', 'shipbg-for-woocommerce' ),
					'value'             => (string) ( $pigeon_defaults['who_pays'] ?? 'sender' ),
					'options'           => array(
						'sender'   => __( 'Sender', 'shipbg-for-woocommerce' ),
						'receiver' => __( 'Receiver', 'shipbg-for-woocommerce' ),
					),
					'class'             => 'short',
					'description'       => esc_html__( 'Who pays the courier service fee.', 'shipbg-for-woocommerce' ),
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:pigeon', 'who_pays', $is_create ),
				)
			);
			woocommerce_wp_select(
				array(
					'id'                => 'shipbg_pigeon_pay_after',
					'name'              => 'shipbg_pigeon_pay_after',
					'label'             => esc_html__( 'Pay After', 'shipbg-for-woocommerce' ),
					'value'             => (string) ( $pigeon_defaults['pay_after'] ?? '' ),
					'options'           => array(
						''       => __( 'None', 'shipbg-for-woocommerce' ),
						'accept' => __( 'Inspect before paying', 'shipbg-for-woocommerce' ),
						'test'   => __( 'Test before paying', 'shipbg-for-woocommerce' ),
					),
					'class'             => 'short',
					'description'       => esc_html__( 'Let the recipient inspect or test the parcel before paying (open before payment).', 'shipbg-for-woocommerce' ),
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:pigeon', 'pay_after', $is_create ),
				)
			);
			woocommerce_wp_checkbox(
				array(
					'id'                => 'shipbg_pigeon_cod_card_fee',
					'name'              => 'shipbg_pigeon_cod_card_fee',
					'label'             => esc_html__( 'Allow COD card payment', 'shipbg-for-woocommerce' ),
					'value'             => ! empty( $pigeon_defaults['cod_card_fee'] ) ? '1' : '',
					'cbvalue'           => '1',
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:pigeon', 'service_codes.cod_card_fee', $is_create ),
				)
			);
			woocommerce_wp_checkbox(
				array(
					'id'                => 'shipbg_pigeon_return_receipt',
					'name'              => 'shipbg_pigeon_return_receipt',
					'label'             => esc_html__( 'Return receipt (electronic)', 'shipbg-for-woocommerce' ),
					'value'             => ! empty( $pigeon_defaults['return_receipt'] ) ? '1' : '',
					'cbvalue'           => '1',
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:pigeon', 'service_codes.return_receipt', $is_create ),
				)
			);
			woocommerce_wp_checkbox(
				array(
					'id'                => 'shipbg_pigeon_return_at_my_expense',
					'name'              => 'shipbg_pigeon_return_at_my_expense',
					'label'             => esc_html__( 'Return at my expense', 'shipbg-for-woocommerce' ),
					'value'             => ! empty( $pigeon_defaults['return_at_my_expense'] ) ? '1' : '',
					'cbvalue'           => '1',
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:pigeon', 'return_at_my_expense', $is_create ),
				)
			);
			?>
		</div>

		<!-- Sameday Options (shown when Sameday carrier selected) -->
		<?php $sameday_defaults = isset( $defaults['sameday_defaults'] ) && is_array( $defaults['sameday_defaults'] ) ? $defaults['sameday_defaults'] : array(); ?>
		<div id="shipbg-sameday-section" class="options_group" style="display:none;">
			<?php
			woocommerce_wp_text_input(
				array(
					'id'                => 'shipbg-sameday-observation',
					'label'             => esc_html__( 'Driver Observation', 'shipbg-for-woocommerce' ),
					'value'             => (string) ( $sameday_defaults['observation'] ?? '' ),
					'class'             => 'widefat',
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:sameday', 'order.observation', $is_create, array( 'maxlength' => '250' ) ),
				)
			);
			woocommerce_wp_text_input(
				array(
					'id'                => 'shipbg-sameday-client-ref',
					'label'             => esc_html__( 'Internal Reference', 'shipbg-for-woocommerce' ),
					'value'             => (string) ( $sameday_defaults['client_internal_reference'] ?? '' ),
					'class'             => 'short',
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:sameday', 'order.client_internal_reference', $is_create ),
				)
			);
			woocommerce_wp_text_input(
				array(
					'id'                => 'shipbg-sameday-cod-returns',
					'type'              => 'number',
					'label'             => esc_html__( 'COD on Returns', 'shipbg-for-woocommerce' ),
					'value'             => (string) ( $sameday_defaults['cash_on_delivery_returns'] ?? '' ),
					'class'             => 'short',
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
						'carrier:sameday',
						'order.cash_on_delivery_returns',
						$is_create,
						array(
							'min'  => '0',
							'step' => '1',
						)
					),
				)
			);
			woocommerce_wp_text_input(
				array(
					'id'                => 'shipbg-sameday-insured-value',
					'type'              => 'number',
					'label'             => esc_html__( 'Insured Value', 'shipbg-for-woocommerce' ),
					'value'             => (string) ( $sameday_defaults['insured_value'] ?? '' ),
					'class'             => 'short',
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
						'carrier:sameday',
						'order.insured_value',
						$is_create,
						array(
							'min'  => '0',
							'step' => '0.01',
						)
					),
				)
			);
			woocommerce_wp_text_input(
				array(
					'id'                => 'shipbg-sameday-third-party',
					'type'              => 'number',
					'label'             => esc_html__( 'Third-party Pickup', 'shipbg-for-woocommerce' ),
					'value'             => (string) ( $sameday_defaults['third_party_pickup'] ?? '' ),
					'placeholder'       => '0',
					'class'             => 'short',
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
						'carrier:sameday',
						'order.third_party_pickup',
						$is_create,
						array(
							'min'  => '0',
							'step' => '1',
						)
					),
				)
			);
			woocommerce_wp_text_input(
				array(
					'id'                => 'shipbg-sameday-locker-last-mile',
					'label'             => esc_html__( 'Last-mile Locker ID', 'shipbg-for-woocommerce' ),
					'value'             => (string) ( $sameday_defaults['locker_last_mile'] ?? '' ),
					'class'             => 'short',
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:sameday', 'order.locker_last_mile', $is_create ),
				)
			);
			?>
		</div>

		<!-- PostOne / Customs Options (shown when PostOne carrier selected) -->
		<?php $pt = $defaults['postone_defaults'] ?? array(); ?>
		<div id="shipbg-customs-section" class="options_group" style="display:none;">
			<?php
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-postone-content',
						'name'              => 'shipbg_postone_content',
						'label'             => esc_html__( 'Shipment Content Description', 'shipbg-for-woocommerce' ),
						'placeholder'       => 'e.g. Cosmetic Products',
						'value'             => (string) ( $pt['default_content'] ?? '' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:postone', 'content', $is_create, array( 'data-shipbg-no-recalc' => '1' ) ),
					)
				);
				?>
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
			<?php
				$postone_no_recalc = array( 'data-shipbg-no-recalc' => '1' );
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-receiver-vat',
						'name'              => 'shipbg_receiver_vat_number',
						'label'             => esc_html__( 'Receiver VAT Number', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $pt['receiver_vat_number'] ?? '' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:postone', 'receiver_vat_number', $is_create, $postone_no_recalc ),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-origin-country',
						'name'              => 'shipbg_origin_country',
						'label'             => esc_html__( 'Country of Origin', 'shipbg-for-woocommerce' ),
						'placeholder'       => 'BG',
						'value'             => (string) ( $pt['origin_country'] ?? '' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:postone',
							'origin_country',
							$is_create,
							array(
								'data-shipbg-no-recalc' => '1',
								'maxlength'             => '2',
							)
						),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-unit-value',
						'name'              => 'shipbg_unit_value',
						'type'              => 'number',
						'label'             => esc_html__( 'Unit Value', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $pt['unit_value'] ?? '' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:postone',
							'unit_value',
							$is_create,
							array(
								'data-shipbg-no-recalc' => '1',
								'step'                  => '0.01',
							)
						),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg-currency',
						'name'              => 'shipbg_currency',
						'label'             => esc_html__( 'Unit Value Currency', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $pt['currency'] ?? '' ),
						'options'           => array(
							''    => __( '— Default (EUR) —', 'shipbg-for-woocommerce' ),
							'EUR' => 'EUR',
							'BGN' => 'BGN',
							'USD' => 'USD',
							'GBP' => 'GBP',
							'CHF' => 'CHF',
							'JPY' => 'JPY',
							'RUB' => 'RUB',
						),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:postone', 'currency', $is_create, $postone_no_recalc ),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-customs-quantity',
						'name'              => 'shipbg_customs_quantity',
						'type'              => 'number',
						'label'             => esc_html__( 'Quantity', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $pt['quantity'] ?? '1' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:postone',
							'quantity',
							$is_create,
							array(
								'data-shipbg-no-recalc' => '1',
								'min'                   => '1',
							)
						),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg-goods-type',
						'name'              => 'shipbg_goods_type',
						'label'             => esc_html__( 'Goods Type', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $pt['goods_type'] ?? '' ),
						'options'           => array(
							''          => __( '— Default —', 'shipbg-for-woocommerce' ),
							'GOODS'     => __( 'Goods', 'shipbg-for-woocommerce' ),
							'SAMPLE'    => __( 'Sample', 'shipbg-for-woocommerce' ),
							'DOCUMENTS' => __( 'Documents', 'shipbg-for-woocommerce' ),
							'GIFT'      => __( 'Gift', 'shipbg-for-woocommerce' ),
						),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:postone', 'goods_type', $is_create, $postone_no_recalc ),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg-incoterm',
						'name'              => 'shipbg_incoterm',
						'label'             => esc_html__( 'Terms of Delivery', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $pt['terms_of_delivery'] ?? '' ),
						'options'           => array(
							''    => __( '— Default —', 'shipbg-for-woocommerce' ),
							'DAP' => __( 'DAP (Delivered at Place)', 'shipbg-for-woocommerce' ),
							'DDP' => __( 'DDP (Delivered Duty Paid)', 'shipbg-for-woocommerce' ),
							'EXW' => __( 'EXW (Ex Works)', 'shipbg-for-woocommerce' ),
							'FCA' => __( 'FCA (Free Carrier)', 'shipbg-for-woocommerce' ),
							'FAS' => __( 'FAS (Free Alongside Ship)', 'shipbg-for-woocommerce' ),
							'FOB' => __( 'FOB (Free on Board)', 'shipbg-for-woocommerce' ),
							'CFR' => __( 'CFR (Cost and Freight)', 'shipbg-for-woocommerce' ),
							'CIF' => __( 'CIF (Cost, Insurance & Freight)', 'shipbg-for-woocommerce' ),
							'CPT' => __( 'CPT (Carriage Paid To)', 'shipbg-for-woocommerce' ),
							'CIP' => __( 'CIP (Carriage & Insurance Paid)', 'shipbg-for-woocommerce' ),
							'DAT' => __( 'DAT (Delivered at Terminal)', 'shipbg-for-woocommerce' ),
						),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:postone', 'terms_of_delivery', $is_create, $postone_no_recalc ),
					)
				);
				woocommerce_wp_select(
					array(
						'id'                => 'shipbg-regulated-goods',
						'name'              => 'shipbg_regulated_goods',
						'label'             => esc_html__( 'Regulated Goods', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $pt['regulated_goods'] ?? '' ),
						'options'           => array(
							''   => __( '— None —', 'shipbg-for-woocommerce' ),
							'LQ' => __( 'LQ — Liquids & Gels (non-flammable)', 'shipbg-for-woocommerce' ),
							'FL' => __( 'FL — Flammable liquids', 'shipbg-for-woocommerce' ),
							'BN' => __( 'BN — Batteries (non-lithium)', 'shipbg-for-woocommerce' ),
							'BL' => __( 'BL — Batteries (lithium)', 'shipbg-for-woocommerce' ),
							'AE' => __( 'AE — Aerosols', 'shipbg-for-woocommerce' ),
						),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:postone', 'regulated_goods', $is_create, $postone_no_recalc ),
					)
				);
				woocommerce_wp_checkbox(
					array(
						'id'                => 'shipbg-notify-receiver',
						'name'              => 'shipbg_notify_receiver',
						'label'             => esc_html__( 'Notify Receiver', 'shipbg-for-woocommerce' ),
						'value'             => ! empty( $pt['notify_receiver'] ) ? '1' : '',
						'cbvalue'           => '1',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:postone', 'notify_receiver', $is_create, $postone_no_recalc ),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-local-vat-number',
						'name'              => 'shipbg_local_vat_number',
						'label'             => esc_html__( 'Local VAT Number', 'shipbg-for-woocommerce' ),
						'placeholder'       => 'GB123456789',
						'value'             => (string) ( $pt['local_vat_number'] ?? '' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:postone', 'local_vat_number', $is_create, $postone_no_recalc ),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-external-shipping-cost',
						'name'              => 'shipbg_external_shipping_cost',
						'type'              => 'number',
						'label'             => esc_html__( 'External Shipping Cost', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $pt['external_shipping_cost'] ?? '' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:postone',
							'external_shipping_cost',
							$is_create,
							array(
								'data-shipbg-no-recalc' => '1',
								'step'                  => '0.01',
								'min'                   => '0',
							)
						),
					)
				);
				?>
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
							// _shipbg_rate_amount is stored in minor units (cents); display as major.
							echo esc_html( number_format( (float) $shipment['rate_amount'] / 100, 2 ) . ' ' . $currency );
							?>
						</dd>
					<?php endif; ?>

				</dl>
			</div>

				<!-- Tracking events -->
				<div class="options_group" id="shipbg-tracking-section">
					<div class="shipbg-tracking-header">
						<h4 class="shipbg-tracking-title"><?php esc_html_e( 'Tracking', 'shipbg-for-woocommerce' ); ?></h4>
						<button type="button" class="button button-small shipbg-refresh-btn" id="shipbg-refresh-tracking"
							title="<?php esc_attr_e( 'Refresh', 'shipbg-for-woocommerce' ); ?>">
							<span class="dashicons dashicons-update" aria-hidden="true"></span>
							<?php esc_html_e( 'Refresh', 'shipbg-for-woocommerce' ); ?>
							<span class="spinner shipbg-spinner"></span>
						</button>
					</div>
					<?php
					$events      = ! empty( $tracking['events'] ) ? $tracking['events'] : array();
					$event_count = count( $events );
					$events      = array_reverse( $events );
					/**
					 * Map a tracking status to a Dashicon name for native WP styling.
					 *
					 * @param string $status Tracking status slug.
					 * @return string Dashicon name without the `dashicons-` prefix.
					 */
					$shipbg_track_icon = static function ( string $status ): string {
						$map = array(
							'delivered'        => 'yes-alt',
							'out_for_delivery' => 'car',
							'in_transit'       => 'arrow-right-alt2',
							'picked_up'        => 'archive',
							'accepted'         => 'marker',
							'failed_delivery'  => 'warning',
							'returned'         => 'undo',
							'cancelled'        => 'dismiss',
						);

						return isset( $map[ $status ] ) ? $map[ $status ] : 'marker';
					};
	?>
					<ul class="shipbg-tracking-events" id="shipbg-tracking-events">
						<?php if ( $event_count > 0 ) : ?>
							<?php foreach ( $events as $index => $event ) : ?>
								<?php
								$event_status = isset( $event['status'] ) ? (string) $event['status'] : '';
								$hidden_class = $index >= 3 ? ' shipbg-tracking-hidden' : '';
								?>
								<li class="shipbg-tracking-event<?php echo esc_attr( $hidden_class ); ?>">
									<span class="dashicons dashicons-<?php echo esc_attr( $shipbg_track_icon( $event_status ) ); ?> shipbg-tracking-icon shipbg-tracking-icon--<?php echo esc_attr( $event_status ); ?>" aria-hidden="true"></span>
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
							<li class="shipbg-tracking-event shipbg-tracking-event--empty">
								<span class="dashicons dashicons-clock shipbg-tracking-icon" aria-hidden="true"></span>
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

	<?php require __DIR__ . '/address-fix-modal.php'; ?>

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
