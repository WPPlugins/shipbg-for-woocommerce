<?php
/**
 * Bulk Operations Admin Page Template
 *
 * Renders the ShipBG Bulk Operations page with order filtering,
 * selection table, bulk actions, and batch progress display.
 *
 * @package ShipBG\WooCommerce\Templates
 * @since   1.0.0
 *
 * @var array  $orders     Array of WC_Order objects matching the current filters.
 * @var array  $carriers   Carrier slug => display name map.
 * @var string $date_from  Date range start (Y-m-d).
 * @var string $date_to    Date range end (Y-m-d).
 * @var string $status     Order status filter.
 * @var string $carrier    Carrier filter.
 * @var array  $statuses   Available WooCommerce order statuses.
 * @var int    $batch_limit Maximum shipments per batch.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap shipbg-bulk-wrap" id="shipbg-bulk-wrapper"
	data-batch-limit="<?php echo esc_attr( (string) $batch_limit ); ?>">

	<h1><?php esc_html_e( 'ShipBG Bulk Operations', 'shipbg-for-woocommerce' ); ?></h1>

	<?php // Notices area. ?>
	<div class="shipbg-bulk-notices" id="shipbg-bulk-notices"></div>

	<?php // ── Filter bar ─────────────────────────────────────────────── ?>
	<div class="shipbg-bulk-filters">
		<form method="get" id="shipbg-bulk-filter-form">
			<input type="hidden" name="page" value="shipbg-bulk-operations" />
			<?php wp_nonce_field( 'shipbg_bulk_filter', 'shipbg_bulk_filter_nonce' ); ?>

			<label for="shipbg-date-from"><?php esc_html_e( 'From', 'shipbg-for-woocommerce' ); ?></label>
			<input type="date" id="shipbg-date-from" name="date_from"
				value="<?php echo esc_attr( $date_from ); ?>" />

			<label for="shipbg-date-to"><?php esc_html_e( 'To', 'shipbg-for-woocommerce' ); ?></label>
			<input type="date" id="shipbg-date-to" name="date_to"
				value="<?php echo esc_attr( $date_to ); ?>" />

			<label for="shipbg-status-filter"><?php esc_html_e( 'Status', 'shipbg-for-woocommerce' ); ?></label>
			<select id="shipbg-status-filter" name="order_status">
				<?php foreach ( $statuses as $slug => $label ) : ?>
					<option value="<?php echo esc_attr( $slug ); ?>"
						<?php selected( $status, $slug ); ?>>
						<?php echo esc_html( $label ); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<label for="shipbg-carrier-filter"><?php esc_html_e( 'Carrier', 'shipbg-for-woocommerce' ); ?></label>
			<select id="shipbg-carrier-filter" name="carrier_filter">
				<option value=""><?php esc_html_e( 'All Carriers', 'shipbg-for-woocommerce' ); ?></option>
				<?php foreach ( $carriers as $slug => $label ) : ?>
					<option value="<?php echo esc_attr( $slug ); ?>"
						<?php selected( $carrier, $slug ); ?>>
						<?php echo esc_html( $label ); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<?php submit_button( __( 'Filter', 'shipbg-for-woocommerce' ), 'secondary', 'filter_action', false ); ?>
		</form>
	</div>

	<?php // ── Bulk action buttons ────────────────────────────────────── ?>
	<div class="shipbg-bulk-actions">
		<button type="button" class="button button-primary" id="shipbg-bulk-create-shipments" disabled>
			<?php esc_html_e( 'Create Shipments', 'shipbg-for-woocommerce' ); ?>
			<span class="spinner shipbg-spinner"></span>
		</button>
		<button type="button" class="button button-primary" id="shipbg-bulk-generate-labels" disabled>
			<?php esc_html_e( 'Generate Labels', 'shipbg-for-woocommerce' ); ?>
			<span class="spinner shipbg-spinner"></span>
		</button>
		<button type="button" class="button" id="shipbg-bulk-download-labels" disabled>
			<?php esc_html_e( 'Download Merged Labels', 'shipbg-for-woocommerce' ); ?>
		</button>
		<button type="button" class="button" id="shipbg-bulk-cancel" disabled>
			<?php esc_html_e( 'Cancel Shipments', 'shipbg-for-woocommerce' ); ?>
			<span class="spinner shipbg-spinner"></span>
		</button>

		<span class="shipbg-bulk-selected-count" id="shipbg-selected-count">
			<?php
			printf(
				/* translators: %d: Number of selected orders. */
				esc_html__( '%d selected', 'shipbg-for-woocommerce' ),
				0
			);
			?>
		</span>
	</div>

	<?php // ── Orders table ───────────────────────────────────────────── ?>
	<table class="wp-list-table widefat fixed striped" id="shipbg-bulk-orders-table">
		<thead>
			<tr>
				<td class="manage-column column-cb check-column">
					<input type="checkbox" id="shipbg-select-all" />
				</td>
				<th class="manage-column"><?php esc_html_e( 'Order', 'shipbg-for-woocommerce' ); ?></th>
				<th class="manage-column"><?php esc_html_e( 'Customer', 'shipbg-for-woocommerce' ); ?></th>
				<th class="manage-column"><?php esc_html_e( 'Shipping Address', 'shipbg-for-woocommerce' ); ?></th>
				<th class="manage-column"><?php esc_html_e( 'Carrier', 'shipbg-for-woocommerce' ); ?></th>
				<th class="manage-column"><?php esc_html_e( 'Shipment Status', 'shipbg-for-woocommerce' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $orders ) ) : ?>
				<tr>
					<td colspan="6">
						<?php esc_html_e( 'No orders found matching the selected filters.', 'shipbg-for-woocommerce' ); ?>
					</td>
				</tr>
			<?php else : ?>
				<?php foreach ( $orders as $wc_order ) : ?>
					<?php
					$order_id      = $wc_order->get_id();
					$order_number  = $wc_order->get_order_number();
					$shipment_id   = $wc_order->get_meta( '_shipbg_shipment_id' );
					$tracking_code = $wc_order->get_meta( '_shipbg_tracking_code' );
					$order_carrier = $wc_order->get_meta( '_shipbg_carrier' );
					$shipment_stat = $wc_order->get_meta( '_shipbg_status' );
					$customer_name = trim( $wc_order->get_shipping_first_name() . ' ' . $wc_order->get_shipping_last_name() );
					$shipping_addr = implode(
						', ',
						array_filter(
							array(
								$wc_order->get_shipping_address_1(),
								$wc_order->get_shipping_city(),
								$wc_order->get_shipping_postcode(),
							)
						)
					);

					if ( empty( $order_carrier ) ) {
						foreach ( $wc_order->get_shipping_methods() as $method ) {
							$mc = $method->get_meta( 'carrier' );
							if ( ! empty( $mc ) ) {
								$order_carrier = (string) $mc;
								break;
							}
						}
					}

					$carrier_label = isset( $carriers[ $order_carrier ] ) ? $carriers[ $order_carrier ] : $order_carrier;

					// Status display. Label readiness is the backend's explicit
					// fact (issue #276) — a tracking code never implies one.
					// `label_generated` is the pre-1.8.3 legacy marker.
					$label_ready = ! empty( $wc_order->get_meta( '_shipbg_label_ready' ) )
						|| 'label_generated' === (string) $shipment_stat;

					$status_label = '';
					$status_class = 'none';
					if ( $label_ready && ! empty( $tracking_code ) ) {
						$status_label = $tracking_code;
						$status_class = 'label_generated';
					} elseif ( ! empty( $shipment_id ) ) {
						$status_label = __( 'Draft', 'shipbg-for-woocommerce' );
						$status_class = 'draft';
					} elseif ( 'cancelled' === $shipment_stat ) {
						$status_label = __( 'Cancelled', 'shipbg-for-woocommerce' );
						$status_class = 'cancelled';
					} else {
						$status_label = __( 'No shipment', 'shipbg-for-woocommerce' );
						$status_class = 'none';
					}
					?>
					<tr data-order-id="<?php echo esc_attr( (string) $order_id ); ?>"
						data-shipment-id="<?php echo esc_attr( (string) $shipment_id ); ?>"
						data-carrier="<?php echo esc_attr( (string) $order_carrier ); ?>"
						data-shipment-status="<?php echo esc_attr( (string) $status_class ); ?>">
						<th scope="row" class="check-column">
							<input type="checkbox" class="shipbg-order-checkbox"
								value="<?php echo esc_attr( (string) $order_id ); ?>" />
						</th>
						<td>
							<a href="<?php echo esc_url( $wc_order->get_edit_order_url() ); ?>">
								#<?php echo esc_html( (string) $order_number ); ?>
							</a>
						</td>
						<td><?php echo esc_html( $customer_name ); ?></td>
						<td><?php echo esc_html( $shipping_addr ); ?></td>
						<td><?php echo esc_html( (string) $carrier_label ); ?></td>
						<td>
							<span class="shipbg-bulk-status shipbg-bulk-status--<?php echo esc_attr( $status_class ); ?>">
								<?php echo esc_html( $status_label ); ?>
							</span>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>

	<?php // ── Batch progress panel (hidden by default) ───────────────── ?>
	<div class="shipbg-batch-progress" id="shipbg-batch-progress" style="display:none;">
		<h2><?php esc_html_e( 'Batch Progress', 'shipbg-for-woocommerce' ); ?></h2>

		<div class="shipbg-progress-bar-wrap">
			<div class="shipbg-progress-bar" id="shipbg-progress-bar" style="width:0%;">
				<span class="shipbg-progress-text" id="shipbg-progress-text">0%</span>
			</div>
		</div>
		<p class="shipbg-progress-info" id="shipbg-progress-info">
			<?php
			printf(
				/* translators: 1: completed count 2: total count. */
				esc_html__( '%1$d / %2$d completed', 'shipbg-for-woocommerce' ),
				0,
				0
			);
			?>
		</p>

		<?php // Results table appears after batch completes. ?>
		<table class="wp-list-table widefat fixed striped" id="shipbg-batch-results-table" style="display:none;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Order', 'shipbg-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Shipment ID', 'shipbg-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Tracking Code', 'shipbg-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Status', 'shipbg-for-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Error', 'shipbg-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody id="shipbg-batch-results-body"></tbody>
		</table>

		<div class="shipbg-batch-complete-actions" id="shipbg-batch-complete-actions" style="display:none;">
			<button type="button" class="button button-primary" id="shipbg-download-merged-pdf">
				<?php esc_html_e( 'Download All Labels (Merged PDF)', 'shipbg-for-woocommerce' ); ?>
			</button>
		</div>
	</div>
</div>

<?php
// Enqueue bulk operations styles.
wp_enqueue_style(
	'shipbg-bulk-operations',
	SHIPBG_PLUGIN_URL . 'assets/css/bulk-operations.css',
	array(),
	SHIPBG_VERSION
);
