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

	use ResolvesWebhookOrder;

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

		$order = $this->resolve_order_from_data( $data );

		if ( ! $order ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Order not found for shipment_id: ' . ( isset( $data['shipment_id'] ) ? (string) $data['shipment_id'] : '(missing)' ) );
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
}
