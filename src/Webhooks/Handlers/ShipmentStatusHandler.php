<?php
/**
 * ShipmentStatusHandler file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Webhooks\Handlers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Handles shipment status webhook events.
 *
 * Processes shipment.status_changed, shipment.delivered, and
 * shipment.failed events by updating order meta and adding
 * order notes.
 *
 * @since 1.0.0
 */
class ShipmentStatusHandler {

	/**
	 * Order meta key for tracking status.
	 *
	 * @var string
	 */
	const META_TRACKING_STATUS = '_shipbg_tracking_status';

	/**
	 * Handle a shipment status webhook event.
	 *
	 * Extracts order_ref from the payload, finds the corresponding
	 * WooCommerce order, updates tracking status meta, adds an order
	 * note, and fires the `shipbg_tracking_status_changed` action.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $payload Webhook payload.
	 *
	 * @return void
	 */
	public function handle( $payload ) {
		$data = $this->extract_data( $payload );

		if ( empty( $data ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Shipment status event missing data.' );
			return;
		}

		$order_ref = isset( $data['order_ref'] ) ? (string) $data['order_ref'] : '';

		if ( '' === $order_ref ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Shipment status event missing order_ref.' );
			return;
		}

		$order = $this->find_order_by_ref( $order_ref );

		if ( ! $order ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Order not found for order_ref: ' . $order_ref );
			return;
		}

		$new_status = isset( $data['status'] ) ? sanitize_text_field( (string) $data['status'] ) : '';
		$event_type = isset( $payload['event'] ) ? (string) $payload['event'] : 'shipment.status_changed';

		$this->update_tracking_status( $order, $new_status, $event_type, $data );
	}

	/**
	 * Update the tracking status on an order.
	 *
	 * Stores the new status in order meta, adds an order note,
	 * fires the status changed action, and handles delivery
	 * auto-completion.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order            $order      WooCommerce order.
	 * @param string               $new_status New tracking status.
	 * @param string               $event_type Webhook event type.
	 * @param array<string, mixed> $data       Webhook event data.
	 *
	 * @return void
	 */
	private function update_tracking_status( $order, $new_status, $event_type, $data ) {
		$old_status = $order->get_meta( self::META_TRACKING_STATUS );

		if ( ! is_string( $old_status ) ) {
			$old_status = '';
		}

		if ( '' !== $new_status ) {
			$order->update_meta_data( self::META_TRACKING_STATUS, $new_status );
			$order->save();
		}

		$message = $this->build_note_message( $new_status, $event_type, $data );

		/**
		 * Filters the order note message for webhook shipment status events.
		 *
		 * @since 1.0.0
		 *
		 * @param string               $message    The note message.
		 * @param \WC_Order            $order      The WooCommerce order.
		 * @param string               $event_type The webhook event type.
		 * @param array<string, mixed> $data       The webhook event data.
		 */
		$message = apply_filters( 'shipbg_order_note_message', $message, $order, $event_type, $data );

		$order->add_order_note( $message );

		if ( '' !== $new_status && $new_status !== $old_status ) {
			/**
			 * Fires when the tracking status changes for an order via webhook.
			 *
			 * @since 1.0.0
			 *
			 * @param string    $old_status Previous tracking status.
			 * @param string    $new_status New tracking status.
			 * @param \WC_Order $order      The WooCommerce order instance.
			 */
			do_action( 'shipbg_tracking_status_changed', $old_status, $new_status, $order );
		}

		if ( 'delivered' === $new_status || 'shipment.delivered' === $event_type ) {
			$this->handle_delivered( $order );
		}
	}

	/**
	 * Build a human-readable note message for the status event.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $status     New status string.
	 * @param string               $event_type Webhook event type.
	 * @param array<string, mixed> $data       Webhook event data.
	 *
	 * @return string Formatted order note.
	 */
	private function build_note_message( $status, $event_type, $data ) {
		$carrier = isset( $data['carrier'] ) ? sanitize_text_field( (string) $data['carrier'] ) : '';

		if ( 'shipment.delivered' === $event_type || 'delivered' === $status ) {
			return sprintf(
				/* translators: %s: Carrier name. */
				__( 'ShipBG: Shipment delivered (%s).', 'shipbg-for-woocommerce' ),
				$carrier ? $carrier : __( 'unknown carrier', 'shipbg-for-woocommerce' )
			);
		}

		if ( 'shipment.failed' === $event_type || 'failed' === $status || 'failed_delivery' === $status ) {
			return sprintf(
				/* translators: %s: Carrier name. */
				__( 'ShipBG: Shipment delivery failed (%s).', 'shipbg-for-woocommerce' ),
				$carrier ? $carrier : __( 'unknown carrier', 'shipbg-for-woocommerce' )
			);
		}

		if ( $status && $carrier ) {
			return sprintf(
				/* translators: %1$s: Status, %2$s: Carrier name. */
				__( 'ShipBG: Shipment status changed to %1$s (%2$s).', 'shipbg-for-woocommerce' ),
				$status,
				$carrier
			);
		}

		if ( $status ) {
			return sprintf(
				/* translators: %s: Status. */
				__( 'ShipBG: Shipment status changed to %s.', 'shipbg-for-woocommerce' ),
				$status
			);
		}

		return __( 'ShipBG: Shipment status updated via webhook.', 'shipbg-for-woocommerce' );
	}

	/**
	 * Handle delivered status with optional auto-completion.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order.
	 *
	 * @return void
	 */
	private function handle_delivered( $order ) {
		/**
		 * Filters whether to auto-complete orders on delivery.
		 *
		 * Return true to automatically set the WooCommerce order status
		 * to 'completed' when a delivery webhook is received.
		 *
		 * @since 1.0.0
		 *
		 * @param bool      $auto_complete Whether to auto-complete. Default false.
		 * @param \WC_Order $order         The WooCommerce order instance.
		 */
		$auto_complete = apply_filters( 'shipbg_auto_complete_on_delivery', false, $order );

		if ( $auto_complete ) {
			$order->update_status(
				'completed',
				__( 'Order auto-completed: shipment delivered (ShipBG webhook).', 'shipbg-for-woocommerce' )
			);
		}
	}

	/**
	 * Extract the data object from a webhook payload.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $payload Full webhook payload.
	 *
	 * @return array<string, mixed> Event data array, or empty array on failure.
	 */
	private function extract_data( $payload ) {
		if ( ! is_array( $payload ) ) {
			return array();
		}

		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			return $payload['data'];
		}

		return $payload;
	}

	/**
	 * Find a WooCommerce order by its ShipBG order reference.
	 *
	 * @since 1.0.0
	 *
	 * @param string $order_ref The order reference from the webhook payload.
	 *
	 * @return \WC_Order|null The order instance, or null if not found.
	 */
	private function find_order_by_ref( $order_ref ) {
		$orders = wc_get_orders(
			array(
				'meta_key'   => '_shipbg_order_ref', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $order_ref, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'limit'      => 1,
			)
		);

		if ( ! empty( $orders ) && is_array( $orders ) ) {
			return $orders[0];
		}

		return null;
	}
}
