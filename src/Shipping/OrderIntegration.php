<?php
/**
 * OrderIntegration file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Core\Logger;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\TrackingService;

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
		add_action( 'shipbg_shipment_created', array( $this, 'on_shipment_created' ), 10, 3 );
		add_action( 'shipbg_label_generated', array( $this, 'on_label_generated' ), 10, 2 );
		add_action( 'shipbg_shipment_cancelled', array( $this, 'on_shipment_cancelled' ), 10, 2 );
		add_action( 'shipbg_tracking_status_changed', array( $this, 'on_tracking_status_changed' ), 10, 3 );

		// Email hooks.
		add_action( 'woocommerce_email_order_meta', array( $this, 'add_tracking_to_email' ), 10, 4 );
	}

	/**
	 * Handle shipment created event.
	 *
	 * Adds an order note when a shipment is created for an order. Batch items
	 * (`batch_id` in `$data`) already get the batch note, and shipments created
	 * without an order have nowhere to put one.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $shipment The created shipment data.
	 * @param array<string, mixed> $data     The payload sent to the API, or the batch item plus `batch_id`.
	 * @param \WC_Order|null       $order    The WooCommerce order, or null without one.
	 *
	 * @return void
	 */
	public function on_shipment_created( $shipment, $data, ?\WC_Order $order ) {
		if ( null === $order || isset( $data['batch_id'] ) ) {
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
		 * @param array<string, mixed> $data   The payload sent to the API.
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

		// TrackingService stores events newest first.
		$description = '';
		if ( isset( $tracking_data[0]['description'] ) ) {
			$description = $tracking_data[0]['description'];
		}

		// Show the store-language status name; a status without a label keeps its own code.
		$status_name = TrackingService::status_label( (string) $new_status, substr( get_locale(), 0, 2 ) );
		if ( '' === $status_name ) {
			$status_name = $new_status;
		}

		// Build the note message.
		if ( $description ) {
			$message = sprintf(
				/* translators: %1$s: Status, %2$s: Description */
				__( 'Shipment status: %1$s. %2$s', 'shipbg-for-woocommerce' ),
				$status_name,
				$description
			);
		} else {
			$message = sprintf(
				/* translators: %s: Status */
				__( 'Shipment status: %s.', 'shipbg-for-woocommerce' ),
				$status_name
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

		$this->apply_order_status_for_tracking( $order, (string) $new_status );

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
	 * Move the order to the status its tracking status calls for, if any.
	 *
	 * Today that is delivered → completed when `shipbg_auto_complete_on_delivery`
	 * allows it. Integrations can pick another target, or none, per tracking status.
	 *
	 * @since 1.10.0
	 *
	 * @param \WC_Order $order           The WooCommerce order.
	 * @param string    $tracking_status The new tracking status.
	 *
	 * @return void
	 */
	private function apply_order_status_for_tracking( $order, string $tracking_status ): void {
		$default_target = null;
		if ( 'delivered' === $tracking_status ) {
			/**
			 * Filter to enable auto-complete on delivery.
			 *
			 * @since 1.0.0
			 *
			 * @param bool      $auto_complete Whether to auto-complete the order.
			 * @param \WC_Order $order         The WooCommerce order.
			 */
			$auto_complete  = apply_filters( 'shipbg_auto_complete_on_delivery', false, $order );
			$default_target = $auto_complete ? 'completed' : null;
		}

		$current_status = $order->get_status();

		/**
		 * Filters the order status an order moves to when its tracking status changes.
		 *
		 * Fires after the tracking status change is saved on the order and noted.
		 * The default target is `completed` for `delivered` when
		 * `shipbg_auto_complete_on_delivery` allows it, otherwise null (no change).
		 * Return a registered order status slug (with or without the `wc-` prefix),
		 * or null for no change. A target that is not a registered status is ignored
		 * and logged. A target that differs from the default never moves an order out
		 * of `refunded`, `cancelled` or `failed`; the default keeps today's behaviour.
		 *
		 * @since 1.10.0
		 *
		 * @param string|null $target_status   Order status to move to, or null for none.
		 * @param string      $tracking_status The new tracking status.
		 * @param \WC_Order   $order           The WooCommerce order.
		 * @param string      $current_status  The order's current status, without the `wc-` prefix.
		 */
		$target = apply_filters( 'shipbg_tracking_order_status', $default_target, $tracking_status, $order, $current_status );

		if ( $target !== $default_target ) {
			$target = $this->validated_target_status( $target, $default_target, $order, $current_status );
		}

		if ( null === $target ) {
			return;
		}

		$order->update_status( $target );
		$order->save();

		$new_order_status = $order->get_status();
		if ( $new_order_status !== $current_status ) {
			/**
			 * Fires after a tracking status moved an order to another status.
			 *
			 * The new order status is already saved.
			 *
			 * @since 1.10.0
			 *
			 * @param \WC_Order $order           The WooCommerce order.
			 * @param string    $from            Order status before, without the `wc-` prefix.
			 * @param string    $to              Order status now, without the `wc-` prefix.
			 * @param string    $tracking_status The tracking status that caused the move.
			 */
			do_action( 'shipbg_tracking_order_status_applied', $order, $current_status, $new_order_status, $tracking_status );
		}
	}

	/**
	 * Check a filter-chosen target status; an unusable one falls back to the default.
	 *
	 * @param mixed       $target         Value the filter returned.
	 * @param string|null $default_target Status today's code would apply.
	 * @param \WC_Order   $order          The WooCommerce order.
	 * @param string      $current_status Current order status.
	 *
	 * @return string|null Status slug without prefix, or null for no change.
	 */
	private function validated_target_status( $target, ?string $default_target, $order, string $current_status ): ?string {
		if ( null === $target ) {
			return null;
		}

		$slug = is_string( $target ) ? preg_replace( '/^wc-/', '', $target, 1 ) : null;
		if ( null === $slug || ! array_key_exists( 'wc-' . $slug, wc_get_order_statuses() ) ) {
			Logger::error( sprintf( 'shipbg_tracking_order_status returned an unregistered status for order %d; ignored.', $order->get_id() ) );
			return $default_target;
		}

		if ( in_array( $current_status, array( 'refunded', 'cancelled', 'failed' ), true ) ) {
			Logger::error( sprintf( 'shipbg_tracking_order_status cannot move order %d out of "%s"; ignored.', $order->get_id(), $current_status ) );
			return $default_target;
		}

		return $slug;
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
