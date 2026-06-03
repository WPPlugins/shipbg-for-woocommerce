<?php
/**
 * BulkOperationsPage file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\ShipmentService;

/**
 * Bulk Operations Page class.
 *
 * Adds a submenu page under WooCommerce for batch shipment management.
 * Registers REST API endpoints for bulk operations:
 * - POST bulk/create-shipment — create a single shipment for an order.
 * - POST bulk/generate-labels — start batch label generation.
 * - GET  bulk/{id}/status — poll batch progress.
 * - GET  bulk/{id}/labels — download merged PDF.
 * - POST bulk/cancel — cancel multiple shipments.
 *
 * Hooks:
 * - Action `shipbg_bulk_labels_completed`: Fires after batch label generation finishes.
 *
 * @since 1.0.0
 */
class BulkOperationsPage {

	/**
	 * Maximum shipments per batch (API limit).
	 *
	 * @var int
	 */
	const BATCH_LIMIT = 200;

	/**
	 * Menu slug for the admin page.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'shipbg-bulk-operations';

	/**
	 * API client instance.
	 *
	 * @var Client|null
	 */
	private $client;

	/**
	 * Shipment service instance.
	 *
	 * @var ShipmentService|null
	 */
	private $shipment_service;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Client|null          $client           API client instance (null if not connected).
	 * @param ShipmentService|null $shipment_service Shipment service instance.
	 */
	public function __construct( $client, $shipment_service ) {
		$this->client           = $client;
		$this->shipment_service = $shipment_service;
	}

	/**
	 * Initialize WordPress hooks.
	 *
	 * Registers the admin menu page, script enqueue hook,
	 * and REST API routes for bulk operations.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Register only the REST API routes (no admin page or scripts).
	 *
	 * Used when bulk operations are handled via the WC orders list
	 * instead of the standalone admin page.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function register_rest_routes_hook(): void {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Register the submenu page under WooCommerce.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_menu_page(): void {
		add_submenu_page(
			'woocommerce',
			__( 'ShipBG Bulk Operations', 'shipbg-for-woocommerce' ),
			__( 'ShipBG Bulk', 'shipbg-for-woocommerce' ),
			'manage_woocommerce',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Render the admin page content.
	 *
	 * Queries orders based on filter parameters and passes data
	 * to the bulk-operations.php template.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'shipbg-for-woocommerce' ) );
		}

		$date_from = '';
		$date_to   = '';
		$status    = 'wc-processing';
		$carrier   = '';

		if ( isset( $_GET['filter_action'] ) ) {
			check_admin_referer( 'shipbg_bulk_filter', 'shipbg_bulk_filter_nonce' );
			$date_from = $this->get_validated_filter_date( 'date_from' );
			$date_to   = $this->get_validated_filter_date( 'date_to' );
			$status    = isset( $_GET['order_status'] ) ? sanitize_text_field( wp_unslash( $_GET['order_status'] ) ) : 'wc-processing';
			$carrier   = isset( $_GET['carrier_filter'] ) ? sanitize_text_field( wp_unslash( $_GET['carrier_filter'] ) ) : '';
		}

		// Build the orders query.
		$query_args = array(
			'limit'   => 100,
			'orderby' => 'date',
			'order'   => 'DESC',
			'status'  => $status,
			'type'    => 'shop_order',
		);

		if ( ! empty( $date_from ) ) {
			$query_args['date_created'] = '>=' . $date_from;
		}

		if ( ! empty( $date_to ) ) {
			if ( isset( $query_args['date_created'] ) ) {
				$query_args['date_created'] .= '...' . $date_to . ' 23:59:59';
			} else {
				$query_args['date_created'] = '<=' . $date_to . ' 23:59:59';
			}
		}

		$orders = wc_get_orders( $query_args );

		// Filter by carrier if specified.
		if ( ! empty( $carrier ) && is_array( $orders ) ) {
			$orders = array_filter(
				$orders,
				function ( $order ) use ( $carrier ) {
					$order_carrier = $order->get_meta( '_shipbg_carrier' );

					if ( empty( $order_carrier ) ) {
						foreach ( $order->get_shipping_methods() as $method ) {
							$mc = $method->get_meta( 'carrier' );
							if ( ! empty( $mc ) ) {
								$order_carrier = (string) $mc;
								break;
							}
						}
					}

					return $order_carrier === $carrier;
				}
			);
		}

		// Get available statuses for the filter dropdown.
		$statuses = array();
		if ( function_exists( 'wc_get_order_statuses' ) ) {
			$statuses = wc_get_order_statuses();
		}

		$template_args = array(
			'orders'      => is_array( $orders ) ? $orders : array(),
			'carriers'    => CarrierService::get_supported_carriers(),
			'date_from'   => $date_from,
			'date_to'     => $date_to,
			'status'      => $status,
			'carrier'     => $carrier,
			'statuses'    => $statuses,
			'batch_limit' => self::BATCH_LIMIT,
		);

		wc_get_template(
			'admin/bulk-operations.php',
			$template_args,
			'',
			SHIPBG_PLUGIN_DIR . 'templates/'
		);
	}

	/**
	 * Validate a bulk filter date field.
	 *
	 * @param string $key Query-string key.
	 * @return string
	 */
	private function get_validated_filter_date( string $key ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only admin filter pagination param; sanitized + regex-validated below.
		if ( ! isset( $_GET[ $key ] ) ) {
			return '';
		}

		$value = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
	}

