<?php
/**
 * ShipmentStatusHandler file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Webhooks\Handlers;

defined( 'ABSPATH' ) || exit;

/**
 * Projects backend shipment lifecycle events onto WooCommerce order meta.
 *
 * @since 1.0.0
 */
class ShipmentStatusHandler {

	use ResolvesWebhookOrder;

	/**
	 * Order meta key for shipment lifecycle status.
	 *
	 * @var string
	 */
	const META_SHIPMENT_STATUS = '_shipbg_status';

	/**
	 * Store the backend's exact shipment lifecycle status.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $payload Webhook payload.
	 * @return void
	 */
	public function handle( $payload ) {
		$data = $this->extract_data( $payload );

		if ( empty( $data ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Shipment status event missing data.' );
			return;
		}

		$order = $this->resolve_order_from_data( $data );

		if ( ! $order ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Order not found for shipment_id: ' . ( isset( $data['shipment_id'] ) ? (string) $data['shipment_id'] : '(missing)' ) );
			return;
		}

		$new_status = isset( $data['new_status'] ) && is_string( $data['new_status'] )
			? $data['new_status']
			: '';

		if ( '' === $new_status ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: shipment.status_changed event missing new_status.' );
			return;
		}

		$order->update_meta_data( self::META_SHIPMENT_STATUS, $new_status );
		$order->save();
	}
}
