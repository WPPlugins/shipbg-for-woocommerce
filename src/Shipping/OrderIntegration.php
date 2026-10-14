<?php
/**
 * OrderIntegration file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Services\CarrierService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Order integration handler.
 *
 * Hooks into ShipBG action hooks to:
 * - Add WooCommerce order notes for shipment lifecycle events
 * - Handle order status transitions based on shipment events
 * - Add tracking information to customer emails
 *
 * @since 1.0.0
 */
class OrderIntegration {

	/**
	 * Initialize hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function init_hooks() {
		// Shipment lifecycle hooks.
		add_action( 'shipbg_shipment_created', array( $this, 'on_shipment_created' ), 10, 2 );
		add_action( 'shipbg_label_generated', array( $this, 'on_label_generated' ), 10, 2 );
		add_action( 'shipbg_shipment_cancelled', array( $this, 'on_shipment_cancelled' ), 10, 2 );
		add_action( 'shipbg_tracking_status_changed', array( $this, 'on_tracking_status_changed' ), 10, 3 );

		// Email hooks.
		add_action( 'woocommerce_email_order_meta', array( $this, 'add_tracking_to_email' ), 10, 4 );
	}

	/**
	 * Handle shipment created event.
	 *
	 * Adds an order note when a shipment is created.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $shipment The created shipment data.
	 * @param array<string, mixed> $data     The data sent to the API.
	 *
	 * @return void
	 */
	public function on_shipment_created( $shipment, $data ) {
		// Extract order ID from the shipment data.
		if ( ! isset( $data['order_ref'] ) ) {
			return;
		}

		$order_id = (int) $data['order_ref'];
		$order    = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		// Extract carrier from shipment data.
		$carrier = isset( $shipment['carrier'] ) ? $shipment['carrier'] : 'Unknown';

		// Build the note message.
		$message = sprintf(
			/* translators: %s: Carrier name */
			__( 'ShipBG shipment created (%s). Status: draft.', 'shipbg-for-woocommerce' ),
			$carrier
		);

		/**
		 * Filter the order note message for shipment created event.
		 *
		 * @since 1.0.0
		 *
		 * @param string              $message The note message.
		 * @param \WC_Order           $order   The WooCommerce order.
		 * @param string              $event   The event type ('shipment_created').
		 * @param array<string, mixed> $data   The shipment data.
		 */
		$message = apply_filters( 'shipbg_order_note_message', $message, $order, 'shipment_created', $data );

		$order->add_order_note( $message );
	}

	/**
	 * Handle label generated event.
	 *
	 * Adds an order note with tracking code when a label is generated.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $shipment The shipment data from ShipBG API.
	 * @param \WC_Order            $order    The WooCommerce order.
	 *
	 * @return void
	 */
	public function on_label_generated( $shipment, $order ) {
		if ( ! $order ) {
			return;
		}

		// Extract tracking code and carrier.
		$tracking_code = isset( $shipment['tracking_code'] ) ? $shipment['tracking_code'] : '';
		$carrier       = isset( $shipment['carrier'] ) ? CarrierService::display_name( (string) $shipment['carrier'] ) : 'Unknown';

		if ( ! $tracking_code ) {
			return;
		}

		// Build the note message.
		$message = sprintf(
			/* translators: %1$s: Tracking code, %2$s: Carrier name */
			__( 'Shipping label generated. Tracking: %1$s. Carrier: %2$s.', 'shipbg-for-woocommerce' ),
			$tracking_code,
			$carrier
		);

		/**
		 * Filter the order note message for label generated event.
		 *
		 * @since 1.0.0
		 *
		 * @param string              $message The note message.
		 * @param \WC_Order           $order   The WooCommerce order.
		 * @param string              $event   The event type ('label_generated').
		 * @param array<string, mixed> $data   The shipment data.
		 */
		$message = apply_filters( 'shipbg_order_note_message', $message, $order, 'label_generated', $shipment );

		$order->add_order_note( $message );
	}

	/**
	 * Handle shipment cancelled event.
	 *
	 * Adds an order note when a shipment is cancelled.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $shipment_id The ShipBG shipment UUID.
	 * @param array<string, mixed> $result      The API response.
	 *
	 * @return void
	 */
	public function on_shipment_cancelled( $shipment_id, $result ) {
		// We need to find the order by shipment ID.
		// Query order meta for the shipment ID.
		$orders = wc_get_orders(
			array(
				'meta_key'   => '_shipbg_shipment_id',
				'meta_value' => $shipment_id,
				'limit'      => 1,
			)
		);

		if ( empty( $orders ) ) {
			return;
		}

		$order = $orders[0];

		// Build the note message.
		$message = __( 'ShipBG shipment cancelled.', 'shipbg-for-woocommerce' );

		/**
		 * Filter the order note message for shipment cancelled event.
		 *
		 * @since 1.0.0
		 *
		 * @param string              $message The note message.
		 * @param \WC_Order           $order   The WooCommerce order.
		 * @param string              $event   The event type ('shipment_cancelled').
		 * @param array<string, mixed> $data   The API response.
		 */
		$message = apply_filters( 'shipbg_order_note_message', $message, $order, 'shipment_cancelled', $result );

		$order->add_order_note( $message );
	}

