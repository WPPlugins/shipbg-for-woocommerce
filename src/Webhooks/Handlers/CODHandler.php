<?php
/**
 * CODHandler file.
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
 * Handles COD (Cash on Delivery) webhook events.
 *
 * Processes cod.collected and cod.transferred events by updating
 * order meta and adding informational order notes.
 *
 * @since 1.0.0
 */
class CODHandler {

	/**
	 * Order meta key for COD status.
	 *
	 * @var string
	 */
	const META_COD_STATUS = '_shipbg_cod_status';

	/**
	 * Handle a COD webhook event.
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
			error_log( 'ShipBG Webhook: COD event missing data.' );
			return;
		}

		$order_ref = isset( $data['order_ref'] ) ? (string) $data['order_ref'] : '';

		if ( '' === $order_ref ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: COD event missing order_ref.' );
			return;
		}

		$order = $this->find_order_by_ref( $order_ref );

		if ( ! $order ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Order not found for order_ref: ' . $order_ref );
			return;
		}

		$event_type = isset( $payload['event'] ) ? sanitize_text_field( (string) $payload['event'] ) : '';
		$cod_status = $this->resolve_cod_status( $event_type );

		$order->update_meta_data( self::META_COD_STATUS, $cod_status );
		$order->save();

		$message = $this->build_note_message( $cod_status, $data );
		$order->add_order_note( $message );
	}

	/**
	 * Map the webhook event type to a COD status string.
	 *
	 * @since 1.0.0
	 *
	 * @param string $event_type Webhook event type.
	 *
	 * @return string COD status.
	 */
	private function resolve_cod_status( $event_type ) {
		if ( 'cod.collected' === $event_type ) {
			return 'collected';
		}

		if ( 'cod.transferred' === $event_type ) {
			return 'transferred';
		}

		return sanitize_text_field( $event_type );
	}

	/**
	 * Build the order note message for a COD event.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $cod_status Resolved COD status.
	 * @param array<string, mixed> $data       Webhook event data.
	 *
	 * @return string
	 */
	private function build_note_message( $cod_status, $data ) {
		$amount = isset( $data['amount'] ) ? (string) $data['amount'] : '';

		if ( 'collected' === $cod_status ) {
			if ( '' !== $amount ) {
				return sprintf(
					/* translators: %s: COD amount. */
					__( 'ShipBG: COD payment collected (%s).', 'shipbg-for-woocommerce' ),
					$amount
				);
			}

			return __( 'ShipBG: COD payment collected.', 'shipbg-for-woocommerce' );
		}

		if ( 'transferred' === $cod_status ) {
			if ( '' !== $amount ) {
				return sprintf(
					/* translators: %s: COD amount. */
					__( 'ShipBG: COD payment transferred to merchant (%s).', 'shipbg-for-woocommerce' ),
					$amount
				);
			}

			return __( 'ShipBG: COD payment transferred to merchant.', 'shipbg-for-woocommerce' );
		}

		return sprintf(
			/* translators: %s: COD status. */
			__( 'ShipBG: COD status updated to %s.', 'shipbg-for-woocommerce' ),
			$cod_status
		);
	}

	/**
	 * Extract the data object from a webhook payload.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $payload Full webhook payload.
	 *
	 * @return array<string, mixed>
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
	 * @return \WC_Order|null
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