	/**
	 * Enqueue scripts and styles on the bulk operations page only.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook Current admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue_scripts( string $hook ): void {
		if ( 'woocommerce_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_script(
			'shipbg-bulk-operations',
			SHIPBG_PLUGIN_URL . 'assets/js/admin/bulk-operations.js',
			array( 'jquery' ),
			SHIPBG_VERSION,
			true
		);

		wp_localize_script(
			'shipbg-bulk-operations',
			'shipbgBulk',
			array(
				'restUrl' => esc_url_raw( rest_url( 'shipbg/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => $this->get_i18n_strings(),
			)
		);
	}

	/**
	 * Register REST API routes for bulk operations.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		// POST bulk/create-shipment — create shipment for single order.
		register_rest_route(
			'shipbg/v1',
			'/bulk/create-shipment',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_create_shipment' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'order_id' => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// POST bulk/generate-labels — start batch label generation.
		register_rest_route(
			'shipbg/v1',
			'/bulk/generate-labels',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_generate_labels' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'shipment_ids' => array(
							'required' => true,
							'type'     => 'array',
						),
					),
				),
			)
		);

		// GET bulk/{batch_id}/status — poll batch progress.
		register_rest_route(
			'shipbg/v1',
			'/bulk/(?P<batch_id>[\w-]+)/status',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_batch_status' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'batch_id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// GET bulk/{batch_id}/labels — download merged PDF URL.
		register_rest_route(
			'shipbg/v1',
			'/bulk/(?P<batch_id>[\w-]+)/labels',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_batch_labels' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'batch_id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// POST bulk/cancel — cancel multiple shipments.
		register_rest_route(
			'shipbg/v1',
			'/bulk/cancel',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_cancel_shipments' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'shipment_ids' => array(
							'required' => true,
							'type'     => 'array',
						),
					),
				),
			)
		);
	}

	/**
	 * Permission callback for bulk REST endpoints.
	 *
	 * @since 1.0.0
	 *
	 * @return bool|\WP_Error True if permitted, WP_Error otherwise.
	 */
	public function check_permission() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new \WP_Error(
				'shipbg_rest_forbidden',
				__( 'You do not have permission to access this resource.', 'shipbg-for-woocommerce' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Check if the API client is configured.
	 *
	 * @since 1.0.0
	 *
	 * @return \WP_Error|null Null if configured, WP_Error otherwise.
	 */
	private function require_api_client() {
		if ( ! $this->client || ! $this->shipment_service ) {
			return new \WP_Error(
				'shipbg_not_connected',
				__( 'ShipBG API is not connected. Please configure your API credentials.', 'shipbg-for-woocommerce' ),
				array( 'status' => 503 )
			);
		}

		return null;
	}

	/**
	 * REST handler: create a shipment for a single order.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_create_shipment( \WP_REST_Request $request ) {
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		$shipment_service = $this->shipment_service;
		if ( ! $shipment_service instanceof ShipmentService ) {
			return new \WP_Error(
				'shipbg_not_connected',
				__( 'ShipBG API is not connected. Please configure your API credentials.', 'shipbg-for-woocommerce' ),
				array( 'status' => 503 )
			);
		}

		$order_id = absint( $request->get_param( 'order_id' ) );
		$order    = wc_get_order( $order_id );

		if ( ! $order ) {
			return new \WP_Error(
				'shipbg_order_not_found',
				/* translators: %d: WooCommerce order ID. */
				sprintf( __( 'Order #%d not found.', 'shipbg-for-woocommerce' ), $order_id ),
				array( 'status' => 404 )
			);
		}

