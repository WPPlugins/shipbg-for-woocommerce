<?php
/**
 * Services of an order's carrier for the metabox Service select.
 *
 * @package ShipBG\WooCommerce\Admin
 */

namespace ShipBG\WooCommerce\Admin;

use ShipBG\WooCommerce\Core\Capabilities;
use ShipBG\WooCommerce\Services\OrderAddressService;
use ShipBG\WooCommerce\Services\OrderShipmentService;

defined( 'ABSPATH' ) || exit;

/**
 * Admin-ajax `shipbg_order_service_options` (contract 2026-10-28).
 *
 * The metabox renders its Service select with the customer's service only, so
 * opening an order quotes nothing. The first time the merchant opens the select
 * order-metabox.js asks this handler, which quotes the order once and answers
 * `{ options: [{ value, label, disabled, reason }] }`. It never changes the order.
 */
class OrderServiceOptions {

	/**
	 * Admin-ajax action, also the nonce action.
	 */
	public const AJAX_ACTION = 'shipbg_order_service_options';

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Answer the services of the posted order.
	 *
	 * @return void
	 */
	public function handle(): void {
		check_ajax_referer( self::AJAX_ACTION );

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		if ( ! Capabilities::current_user_can( 'create_shipment', $order_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to access this resource.', 'shipbg-for-woocommerce' ) ), 403 );
		}

		if ( 0 === $order_id || ! wc_get_order( $order_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Order not found', 'shipbg-for-woocommerce' ) ), 404 );
		}

		// The parcel the metabox is about to ship, posted like Recalculate's
		// form_data; the recalculation path sanitizes each field it reads.
		$form_data = isset( $_POST['form_data'] ) && is_array( $_POST['form_data'] ) ? wp_unslash( $_POST['form_data'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( null === $form_data ) {
			wp_send_json_error( array( 'message' => __( 'The parcel to quote is missing. Reload the order and try again.', 'shipbg-for-woocommerce' ) ), 400 );
		}

		$result = ( new OrderShipmentService( new SenderSettings(), new OrderAddressService() ) )->service_options( $order_id, $form_data );
		if ( empty( $result['success'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $result['error'] ?? '' ) ) );
		}

		wp_send_json_success( array( 'options' => $result['options'] ) );
	}
}
