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
 * @var array     $declared_value_applies Carrier slug => whether Declared Value applies, or the field condition that decides it; empty when the backend does not say (#610).
 * @var bool      $editable_cod_enabled Whether manual COD amounts are enabled for this integration.
 * @var bool      $cod_preview_enabled Whether the form shows the COD amount ShipBG would send (cod_amount_preview).
 * @var bool      $payer_locked Whether there is nothing to collect on delivery (transport payer locked to the sender).
 * @var bool      $pricing_rule_rate Whether the stored quote was priced by a pricing rule (locks only `transport_payer` fields to the sender).
 * @var string    $editable_cod_error Feature lookup error shown to the merchant.
 * @var bool      $speedy_fiscal_receipt_enabled Whether the backend enabled the Speedy fiscal receipt for this integration.
 * @var string    $speedy_fiscal_receipt_error Speedy fiscal receipt feature lookup error shown to the merchant.
 * @var array     $shipment Shipment data (id, tracking_code, label_url, carrier, service_type, status, rate_amount, rate_currency, cod_display).
 * @var array      $tracking       Tracking data (events, status).
 * @var array      $return         Return data (id, tracking_code, label_url).
 * @var array|null $upgrade_notice Upgrade notice data (level, text, manage_url) or null.
 */

use ShipBG\WooCommerce\Internal\TrackingDateFormatter;

defined( 'ABSPATH' ) || exit;

$service_types = \ShipBG\WooCommerce\Shipping\ServiceType::labels();

// Reasoning lives with the constant. The cancel link is additionally gated to
// the draft/label_generated states below, so a shipment must exist here.
$non_cancellable_statuses = \ShipBG\WooCommerce\Services\ShipmentService::NON_CANCELLABLE_STATUSES;

// Effective tracking status.
$effective_status       = ! empty( $tracking['status'] ) ? $tracking['status'] : ( ! empty( $shipment['status'] ) ? $shipment['status'] : '' );
$tracking_status_labels = isset( $tracking['labels'] ) && is_array( $tracking['labels'] ) ? $tracking['labels'] : array();
$is_cancellable         = ! in_array( $effective_status, $non_cancellable_statuses, true );
$has_return             = ! empty( $return['id'] );
$current_shipping       = 0;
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
	data-carrier-name="<?php echo esc_attr( (string) ( $carriers[ $shipment['carrier'] ?? '' ] ?? ( $shipment['carrier'] ?? '' ) ) ); ?>"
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
								// "Test" as in the setup wizard's environment choice.
								$suffix = ' — ' . __( 'Test', 'shipbg-for-woocommerce' );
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
				if ( ! empty( $service_select ) ) {
					// Holds the customer's service; order-metabox.js lists the others as soon as the box is ready.
					woocommerce_wp_select(
						array(
							'id'                => 'shipbg-service',
							'name'              => 'shipbg_service',
							'label'             => esc_html__( 'Service', 'shipbg-for-woocommerce' ) . ' <span class="required">*</span>',
							'value'             => (string) ( $defaults['service_code'] ?? '' ),
							'options'           => array_column( $service_options ?? array(), 'label', 'value' ),
							'class'             => 'short',
							'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'root', 'service', $is_create, array( 'required' => 'required' ) ),
						)
					);
				}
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
						'type'              => 'text',
						/* translators: %s: weight unit */
						'label'             => sprintf( esc_html__( 'Weight (%s)', 'shipbg-for-woocommerce' ), esc_html( $shipbg_weight_unit ) ) . ' <span class="required">*</span>',
						'value'             => \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $defaults['weight'] ) ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'parcel',
							'weight',
							$is_create,
							array(
								'inputmode'    => 'decimal',
								'autocomplete' => 'off',
								'required'     => 'required',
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
						'type'              => 'text',
						/* translators: %s: dimension unit */
						'label'             => sprintf( esc_html__( 'Length (%s)', 'shipbg-for-woocommerce' ), esc_html( $shipbg_dim_unit ) ),
						'value'             => \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $defaults['length'] ) ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'parcel',
							'length',
							$is_create,
							array(
								'inputmode'    => 'decimal',
								'autocomplete' => 'off',
							)
						),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-width',
						'name'              => 'shipbg_width',
						'type'              => 'text',
						/* translators: %s: dimension unit */
						'label'             => sprintf( esc_html__( 'Width (%s)', 'shipbg-for-woocommerce' ), esc_html( $shipbg_dim_unit ) ),
						'value'             => \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $defaults['width'] ) ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'parcel',
							'width',
							$is_create,
							array(
								'inputmode'    => 'decimal',
								'autocomplete' => 'off',
							)
						),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-height',
						'name'              => 'shipbg_height',
						'type'              => 'text',
						/* translators: %s: dimension unit */
						'label'             => sprintf( esc_html__( 'Height (%s)', 'shipbg-for-woocommerce' ), esc_html( $shipbg_dim_unit ) ),
						'value'             => \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $defaults['height'] ) ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'parcel',
							'height',
							$is_create,
							array(
								'inputmode'    => 'decimal',
								'autocomplete' => 'off',
							)
						),
					)
				);
				woocommerce_wp_textarea_input(
					array(
						'id'                => 'shipbg-description',
						'name'              => 'shipbg_description',
						'label'             => esc_html__( 'Shipment contents', 'shipbg-for-woocommerce' ),
						'value'             => (string) $defaults['description'],
						'rows'              => 2,
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'parcel', 'description', $is_create ),
					)
				);
				?>
			</div>

			<div class="options_group">
				<?php
				$shipbg_is_cod_order = \ShipBG\WooCommerce\Shipping\CODHandler::is_cod_order( $order );
				if ( '' !== $editable_cod_error && $shipbg_is_cod_order ) {
					echo '<p class="shipbg-notice shipbg-notice--error" role="alert">' . esc_html( $editable_cod_error ) . '</p>';
				}
				if ( $editable_cod_enabled && $shipbg_is_cod_order ) {
					woocommerce_wp_text_input(
						array(
							'id'                => 'shipbg-cod-amount',
							'name'              => 'shipbg_cod_amount',
							'type'              => 'text',
							'label'             => esc_html__( 'COD Amount', 'shipbg-for-woocommerce' ),
							'value'             => \ShipBG\WooCommerce\Services\Money::to_merchant_display( (string) $defaults['cod_amount'] ),
							'description'       => esc_html__( 'Leave blank to calculate the collected amount automatically from the order total, pricing rules, paid amount, and carrier payer settings. Enter a value to send that exact amount to the carrier.', 'shipbg-for-woocommerce' ),
							'desc_tip'          => true,
							'class'             => 'short',
							'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
								'options',
								'cod_amount',
								$is_create,
								array(
									'inputmode'    => 'decimal',
									'autocomplete' => 'off',
								)
							),
						)
					);
				}
				if ( ! empty( $cod_preview_enabled ) && $shipbg_is_cod_order ) :
					?>
					<p class="form-field shipbg-cod-preview-field">
						<label for="shipbg-cod-preview"><?php esc_html_e( 'Courier collects', 'shipbg-for-woocommerce' ); ?></label>
						<output id="shipbg-cod-preview" aria-live="polite"><?php esc_html_e( 'Calculating…', 'shipbg-for-woocommerce' ); ?></output>
					</p>
					<?php
				endif;
				$shipbg_declared_value_attrs = array(
					'inputmode'    => 'decimal',
					'autocomplete' => 'off',
				);
				if ( ! empty( $declared_value_applies ) ) {
					// The backend says per carrier whether its shipments carry the declared value (#610).
					$shipbg_declared_value_attrs['data-shipbg-applies-by-carrier'] = (string) wp_json_encode( $declared_value_applies );
				}
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-declared-value',
						'name'              => 'shipbg_declared_value',
						'type'              => 'text',
						'label'             => esc_html__( 'Declared Value', 'shipbg-for-woocommerce' ),
						'value'             => \ShipBG\WooCommerce\Services\Money::to_merchant_display( (string) $defaults['declared_value'] ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'options',
							'declared_value',
							$is_create,
							$shipbg_declared_value_attrs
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
				<?php
				/*
				 * The selected office/locker is the destination for a pickup
				 * delivery, and the checkout stops collecting a street once the
				 * customer picks one — so without this row the panel can render
				 * empty on a perfectly valid order (#365). It is shown for every
				 * pickup order, not only address-less ones, because the point is
				 * where the parcel actually goes.
				 */
				?>
				<?php if ( ! empty( $defaults['pickup_point_name'] ) || ! empty( $defaults['pickup_point_id'] ) ) : ?>
				<p class="form-field">
					<label><?php esc_html_e( 'Pickup point', 'shipbg-for-woocommerce' ); ?></label>
					<span class="shipbg-readonly-value" data-shipbg-recipient-pickup-point>
						<?php
						echo esc_html(
							'' !== (string) $defaults['pickup_point_name']
								? (string) $defaults['pickup_point_name']
								: (string) $defaults['pickup_point_id']
						);
						?>
					</span>
				</p>
				<?php endif; ?>
			</div>

			<?php // PostOne receiver_vat_number moved to the manifest-driven PostOne section below (Carrier Options tab). ?>
		</div>

		<!-- Carrier Options Panel -->
		<div id="shipbg_carrier_options" class="panel woocommerce_options_panel hidden">

		<?php
		/*
		 * Manifest-driven carrier sections (speedy, econt, pigeon, postone, direx).
		 *
		 * Every field is rendered from the backend /carriers manifest entry via
		 * CarrierFieldRegistry::for_surface() + CarrierFieldRenderer — no
		 * hand-written field blocks. Per-carrier config keys:
		 *
		 * - section_id  : legacy DOM id JS targets (postone keeps the historical
		 *                 'shipbg-customs-section'; direx gets its own id).
		 * - defaults    : the carrier's defaults bag, keyed by wire key (the same
		 *                 key the settings page and shipment wire body use).
		 * - skip        : wire keys deliberately NOT rendered by the loop (they
		 *                 are rendered bespoke below, or owned by another input).
		 * - values      : explicit value overrides (e.g. Speedy ref1 = order
		 *                 number; fixed_time_delivery int → HH:MM).
		 * - key_aliases : wire key → DOM data-shipbg-key alias. Speedy's
		 *                 open_before_payment select posts the legacy flat
		 *                 'obp_option' key, which ShipmentService transforms to
		 *                 the nested open_before_payment.option wire structure —
		 *                 the final wire body is unchanged.
		 * - wrap        : wire key → wrapper div class/style, for fields whose
		 *                 visibility is driven outside applies_when (the Speedy
		 *                 sender office follows the service-type toggle in JS via
		 *                 .shipbg-sender-office-wrap). A field whose descriptor
		 *                 declares an applies_when is never wrapped: it follows
		 *                 its own applies_when.
		 * - no_recalc   : mark every loop field as not rate-affecting
		 *                 (carrier customs are pure wire-body shapers).
		 * - recalc      : wire keys exempt from no_recalc because the carrier's
		 *                 rate request carries them (PostOne/Direx getPrice
		 *                 sends terms_of_delivery), so a change needs a recalc.
		 */
		$speedy_defaults  = isset( $defaults['speedy_defaults'] ) && is_array( $defaults['speedy_defaults'] ) ? $defaults['speedy_defaults'] : array();
		$econt_defaults   = isset( $defaults['econt_defaults'] ) && is_array( $defaults['econt_defaults'] ) ? $defaults['econt_defaults'] : array();
		$pigeon_defaults  = isset( $defaults['pigeon_defaults'] ) && is_array( $defaults['pigeon_defaults'] ) ? $defaults['pigeon_defaults'] : array();
		$postone_defaults = isset( $defaults['postone_defaults'] ) && is_array( $defaults['postone_defaults'] ) ? $defaults['postone_defaults'] : array();
		$direx_defaults   = isset( $defaults['direx_defaults'] ) && is_array( $defaults['direx_defaults'] ) ? $defaults['direx_defaults'] : array();
		$carrier_entries  = isset( $carrier_entries ) && is_array( $carrier_entries ) ? $carrier_entries : array();

		// Speedy fixed-time-delivery is stored as an int HHMM (e.g. 1430); the time input needs "14:30".
		$ftd_raw  = $speedy_defaults['fixed_time_delivery'] ?? ( $speedy_defaults['default_fixed_time_delivery'] ?? '' );
		$ftd_hhmm = '';
		if ( '' !== $ftd_raw && is_numeric( $ftd_raw ) ) {
			$ftd_int = (int) $ftd_raw;
			if ( $ftd_int > 0 && $ftd_int <= 2359 ) {
				$ftd_hhmm = sprintf( '%02d:%02d', intdiv( $ftd_int, 100 ), $ftd_int % 100 );
			}
		}

		// The Speedy sender-office override is only relevant when the sender side is an office.
		$sender_office_visible = in_array( $defaults['service_type'] ?? '', array( 'office_to_office', 'office_to_door' ), true );

		$boxnow_defaults           = isset( $defaults['boxnow_defaults'] ) && is_array( $defaults['boxnow_defaults'] ) ? $defaults['boxnow_defaults'] : array();
		$sameday_manifest_defaults = isset( $defaults['sameday_defaults'] ) && is_array( $defaults['sameday_defaults'] ) ? $defaults['sameday_defaults'] : array();
		$metabox_saved             = isset( $defaults['metabox_saved'] ) && is_array( $defaults['metabox_saved'] ) ? $defaults['metabox_saved'] : array();
		$carrier_sections          = array(
			'speedy'  => array(
				'section_id'  => 'shipbg-speedy-section',
				'defaults'    => $speedy_defaults,
				// 'fragile' is owned by the shipment-level Fragile checkbox on the
				// General tab (seeded from Speedy's fragile_enabled default);
				// rendering it here too would post a second, conflicting flag.
				'skip'        => array( 'fragile' ),
				'values'      => array(
					'ref1'                => (string) $order->get_order_number(),
					'fixed_time_delivery' => $ftd_hhmm,
				),
				'key_aliases' => array( 'open_before_payment' => 'obp_option' ),
				'wrap'        => array(
					'sender_office_id' => array(
						'class' => 'shipbg-sender-office-wrap',
						'style' => $sender_office_visible ? '' : 'display:none;',
					),
				),
			),
			'econt'   => array(
				'section_id' => 'shipbg-econt-section',
				'defaults'   => $econt_defaults,
			),
			'pigeon'  => array(
				'section_id' => 'shipbg-pigeon-section',
				'defaults'   => $pigeon_defaults,
			),
			'postone' => array(
				'section_id' => 'shipbg-customs-section',
				'defaults'   => $postone_defaults,
				// 'content' and 'insurance' stay bespoke below: content is
				// prefilled from order items, insurance options load via the
				// carrier-account JS bound to the carrier-specific insurance select.
				'skip'       => array( 'content', 'insurance' ),
				'no_recalc'  => true,
				'recalc'     => array( 'terms_of_delivery' ),
			),
			// Sameday's per-shipment `order.*` inputs are hand-rendered below; what its manifest
			// offers on the metabox (the label size) is rendered inside that one section.
			'sameday' => array(
				'section_id'  => 'shipbg-sameday-section',
				'render_into' => 'shipbg-sameday-section',
				'defaults'    => $sameday_manifest_defaults,
				'no_recalc'   => true,
			),
			'direx'   => array(
				'section_id' => 'shipbg-direx-customs-section',
				'defaults'   => $direx_defaults,
				// 'cod_method' joins the bespoke set: its options load from the
				// Direx account via loadDirexCodMethods() into the hand-rendered
				// select; the loop copy would render an empty duplicate (#415).
				'skip'       => array( 'content', 'insurance', 'cod_method' ),
				'no_recalc'  => true,
				'recalc'     => array( 'terms_of_delivery' ),
			),
			// BOX NOW offers only the locker size per shipment: the payment mode and the description are on its
			// metabox surface too but are not exposed here. The size does not change the quote.
			'boxnow'  => array(
				'section_id' => 'shipbg-boxnow-section',
				'defaults'   => $boxnow_defaults,
				'skip'       => array( 'payment_mode', 'description' ),
				'no_recalc'  => true,
			),
		);

		// The order's carrier and the account that priced it: a saved handover point was chosen in that account's catalogue.
		$order_carrier_slug    = (string) $order->get_meta( '_shipbg_carrier' );
		$order_carrier_account = (string) $order->get_meta( '_shipbg_carrier_account_id' );
		$lookup_account_ids    = isset( $carrier_account_info['account_ids'] ) && is_array( $carrier_account_info['account_ids'] ) ? $carrier_account_info['account_ids'] : array();

		// Fields a carrier's manifest offers inside a section that is hand-rendered further down, keyed by that section's id.
		$section_html_for = array();
		foreach ( $carrier_sections as $section_slug => $section_cfg ) :
			$section_entry    = isset( $carrier_entries[ $section_slug ] ) && is_array( $carrier_entries[ $section_slug ] ) ? $carrier_entries[ $section_slug ] : array();
			$section_bag      = $section_cfg['defaults'];
			$section_renderer = new \ShipBG\WooCommerce\Admin\CarrierFieldRenderer( $section_slug );
			?>
			<?php
			if ( empty( $section_cfg['render_into'] ) ) :
				?>
		<div id="<?php echo esc_attr( $section_cfg['section_id'] ); ?>" class="options_group shipbg-carrier-section" data-carrier="<?php echo esc_attr( $section_slug ); ?>" style="display:none;">
				<?php
		else :
			ob_start();
		endif;
		?>
			<?php
			foreach ( \ShipBG\WooCommerce\Admin\CarrierFieldRegistry::for_surface( $section_entry, 'metabox' ) as $section_field ) {
				$wire = (string) ( $section_field['wire_key'] ?? $section_field['key'] );
				if ( in_array( $wire, $section_cfg['skip'] ?? array(), true ) ) {
					continue;
				}

				// Value precedence: per-order SAVED override > order-context seed
				// ('values') > account default (bag, wire-keyed) > schema default.
				// Saved must beat the order-context seed or a merchant's
				// recalculated edits (e.g. ref1) silently revert on reload.
				// The saved bag is keyed by the posted DOM key (aliased for e.g.
				// open_before_payment -> obp_option); seeds and account defaults
				// stay keyed by the backend wire key.
				$dom_key   = (string) ( $section_cfg['key_aliases'][ $wire ] ?? $wire );
				$saved_bag = ( ( $metabox_saved['carrier'] ?? '' ) === $section_slug ) ? ( $metabox_saved['values'] ?? array() ) : array();
				// A field the backend words (choices) or looks up (source) is a per-shipment hand-over choice: it has
				// no "as in settings" entry, so an older blank save is no choice and the account's own value shows.
				$backend_chosen = ! empty( $section_field['choices'] ) || ( isset( $section_field['source'] ) && is_array( $section_field['source'] ) );
				$saved_choice   = array_key_exists( $dom_key, $saved_bag ) && ( ! $backend_chosen || '' !== (string) $saved_bag[ $dom_key ] );
				if ( $saved_choice ) {
					$value = (string) $saved_bag[ $dom_key ];
				} elseif ( array_key_exists( $wire, $section_cfg['values'] ?? array() ) ) {
					$value = (string) $section_cfg['values'][ $wire ];
				} elseif ( array_key_exists( $wire, $section_bag ) ) {
					$value = (string) $section_bag[ $wire ];
				} elseif ( null !== ( $section_field['default'] ?? null ) ) {
					$value = is_bool( $section_field['default'] ) ? ( $section_field['default'] ? '1' : '' ) : (string) $section_field['default'];
				} else {
					$value = '';
				}

				// A point the backend looks up belongs to the account whose catalogue it was chosen in: the order's
				// own account when this is the order's carrier and it is pinned (saved point or inherited default), else the lookup account.
				if ( $backend_chosen ) {
					// Shown as the account's own value until the merchant changes it: not posted, not stored.
					$section_field['inherited'] = ! $saved_choice;
				}
				if ( isset( $section_field['source'] ) && is_array( $section_field['source'] ) ) {
					$saved_point                       = array_key_exists( $dom_key, $saved_bag ) && '' !== (string) $saved_bag[ $dom_key ];
					$section_field['point_account_id'] = $section_slug === $order_carrier_slug && '' !== $order_carrier_account
						? $order_carrier_account
						: (string) ( $lookup_account_ids[ $section_slug ] ?? '' );
					$section_field['point_saved']      = $saved_point;
				}

				if ( ! empty( $section_cfg['no_recalc'] ) && ! in_array( $wire, $section_cfg['recalc'] ?? array(), true ) ) {
					$section_field['no_recalc'] = true;
				}
				$section_field = \ShipBG\WooCommerce\Admin\CarrierFieldRenderer::with_payer_lock( $section_field, $payer_locked, $pricing_rule_rate );
				if ( $dom_key !== $wire ) {
					$section_field['wire_key'] = $dom_key;
				}

				$field_html = $section_renderer->render( $section_field, $value, $is_create );
				// A field that declares an `applies_when` follows it (applyVisibility), not the
				// service-type toggle the legacy wrapper is driven by.
				if ( isset( $section_cfg['wrap'][ $wire ] ) && empty( $section_field['applies_when'] ) ) {
					$field_html = sprintf(
						'<div class="%s" style="%s">%s</div>',
						esc_attr( (string) $section_cfg['wrap'][ $wire ]['class'] ),
						esc_attr( (string) $section_cfg['wrap'][ $wire ]['style'] ),
						$field_html
					);
				}
				echo $field_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer escapes internally
			}

			if ( 'speedy' === $section_slug && $shipbg_is_cod_order ) {
				if ( '' !== $speedy_fiscal_receipt_error ) {
					echo '<p class="shipbg-notice shipbg-notice--error" role="alert">' . esc_html( $speedy_fiscal_receipt_error ) . '</p>';
				}
				if ( $speedy_fiscal_receipt_enabled ) {
					// The receipt does not change the rate, so ticking it must not
					// require a recalculation before Create.
					woocommerce_wp_checkbox(
						array(
							'id'                => 'shipbg-speedy-fiscal-receipt',
							'name'              => 'shipbg_speedy_fiscal_receipt',
							'label'             => esc_html__( 'Speedy fiscal receipt', 'shipbg-for-woocommerce' ),
							'description'       => esc_html__( 'Speedy issues the cash register receipt for the amount it collects: one line per product and fee, and a delivery line when the delivery is in the cash on delivery.', 'shipbg-for-woocommerce' ),
							'value'             => ! empty( $speedy_defaults['fiscal_receipt'] ) ? 'yes' : 'no',
							'cbvalue'           => 'yes',
							'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:speedy', 'fiscal_receipt', $is_create, array( 'data-shipbg-no-recalc' => '1' ) ),
						)
					);
				}
			}

			if ( 'postone' === $section_slug ) :
				/*
				 * BESPOKE (deliberately hand-rendered, do not fold into the loop):
				 * PostOne per-order-item customs inputs. 'content' is prefilled
				 * from the order's product names, 'insurance' options load from
				 * the PostOne account via JS, and hs_code / origin_country / unit_value /
				 * quantity / external_shipping_cost are internal (per-item) fields
				 * that are not part of the rendered manifest by design.
				 */
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-postone-content',
						'name'              => 'shipbg_postone_content',
						'label'             => esc_html__( 'Shipment Content Description', 'shipbg-for-woocommerce' ),
						'placeholder'       => 'e.g. Cosmetic Products',
						'value'             => (string) ( $postone_defaults['content'] ?? $postone_defaults['default_content'] ?? '' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:postone',
							'content',
							$is_create,
							array(
								'data-shipbg-no-recalc' => '1',
								'maxlength'             => '120',
							)
						),
					)
				);
				?>
				<p class="form-field">
					<label for="shipbg-postone-insurance"><?php esc_html_e( 'Insurance', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-postone-insurance" name="shipbg_postone_insurance" class="short shipbg-postone-insurance-select" data-shipbg-scope="carrier:postone" data-shipbg-key="insurance" data-shipbg-saved-value="<?php echo esc_attr( $postone_defaults['insurance'] ?? ( $postone_defaults['default_insurance'] ?? '' ) ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value=""><?php esc_html_e( '— No insurance —', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-hs-code"><?php esc_html_e( 'HS Tariff Code', 'shipbg-for-woocommerce' ); ?></label>
					<select
						id="shipbg-hs-code"
						name="shipbg_postone_hs_code"
						class="wc-enhanced-select shipbg-postone-hs-code-select"
						data-shipbg-scope="carrier:postone"
						data-shipbg-key="hs_code"
						data-shipbg-no-recalc="1"
						style="min-width:300px;"
						<?php echo 'create' !== $state ? 'disabled' : ''; ?>
					>
					<?php
					$resolved_hs_code = (string) ( $postone_defaults['hs_code'] ?? '' );
					if ( '' !== $resolved_hs_code ) {
						printf( '<option value="%1$s" selected="selected">%1$s</option>', esc_attr( $resolved_hs_code ) );
					}
					?>
					</select>
				</p>
				<?php
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-postone-origin-country',
						'name'              => 'shipbg_postone_origin_country',
						'label'             => esc_html__( 'Country of Origin', 'shipbg-for-woocommerce' ),
						'placeholder'       => 'BG',
						'value'             => (string) ( $postone_defaults['origin_country'] ?? '' ),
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
						'id'                => 'shipbg-postone-unit-value',
						'name'              => 'shipbg_postone_unit_value',
						'type'              => 'text',
						'label'             => esc_html__( 'Unit Value', 'shipbg-for-woocommerce' ),
						'value'             => \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $postone_defaults['unit_value'] ?? '' ) ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:postone',
							'unit_value',
							$is_create,
							array(
								'data-shipbg-no-recalc' => '1',
								'inputmode'             => 'decimal',
								'autocomplete'          => 'off',
							)
						),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-postone-customs-quantity',
						'name'              => 'shipbg_postone_customs_quantity',
						'type'              => 'number',
						'label'             => esc_html__( 'Quantity', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $postone_defaults['quantity'] ?? '1' ),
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
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-postone-external-shipping-cost',
						'name'              => 'shipbg_postone_external_shipping_cost',
						'type'              => 'text',
						'label'             => esc_html__( 'External Shipping Cost', 'shipbg-for-woocommerce' ),
						'value'             => \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $postone_defaults['external_shipping_cost'] ?? '' ) ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:postone',
							'external_shipping_cost',
							$is_create,
							array(
								'data-shipbg-no-recalc' => '1',
								'inputmode'             => 'decimal',
								'autocomplete'          => 'off',
							)
						),
					)
				);
			endif;

			if ( 'direx' === $section_slug ) :
				/*
				 * BESPOKE (deliberately hand-rendered, do not fold into the loop):
				 * Direx per-order-item customs inputs. 'content' is prefilled
				 * from the order's product names, 'insurance' options load from
				 * the Direx account via JS, and hs_code / origin_country / unit_value /
				 * quantity / external_shipping_cost are internal (per-item) fields
				 * that are not part of the rendered manifest by design.
				 */
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-direx-content',
						'name'              => 'shipbg_direx_content',
						'label'             => esc_html__( 'Shipment Content Description', 'shipbg-for-woocommerce' ),
						'placeholder'       => 'e.g. Cosmetic Products',
						'value'             => (string) ( $direx_defaults['content'] ?? $direx_defaults['default_content'] ?? '' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:direx',
							'content',
							$is_create,
							array(
								'data-shipbg-no-recalc' => '1',
								'maxlength'             => '120',
							)
						),
					)
				);
				?>
				<p class="form-field">
					<label for="shipbg-direx-insurance"><?php esc_html_e( 'Insurance', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-direx-insurance" name="shipbg_direx_insurance" class="short shipbg-direx-insurance-select" data-shipbg-scope="carrier:direx" data-shipbg-key="insurance" data-shipbg-saved-value="<?php echo esc_attr( $direx_defaults['insurance'] ?? ( $direx_defaults['default_insurance'] ?? '' ) ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value=""><?php esc_html_e( '— No insurance —', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-direx-cod-method"><?php esc_html_e( 'COD method', 'shipbg-for-woocommerce' ); ?></label>
					<select id="shipbg-direx-cod-method" name="shipbg_direx_cod_method" class="short shipbg-direx-cod-method-select" data-shipbg-scope="carrier:direx" data-shipbg-key="cod_method" data-shipbg-saved-value="<?php echo esc_attr( $direx_defaults['cod_method'] ?? '' ); ?>" <?php echo 'create' !== $state ? 'disabled' : ''; ?>>
						<option value=""><?php esc_html_e( 'No COD method', 'shipbg-for-woocommerce' ); ?></option>
					</select>
				</p>
				<p class="form-field">
					<label for="shipbg-direx-hs-code"><?php esc_html_e( 'HS Tariff Code', 'shipbg-for-woocommerce' ); ?></label>
					<select
						id="shipbg-direx-hs-code"
						name="shipbg_direx_hs_code"
						class="wc-enhanced-select shipbg-direx-hs-code-select"
						data-shipbg-scope="carrier:direx"
						data-shipbg-key="hs_code"
						data-shipbg-no-recalc="1"
						style="min-width:300px;"
						<?php echo 'create' !== $state ? 'disabled' : ''; ?>
					>
					<?php
					$resolved_hs_code = (string) ( $direx_defaults['hs_code'] ?? '' );
					if ( '' !== $resolved_hs_code ) {
						printf( '<option value="%1$s" selected="selected">%1$s</option>', esc_attr( $resolved_hs_code ) );
					}
					?>
					</select>
				</p>
				<?php
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-direx-origin-country',
						'name'              => 'shipbg_direx_origin_country',
						'label'             => esc_html__( 'Country of Origin', 'shipbg-for-woocommerce' ),
						'placeholder'       => 'BG',
						'value'             => (string) ( $direx_defaults['origin_country'] ?? '' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:direx',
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
						'id'                => 'shipbg-direx-unit-value',
						'name'              => 'shipbg_direx_unit_value',
						'type'              => 'text',
						'label'             => esc_html__( 'Unit Value', 'shipbg-for-woocommerce' ),
						'value'             => \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $direx_defaults['unit_value'] ?? '' ) ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:direx',
							'unit_value',
							$is_create,
							array(
								'data-shipbg-no-recalc' => '1',
								'inputmode'             => 'decimal',
								'autocomplete'          => 'off',
							)
						),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-direx-customs-quantity',
						'name'              => 'shipbg_direx_customs_quantity',
						'type'              => 'number',
						'label'             => esc_html__( 'Quantity', 'shipbg-for-woocommerce' ),
						'value'             => (string) ( $direx_defaults['quantity'] ?? '1' ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:direx',
							'quantity',
							$is_create,
							array(
								'data-shipbg-no-recalc' => '1',
								'min'                   => '1',
							)
						),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'                => 'shipbg-direx-external-shipping-cost',
						'name'              => 'shipbg_direx_external_shipping_cost',
						'type'              => 'text',
						'label'             => esc_html__( 'External Shipping Cost', 'shipbg-for-woocommerce' ),
						'value'             => \ShipBG\WooCommerce\Services\Money::to_merchant_display( \ShipBG\WooCommerce\Services\Money::number_to_string( $direx_defaults['external_shipping_cost'] ?? '' ) ),
						'class'             => 'short',
						'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
							'carrier:direx',
							'external_shipping_cost',
							$is_create,
							array(
								'data-shipbg-no-recalc' => '1',
								'inputmode'             => 'decimal',
								'autocomplete'          => 'off',
							)
						),
					)
				);
			endif;
			?>
			<?php
			if ( empty( $section_cfg['render_into'] ) ) :
				?>
		</div>
				<?php
		else :
			$section_html_for[ $section_cfg['render_into'] ] = (string) ob_get_clean();
		endif;
		endforeach;
		?>

		<!--
			Sameday Options — BESPOKE (deliberately hand-rendered).
			All seven inputs are nested per-shipment `order.*` fields that the
			backend schema marks `internal` (the Sameday manifest exposes no
			rendered metabox fields), so there is no manifest duplication to
			replace. Do NOT delete or fold into the manifest loop — that would
			drop seven real merchant inputs.
		-->
		<?php $sameday_defaults = $sameday_manifest_defaults; ?>
		<div id="shipbg-sameday-section" class="options_group shipbg-carrier-section" data-carrier="sameday" style="display:none;">
			<?php
			// Empty is load-bearing: it means "no override", which is exactly
			// what older plugin versions send, so the backend falls through to
			// settings.sender_config.pickup_point_id as before.
			//
			// A saved override is rendered here as a real selected option rather
			// than being introduced later by discovery. If that call fails or
			// answers from the wrong account, an empty select would be
			// indistinguishable from a deliberate "use the account default" and
			// the parcel would leave from a different warehouse than the one the
			// price was quoted for.
			$sameday_saved_warehouse = (string) ( $sameday_defaults['pickup_point'] ?? '' );
			woocommerce_wp_select(
				array(
					'id'                => 'shipbg-sameday-pickup-point',
					'label'             => esc_html__( 'Sender Warehouse', 'shipbg-for-woocommerce' ),
					'description'       => esc_html__( 'Leave empty to use the warehouse configured in Sameday settings.', 'shipbg-for-woocommerce' ),
					'desc_tip'          => true,
					'class'             => 'short shipbg-sameday-pickup-point-select',
					'options'           => \ShipBG\WooCommerce\Admin\SamedayWarehouseAccount::initial_options(
						$sameday_saved_warehouse,
						esc_html__( 'Use account default', 'shipbg-for-woocommerce' )
					),
					'value'             => $sameday_saved_warehouse,
					'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs(
						'carrier:sameday',
						'order.pickup_point',
						$is_create,
						array( 'data-shipbg-saved-value' => $sameday_saved_warehouse )
					),
				)
			);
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
			echo $section_html_for['shipbg-sameday-section']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the field renderer escapes internally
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

					<?php if ( ! empty( $shipment['cod_display'] ) ) : ?>
						<dt><?php esc_html_e( 'Cash on delivery', 'shipbg-for-woocommerce' ); ?></dt>
						<dd class="shipbg-cod-sent"><?php echo esc_html( (string) $shipment['cod_display'] ); ?></dd>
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

					<?php if ( ! empty( $shipment['cod_display'] ) ) : ?>
						<dt><?php esc_html_e( 'Cash on delivery', 'shipbg-for-woocommerce' ); ?></dt>
						<dd class="shipbg-cod-sent"><?php echo esc_html( (string) $shipment['cod_display'] ); ?></dd>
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
					$events        = ! empty( $tracking['events'] ) ? $tracking['events'] : array();
					$event_count   = count( $events );
					$hidden_count  = max( 0, $event_count - 3 );
					$status_labels = $tracking_status_labels;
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
							'registered'       => 'marker',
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
								$status_label = isset( $status_labels[ $event_status ] ) ? $status_labels[ $event_status ] : '';
								$hidden_class = $index >= 3 ? ' shipbg-tracking-hidden' : '';
								?>
								<li class="shipbg-tracking-event<?php echo esc_attr( $hidden_class ); ?>">
									<span class="dashicons dashicons-<?php echo esc_attr( $shipbg_track_icon( $event_status ) ); ?> shipbg-tracking-icon shipbg-tracking-icon--<?php echo esc_attr( $event_status ); ?>" aria-hidden="true"></span>
									<div class="shipbg-tracking-detail">
										<?php if ( '' !== $status_label ) : ?>
											<div class="shipbg-tracking-status"><?php echo esc_html( $status_label ); ?></div>
										<?php endif; ?>
										<div class="shipbg-tracking-desc">
											<?php echo esc_html( isset( $event['description'] ) ? $event['description'] : '' ); ?>
										</div>
										<div class="shipbg-tracking-meta">
											<?php if ( ! empty( $event['location'] ) ) : ?>
												<?php echo esc_html( $event['location'] ); ?> &middot;
											<?php endif; ?>
											<?php if ( ! empty( $event['occurred_at'] ) ) : ?>
												<?php echo esc_html( TrackingDateFormatter::format( (string) $event['occurred_at'] ) ); ?>
											<?php endif; ?>
										</div>
									</div>
								</li>
							<?php endforeach; ?>
						<?php else : ?>
							<li class="shipbg-tracking-event shipbg-tracking-event--empty">
								<span class="dashicons dashicons-clock shipbg-tracking-icon" aria-hidden="true"></span>
								<div class="shipbg-tracking-detail">
									<div class="shipbg-tracking-desc"><?php esc_html_e( 'No carrier update yet', 'shipbg-for-woocommerce' ); ?></div>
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
								(int) $hidden_count
							);
							?>
						</button>
					<?php endif; ?>
				</div>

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