		// Skip if shipment already exists.
		$existing = $order->get_meta( ShipmentService::META_SHIPMENT_ID );
		if ( ! empty( $existing ) ) {
			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => array(
						'shipment_id' => $existing,
						'message'     => __( 'Shipment already exists.', 'shipbg-for-woocommerce' ),
					),
				),
				200
			);
		}

		try {
			$shipment = $shipment_service->create_from_order( $order );

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => $shipment,
				),
				201
			);
		} catch ( ApiException $e ) {
			return new \WP_Error(
				'shipbg_api_error',
				$e->getMessage(),
				array( 'status' => $e->get_status_code() )
			);
		} catch ( \InvalidArgumentException $e ) {
			return new \WP_Error(
				'shipbg_invalid_order',
				$e->getMessage(),
				array( 'status' => 400 )
			);
		}
	}

	/**
	 * REST handler: start bulk label generation.
	 *
	 * Proxies to POST /shipments:bulk-generate-labels on the ShipBG API.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_generate_labels( \WP_REST_Request $request ) {
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		$client = $this->client;
		if ( ! $client instanceof Client ) {
			return new \WP_Error(
				'shipbg_not_connected',
				__( 'ShipBG API is not connected. Please configure your API credentials.', 'shipbg-for-woocommerce' ),
				array( 'status' => 503 )
			);
		}

		$shipment_ids = $request->get_param( 'shipment_ids' );

		if ( ! is_array( $shipment_ids ) || empty( $shipment_ids ) ) {
			return new \WP_Error(
				'shipbg_invalid_param',
				__( 'shipment_ids must be a non-empty array.', 'shipbg-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		// Enforce batch limit.
		if ( count( $shipment_ids ) > self::BATCH_LIMIT ) {
			return new \WP_Error(
				'shipbg_batch_limit',
				/* translators: %d: Maximum batch size. */
				sprintf( __( 'Maximum %d shipments per batch.', 'shipbg-for-woocommerce' ), self::BATCH_LIMIT ),
				array( 'status' => 400 )
			);
		}

		// Sanitize IDs.
		$shipment_ids = array_map( 'sanitize_text_field', $shipment_ids );

		// Get first available courier account from the API.
		$carrier_service    = new CarrierService( $this->client );
		$carrier_accounts   = $carrier_service->list_accounts();
		$courier_account_id = ! empty( $carrier_accounts[0]['id'] ) ? (string) $carrier_accounts[0]['id'] : '';

		try {
			$payload = array(
				'shipment_ids' => $shipment_ids,
			);

			if ( ! empty( $courier_account_id ) ) {
				$payload['courier_account_id'] = $courier_account_id;
			}

			$response = $client->post( '/shipments:bulk-generate-labels', $payload, array( 'idempotent' => true ) );
			$data     = isset( $response['data'] ) ? $response['data'] : $response;

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => $data,
				),
				202
			);
		} catch ( ApiException $e ) {
			return new \WP_Error(
				'shipbg_api_error',
				$e->getMessage(),
				array( 'status' => $e->get_status_code() )
			);
		}
	}

	/**
	 * REST handler: poll batch status.
	 *
	 * Proxies to GET /bulk-batches/{batch_id} on the ShipBG API.
	 * When the batch is completed, fires the `shipbg_bulk_labels_completed` action.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_batch_status( \WP_REST_Request $request ) {
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		$client = $this->client;
		if ( ! $client instanceof Client ) {
			return new \WP_Error(
				'shipbg_not_connected',
				__( 'ShipBG API is not connected. Please configure your API credentials.', 'shipbg-for-woocommerce' ),
				array( 'status' => 503 )
			);
		}

		$batch_id = sanitize_text_field( $request->get_param( 'batch_id' ) );

		try {
			$response = $client->get( '/bulk-batches/' . $batch_id );
			$data     = isset( $response['data'] ) ? $response['data'] : $response;

			$status = isset( $data['status'] ) ? (string) $data['status'] : '';

			// Fire action when batch is complete.
			if ( in_array( $status, array( 'completed', 'partial_failure', 'failed' ), true ) ) {
				$results = isset( $data['results'] ) ? $data['results'] : array();

				/**
				 * Fires after bulk label generation completes.
				 *
				 * @since 1.0.0
				 *
				 * @param array  $results  Array of per-shipment results.
				 * @param string $batch_id The batch UUID.
				 * @param string $status   Batch status: completed, partial_failure, failed.
				 * @param array  $data     Full batch data from the API.
				 */
				do_action( 'shipbg_bulk_labels_completed', $results, $batch_id, $status, $data );
			}

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => $data,
				),
				200
			);
		} catch ( ApiException $e ) {
			return new \WP_Error(
				'shipbg_api_error',
				$e->getMessage(),
				array( 'status' => $e->get_status_code() )
			);
		}
	}

	/**
	 * REST handler: get merged labels download URL.
	 *
	 * Proxies to GET /bulk-batches/{batch_id}/labels on the ShipBG API.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_batch_labels( \WP_REST_Request $request ) {
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		$client = $this->client;
		if ( ! $client instanceof Client ) {
			return new \WP_Error(
				'shipbg_not_connected',
				__( 'ShipBG API is not connected. Please configure your API credentials.', 'shipbg-for-woocommerce' ),
				array( 'status' => 503 )
			);
		}

		$batch_id = sanitize_text_field( $request->get_param( 'batch_id' ) );

		try {
			$response = $client->get( '/bulk-batches/' . $batch_id . '/labels' );
			$data     = isset( $response['data'] ) ? $response['data'] : $response;

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => $data,
				),
				200
			);
		} catch ( ApiException $e ) {
			return new \WP_Error(
				'shipbg_api_error',
				$e->getMessage(),
				array( 'status' => $e->get_status_code() )
			);
		}
	}

	/**
	 * REST handler: cancel multiple shipments.
	 *
	 * Proxies to POST /shipments:bulk-cancel on the ShipBG API.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_cancel_shipments( \WP_REST_Request $request ) {
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		$client = $this->client;
		if ( ! $client instanceof Client ) {
			return new \WP_Error(
				'shipbg_not_connected',
				__( 'ShipBG API is not connected. Please configure your API credentials.', 'shipbg-for-woocommerce' ),
				array( 'status' => 503 )
			);
		}

		$shipment_ids = $request->get_param( 'shipment_ids' );

		if ( ! is_array( $shipment_ids ) || empty( $shipment_ids ) ) {
			return new \WP_Error(
				'shipbg_invalid_param',
				__( 'shipment_ids must be a non-empty array.', 'shipbg-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$shipment_ids = array_map( 'sanitize_text_field', $shipment_ids );

		try {
			$response = $client->post(
				'/shipments:bulk-cancel',
				array( 'shipment_ids' => $shipment_ids )
			);
			$data     = isset( $response['data'] ) ? $response['data'] : $response;

			$meta_keys = array(
				ShipmentService::META_SHIPMENT_ID,
				ShipmentService::META_CARRIER,
				'_shipbg_tracking_code',
				'_shipbg_label_url',
				'_shipbg_status',
				'_shipbg_rate_amount',
				'_shipbg_rate_currency',
				'_shipbg_tracking_events',
				'_shipbg_tracking_status',
				'_shipbg_carrier_shipment_id',
			);

			foreach ( $shipment_ids as $sid ) {
				$orders = wc_get_orders(
					array(
						'meta_key'   => '_shipbg_shipment_id',
						'meta_value' => $sid,
						'limit'      => 1,
					)
				);

				if ( ! empty( $orders ) ) {
					$order = $orders[0];
					foreach ( $meta_keys as $key ) {
						$order->delete_meta_data( $key );
					}
					$order->save();
				}
			}

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => $data,
				),
				200
			);
		} catch ( ApiException $e ) {
			return new \WP_Error(
				'shipbg_api_error',
				$e->getMessage(),
				array( 'status' => $e->get_status_code() )
			);
		}
	}

	/**
	 * Get internationalised strings for JavaScript.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Translation strings keyed by identifier.
	 */
	private function get_i18n_strings(): array {
		return array(
			/* translators: %d: Number of selected orders. */
			'selected'            => __( '%d selected', 'shipbg-for-woocommerce' ),
			'noOrdersSelected'    => __( 'No orders without shipments are selected.', 'shipbg-for-woocommerce' ),
			'noShipmentsSelected' => __( 'No orders with shipments are selected.', 'shipbg-for-woocommerce' ),
			'batchLimitExceeded'  => sprintf(
				/* translators: %d: Maximum batch size. */
				__( 'Cannot exceed %d shipments per batch.', 'shipbg-for-woocommerce' ),
				self::BATCH_LIMIT
			),
			/* translators: 1: Number of succeeded shipments, 2: Number of failed shipments. */
			'createComplete'      => __( 'Shipment creation complete: %1$d succeeded, %2$d failed.', 'shipbg-for-woocommerce' ),
			'batchError'          => __( 'Failed to start batch label generation.', 'shipbg-for-woocommerce' ),
			'batchComplete'       => __( 'Batch label generation completed successfully.', 'shipbg-for-woocommerce' ),
			'batchPartialFailure' => __( 'Batch completed with some failures. Check results below.', 'shipbg-for-woocommerce' ),
			'batchFailed'         => __( 'Batch label generation failed.', 'shipbg-for-woocommerce' ),
			'pollTimeout'         => __( 'Batch polling timed out. Please refresh the page to check status.', 'shipbg-for-woocommerce' ),
			/* translators: 1: Number of completed shipments, 2: Total number of shipments. */
			'progressInfo'        => __( '%1$d / %2$d completed', 'shipbg-for-woocommerce' ),
			'confirmCancel'       => __( 'Are you sure you want to cancel the selected shipments? This cannot be undone.', 'shipbg-for-woocommerce' ),
			'cancelComplete'      => __( 'Selected shipments cancelled successfully.', 'shipbg-for-woocommerce' ),
			'cancelError'         => __( 'Failed to cancel shipments.', 'shipbg-for-woocommerce' ),
		);
	}
}
