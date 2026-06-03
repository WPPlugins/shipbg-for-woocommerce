<?php
/**
 * TrackingDisplay file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\Services\TrackingService;

/**
 * Tracking Display class.
 */
class TrackingDisplay {

	/**
	 * Tracking service instance.
	 *
	 * @var TrackingService
	 */
	private $tracking_service;

	/**
	 * Constructor.
	 *
	 * @param TrackingService $tracking_service Tracking service instance.
	 */
	public function __construct( TrackingService $tracking_service ) {
		$this->tracking_service = $tracking_service;
	}

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_tracking_timeline' ), 10, 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );
	}

	/**
	 * Enqueue styles and scripts.
	 *
	 * @return void
	 */
	public function enqueue_styles() {
		// Only load on relevant pages to improve performance.
		if ( ! is_account_page() && ! is_order_received_page() ) { // @phpstan-ignore-line
			return;
		}

		if ( ! is_view_order_page() && ! is_order_received_page() ) { // @phpstan-ignore-line
			return;
		}

		wp_enqueue_style(
			'shipbg-tracking',
			plugins_url( 'assets/css/frontend/tracking.css', SHIPBG_PLUGIN_FILE ),
			array(),
			SHIPBG_VERSION
		);

		wp_enqueue_script(
			'shipbg-rest-client',
			plugins_url( 'assets/js/utils/rest-client.js', SHIPBG_PLUGIN_FILE ),
			array( 'jquery' ),
			SHIPBG_VERSION,
			true
		);

		wp_localize_script(
			'shipbg-rest-client',
			'shipbg_rest',
			array(
				'base_url'   => rest_url( 'shipbg/v1/' ),
				'rest_nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);

		wp_enqueue_script(
			'shipbg-tracking-js',
			plugins_url( 'assets/js/frontend/tracking.js', SHIPBG_PLUGIN_FILE ),
			array( 'jquery', 'shipbg-rest-client' ),
			SHIPBG_VERSION,
			true
		);

		wp_localize_script(
			'shipbg-tracking-js',
			'shipbg_tracking_params',
			array(
				'loading_text' => __( 'Refreshing...', 'shipbg-for-woocommerce' ),
			)
		);
	}

	/**
	 * Render the tracking timeline.
	 *
	 * @param \WC_Order|null $order Order object.
	 * @return void
	 */
	public function render_tracking_timeline( $order ) {
		if ( ! $order ) {
			return;
		}

		$tracking_code = $order->get_meta( '_shipbg_tracking_code' );
		if ( empty( $tracking_code ) ) {
			return;
		}

		$events = $order->get_meta( '_shipbg_tracking_events' );
		if ( ! is_array( $events ) ) {
			$events = array();
		}

		/**
		 * Filters the tracking events before display.
		 *
		 * @since 1.0.0
		 *
		 * @param array     $events Tracking events.
		 * @param \WC_Order $order  Order object.
		 */
		$events = apply_filters( 'shipbg_tracking_display_events', $events, $order );

		$carrier = $order->get_meta( '_shipbg_carrier' );

		/**
		 * Filters the template path for the tracking timeline.
		 *
		 * @since 1.0.0
		 *
		 * @param string    $template Template path.
		 * @param \WC_Order $order    Order object.
		 */
		$template = apply_filters( 'shipbg_tracking_timeline_template', 'myaccount/tracking-timeline.php', $order );

		wc_get_template(
			$template,
			array(
				'tracking_code'    => $tracking_code,
				'carrier'          => $carrier,
				'events'           => $events,
				'order_id'         => $order->get_id(), // @phpstan-ignore-line
				'order_key'        => $order->get_order_key(), // @phpstan-ignore-line

				'tracking_service' => $this->tracking_service,
			),
			'shipbg-for-woocommerce/',
			plugin_dir_path( SHIPBG_PLUGIN_FILE ) . 'templates/'
		);
	}

	/**
	 * AJAX handler to refresh tracking information.
	 *
	 * @return void
	 */
	public function ajax_refresh_tracking() {
		check_ajax_referer( 'shipbg_tracking_nonce', 'nonce' );

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		if ( ! $order_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid order ID.', 'shipbg-for-woocommerce' ) ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'shipbg-for-woocommerce' ) ) );
		}

		// Check permissions.
		if ( ! current_user_can( 'view_order', $order_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			// Check order key for guests.
			$order_key = isset( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guest tracking form uses order_key for verification.
			if ( ! $order_key || $order->get_order_key() !== $order_key ) { // @phpstan-ignore-line
				wp_send_json_error( array( 'message' => __( 'Permission denied.', 'shipbg-for-woocommerce' ) ) );
			}
		}

		$shipment_id = $order->get_meta( '_shipbg_shipment_id' );
		if ( ! $shipment_id ) {
			wp_send_json_error( array( 'message' => __( 'No tracking code found.', 'shipbg-for-woocommerce' ) ) );
		}

		try {
			$events = $this->tracking_service->get_events( $shipment_id );
			$this->tracking_service->update_order_from_tracking( $order, $events );

			ob_start();
			$this->render_tracking_timeline( $order );
			$html = ob_get_clean();

			wp_send_json_success( array( 'html' => $html ) );

		} catch ( \Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}
}