	/**
	 * Handle tracking status changed event.
	 *
	 * Adds an order note when tracking status changes, and optionally
	 * marks the order as completed when delivered.
	 *
	 * @since 1.0.0
	 *
	 * @param string    $old_status Previous tracking status.
	 * @param string    $new_status New tracking status.
	 * @param \WC_Order $order      The WooCommerce order instance.
	 *
	 * @return void
	 */
	public function on_tracking_status_changed( $old_status, $new_status, $order ) {
		if ( ! $order ) {
			return;
		}

		// Get the tracking data from order meta.
		$tracking_data = $order->get_meta( '_shipbg_tracking_events' );
		if ( ! is_array( $tracking_data ) || empty( $tracking_data ) ) {
			$tracking_data = array();
		}

		// Get the latest tracking event for description.
		$description = '';
		if ( ! empty( $tracking_data ) ) {
			$latest_event = end( $tracking_data );
			if ( isset( $latest_event['description'] ) ) {
				$description = $latest_event['description'];
			}
		}

		// Build the note message.
		if ( $description ) {
			$message = sprintf(
				/* translators: %1$s: Status, %2$s: Description */
				__( 'Shipment status: %1$s. %2$s', 'shipbg-for-woocommerce' ),
				$new_status,
				$description
			);
		} else {
			$message = sprintf(
				/* translators: %s: Status */
				__( 'Shipment status: %s.', 'shipbg-for-woocommerce' ),
				$new_status
			);
		}

		/**
		 * Filter the order note message for tracking status changed event.
		 *
		 * @since 1.0.0
		 *
		 * @param string    $message The note message.
		 * @param \WC_Order $order   The WooCommerce order.
		 * @param string    $event   The event type ('tracking_status_changed').
		 * @param array     $data    The tracking data.
		 */
		$message = apply_filters( 'shipbg_order_note_message', $message, $order, 'tracking_status_changed', $tracking_data );

		$order->add_order_note( $message );

		// Handle delivered status.
		if ( 'delivered' === $new_status ) {
			$this->handle_delivered_status( $order );
		}

		// Handle failed delivery status.
		if ( 'failed_delivery' === $new_status ) {
			$this->handle_failed_delivery_status( $order );
		}

		// Handle returned status.
		if ( 'returned' === $new_status ) {
			$this->handle_returned_status( $order );
		}
	}

	/**
	 * Handle delivered status.
	 *
	 * Optionally marks the order as completed if the filter is enabled.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return void
	 */
	private function handle_delivered_status( $order ) {
		/**
		 * Filter to enable auto-complete on delivery.
		 *
		 * @since 1.0.0
		 *
		 * @param bool      $auto_complete Whether to auto-complete the order.
		 * @param \WC_Order $order         The WooCommerce order.
		 */
		$auto_complete = apply_filters( 'shipbg_auto_complete_on_delivery', false, $order );

		if ( $auto_complete ) {
			$order->update_status( 'completed' );
			$order->save();
		}
	}

	/**
	 * Handle failed delivery status.
	 *
	 * Adds an order note with error details but does not change order status.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return void
	 */
	private function handle_failed_delivery_status( $order ) {
		// Get the last error message from order meta if available.
		$error_message = $order->get_meta( '_shipbg_last_error' );

		if ( $error_message ) {
			$note = sprintf(
				/* translators: %s: Error message */
				__( 'Delivery attempt failed: %s', 'shipbg-for-woocommerce' ),
				$error_message
			);
		} else {
			$note = __( 'Delivery attempt failed.', 'shipbg-for-woocommerce' );
		}

		$order->add_order_note( $note );
	}

	/**
	 * Handle returned status.
	 *
	 * Adds an order note but does not auto-refund.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return void
	 */
	private function handle_returned_status( $order ) {
		$note = __( 'Shipment returned to sender.', 'shipbg-for-woocommerce' );
		$order->add_order_note( $note );
	}

	/**
	 * Add tracking information to customer emails.
	 *
	 * Hooks into woocommerce_email_order_meta to add tracking code
	 * and carrier information to customer emails.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order         The WooCommerce order.
	 * @param bool      $sent_to_admin Whether the email is sent to admin.
	 * @param bool      $plain_text    Whether the email is plain text.
	 * @param \WC_Email $email         The email object.
	 *
	 * @return void
	 */
	public function add_tracking_to_email( $order, $sent_to_admin, $plain_text, $email ) {
		// Only add tracking to customer emails, not admin emails.
		if ( $sent_to_admin ) {
			return;
		}

		// Only add tracking to specific email types.
		$email_id = $email->id;
		if ( ! in_array( $email_id, array( 'customer_completed_order', 'customer_note' ), true ) ) {
			return;
		}

		// Get tracking code from order meta.
		$tracking_code = $order->get_meta( '_shipbg_tracking_code' );
		if ( ! $tracking_code ) {
			return;
		}

		// Get carrier from order meta.
		$carrier = $order->get_meta( '_shipbg_carrier' );
		if ( ! $carrier ) {
			$carrier = 'Unknown';
		}

		// Build the tracking info display.
		$tracking_info = sprintf(
			/* translators: %1$s: Tracking code, %2$s: Carrier name */
			__( 'Tracking Code: %1$s (%2$s)', 'shipbg-for-woocommerce' ),
			$tracking_code,
			$carrier
		);

		/**
		 * Filter the tracking information displayed in emails.
		 *
		 * @since 1.0.0
		 *
		 * @param string    $tracking_info The tracking info HTML/text.
		 * @param \WC_Order $order         The WooCommerce order.
		 * @param \WC_Email $email         The email object.
		 */
		$tracking_info = apply_filters( 'shipbg_email_tracking_info', $tracking_info, $order, $email );

		if ( $plain_text ) {
			echo wp_kses_post( $tracking_info ) . "\n";
		} else {
			echo '<p>' . wp_kses_post( $tracking_info ) . '</p>';
		}
	}
}
