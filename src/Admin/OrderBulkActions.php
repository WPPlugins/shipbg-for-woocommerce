<?php
/**
 * OrderBulkActions file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\Services\ShipmentService;

/**
 * OrderBulkActions class.
 *
 * @since 1.1.0
 */
class OrderBulkActions {

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( $this, 'register_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( $this, 'handle_bulk_action' ), 10, 3 );
		add_action( 'woocommerce_order_list_table_extra_tablenav', array( $this, 'render_pickup_button' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'admin_notices', array( $this, 'render_bulk_notices' ) );
	}

	/**
	 * Add ShipBG actions to the WC bulk actions dropdown.
	 *
	 * @param array<string, string> $actions Existing bulk actions.
	 * @return array<string, string>
	 */
	public function register_bulk_actions( array $actions ): array {
		$actions['shipbg_create_shipments'] = __( 'ShipBG: Create Shipments', 'shipbg-for-woocommerce' );
		$actions['shipbg_print_labels']     = __( 'ShipBG: Print Labels', 'shipbg-for-woocommerce' );
		$actions['shipbg_cancel_shipments'] = __( 'ShipBG: Cancel Shipments', 'shipbg-for-woocommerce' );

		return $actions;
	}

	/**
	 * Handle ShipBG bulk actions.
	 *
	 * For Print Labels: redirects with query params to trigger JS label download.
	 * For Create/Cancel: processes via AJAX (handled by JS), redirects with result.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      The bulk action being processed.
	 * @param int[]  $order_ids   Selected order IDs.
	 * @return string Modified redirect URL.
	 */
	public function handle_bulk_action( string $redirect_to, string $action, array $order_ids ): string {
		if ( ! in_array( $action, array( 'shipbg_create_shipments', 'shipbg_print_labels', 'shipbg_cancel_shipments' ), true ) ) {
			return $redirect_to;
		}

		$shipment_ids = array();
		$no_shipment  = array();

		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}

			$sid = $order->get_meta( ShipmentService::META_SHIPMENT_ID );
			if ( ! empty( $sid ) ) {
				$shipment_ids[ $order_id ] = $sid;
			} else {
				$no_shipment[] = $order_id;
			}
		}

		if ( 'shipbg_print_labels' === $action ) {
			$printable = array();
			foreach ( $shipment_ids as $oid => $sid ) {
				$order = wc_get_order( $oid );
				// Label readiness is the backend's explicit fact (issue #276);
				// a tracking code alone never implies a printable label.
				// `label_generated` is the pre-1.8.3 legacy readiness marker.
				if (
					$order
					&& (
						! empty( $order->get_meta( '_shipbg_label_ready' ) )
						|| 'label_generated' === (string) $order->get_meta( '_shipbg_status' )
					)
				) {
					$printable[] = $sid;
				}
			}

			if ( empty( $printable ) ) {
				return add_query_arg( 'shipbg_bulk_error', 'no_labels', $redirect_to );
			}

			return add_query_arg(
				array(
					'shipbg_bulk_print' => rawurlencode( implode( ',', $printable ) ),
				),
				$redirect_to
			);
		}

		if ( 'shipbg_create_shipments' === $action ) {
			if ( empty( $no_shipment ) ) {
				return add_query_arg( 'shipbg_bulk_error', 'all_have_shipments', $redirect_to );
			}

			return add_query_arg(
				array(
					'shipbg_bulk_create' => rawurlencode( implode( ',', $no_shipment ) ),
				),
				$redirect_to
			);
		}

		if ( 'shipbg_cancel_shipments' === $action ) {
			if ( empty( $shipment_ids ) ) {
				return add_query_arg( 'shipbg_bulk_error', 'no_shipments', $redirect_to );
			}

			return add_query_arg(
				array(
					'shipbg_bulk_cancel' => rawurlencode( implode( ',', array_values( $shipment_ids ) ) ),
				),
				$redirect_to
			);
		}

		return $redirect_to;
	}

	/**
	 * Render the "Request Courier Pickup" button above the orders table.
	 *
	 * @param string $order_type Order type.
	 * @param string $which      Top or bottom.
	 */
	public function render_pickup_button( string $order_type, string $which ): void {
		if ( 'top' !== $which || 'shop_order' !== $order_type ) {
			return;
		}

		printf(
			'<button type="button" class="button" id="shipbg-request-pickup" style="margin-left:6px;" title="%s"><span class="dashicons dashicons-car" style="vertical-align:middle;font-size:15px;width:15px;height:15px;line-height:15px;margin-right:3px;"></span>%s</button>',
			esc_attr__( 'Request carrier pickup for all shipments with generated labels', 'shipbg-for-woocommerce' ),
			esc_html__( 'Request Pickup', 'shipbg-for-woocommerce' )
		);
	}

	/**
	 * Display admin notices for bulk operation results.
	 *
	 * @return void
	 */
	public function render_bulk_notices(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'woocommerce_page_wc-orders' !== $screen->id ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error = isset( $_GET['shipbg_bulk_error'] ) ? sanitize_text_field( wp_unslash( $_GET['shipbg_bulk_error'] ) ) : '';

		if ( ! empty( $error ) ) {
			$messages = array(
				'no_labels'          => __( 'None of the selected orders have printable labels.', 'shipbg-for-woocommerce' ),
				'all_have_shipments' => __( 'All selected orders already have shipments.', 'shipbg-for-woocommerce' ),
				'no_shipments'       => __( 'None of the selected orders have shipments to cancel.', 'shipbg-for-woocommerce' ),
			);

			$message = isset( $messages[ $error ] ) ? $messages[ $error ] : __( 'Bulk operation failed.', 'shipbg-for-woocommerce' );

			printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html( $message ) );
		}
	}

	/**
	 * Enqueue the bulk actions JS on the orders list screen.
	 *
	 * @param string $hook Admin page hook suffix.
	 */
	public function enqueue_scripts( string $hook ): void {
		if ( 'woocommerce_page_wc-orders' !== $hook ) {
			return;
		}

		wp_enqueue_script(
			'shipbg-order-bulk-actions',
			SHIPBG_PLUGIN_URL . 'assets/js/admin/order-bulk-actions.js',
			array( 'jquery' ),
			SHIPBG_VERSION,
			true
		);

		wp_localize_script(
			'shipbg-order-bulk-actions',
			'shipbgBulkActions',
			array(
				'restUrl' => esc_url_raw( rest_url( 'shipbg/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'creating'        => __( 'Creating shipments...', 'shipbg-for-woocommerce' ),
					'cancelling'      => __( 'Cancelling shipments...', 'shipbg-for-woocommerce' ),
					'pickupRequested' => __( 'Courier pickup requested successfully.', 'shipbg-for-woocommerce' ),
					'pickupFailed'    => __( 'Failed to request courier pickup.', 'shipbg-for-woocommerce' ),
					'pickupConfirm'   => __( 'Request courier pickup for all shipments with generated labels?', 'shipbg-for-woocommerce' ),
					'cancelConfirm'   => __( 'Cancel the selected shipments? This cannot be undone.', 'shipbg-for-woocommerce' ),
					'createDone'      => __( 'Shipments created. Reloading...', 'shipbg-for-woocommerce' ),
					'cancelDone'      => __( 'Shipments cancelled. Reloading...', 'shipbg-for-woocommerce' ),
					'error'           => __( 'An error occurred.', 'shipbg-for-woocommerce' ),
					/* translators: 1: completed orders count, 2: total selected orders count. */
					'progress'        => __( '%1$d / %2$d completed', 'shipbg-for-woocommerce' ),
				),
			)
		);
	}
}