<script type="text/html" id="tmpl-shipbg-carrier-adjustment">
	<div class="wc-backbone-modal shipbg-adjustment-modal">
		<div class="wc-backbone-modal-content">
			<section class="wc-backbone-modal-main" role="dialog" aria-modal="true" aria-labelledby="shipbg-adjustment-title">
				<header class="wc-backbone-modal-header">
					<h1 id="shipbg-adjustment-title">{{ data.title }}</h1>
					<button type="button" class="modal-close modal-close-link dashicons dashicons-no-alt">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'shipbg-for-woocommerce' ); ?></span>
					</button>
				</header>
				<article>
					<p>{{ data.intro_before }}<strong>{{ data.intro_actual }}</strong>{{ data.intro_after }}</p>
					<# if ( data.cost ) { #>
						<p>{{ data.cost }}<# if ( data.payer ) { #> {{ data.payer }}<# } #></p>
					<# } #>
					<p class="shipbg-adjustment-error" role="alert" hidden></p>
				</article>
				<footer>
					<div class="inner">
						<# if ( data.cancellable ) { #>
							<button type="button" id="shipbg-adjustment-cancel" class="button shipbg-adjustment-cancel">{{ data.cancel_label }}</button>
						<# } #>
						<button id="btn-ok" class="button button-primary">{{ data.keep_label }}</button>
					</div>
				</footer>
			</section>
		</div>
	</div>
	<div class="wc-backbone-modal-backdrop modal-close"></div>
</script>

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
									<# if ( data.delta < 0 && data.compensation > 0 ) { #>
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
