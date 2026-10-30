<?php
/**
 * REST proxy for ShipBG order batches.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Services\IntegrationFeatures;
use ShipBG\WooCommerce\Services\LabelService;
use ShipBG\WooCommerce\Services\OrderBatchService;
use ShipBG\WooCommerce\Internal\OrderBatchActivity;

/**
 * Wires the "ShipBG batches" admin screen to the backend order-batch API.
 *
 * Routes (namespace shipbg/v1):
 * - POST order-batches                                  start a batch for order_ids
 * - GET  order-batches/{id}                             one batch; projects results onto orders
 * - POST order-batches/{id}/retry                       send order_ids again
 * - GET  order-batches/{id}/documents/{pack}/{kind}     stream a label pack or packing list
 *
 * @since 1.9.0
 */
class OrderBatchesEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'order-batches';

	/**
	 * Order batch service.
	 *
	 * @var OrderBatchService
	 */
	private $batches;

	/**
	 * Constructor.
	 *
	 * @param OrderBatchService $batches Order batch service.
	 */
	public function __construct( OrderBatchService $batches ) {
		$this->batches = $batches;
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$batch_id = '(?P<id>[0-9a-fA-F-]{36})';
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/activity',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'activity' ),
				'permission_callback' => $this->operation_permission( 'run_bulk' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $batch_id . '/dismiss',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'dismiss' ),
				'permission_callback' => $this->operation_permission( 'run_bulk' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $batch_id . '/seen',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'seen' ),
				'permission_callback' => $this->operation_permission( 'run_bulk' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'start' ),
				'permission_callback' => $this->operation_permission( 'run_bulk' ),
				'args'                => array( 'order_ids' => $this->order_ids_arg() ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $batch_id,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'show' ),
				'permission_callback' => $this->operation_permission( 'run_bulk' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $batch_id . '/retry',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'retry' ),
				'permission_callback' => $this->operation_permission( 'run_bulk' ),
				'args'                => array( 'order_ids' => $this->order_ids_arg() ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $batch_id . '/documents/(?P<document>labels/\d{1,4}x\d{1,4}|packing-list)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'document' ),
				'permission_callback' => $this->operation_permission( 'run_bulk' ),
			)
		);
	}

	/**
	 * Follow only the latest locally known run, including one started in another tab.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function activity() {
		$activity = OrderBatchActivity::pending();
		if ( null === $activity ) {
			return $this->success_response();
		}
		$blocked = $this->feature_gate( true );
		if ( null !== $blocked ) {
			return $blocked;
		}
		try {
			$batch         = $this->batches->get( $activity['id'] );
			$batch['seen'] = $activity['seen'];
			return $this->batch_response( $batch );
		} catch ( ApiException $exception ) {
			return $this->problem_response( $exception );
		}
	}

	/**
	 * Start a batch for the selected orders.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start( $request ) {
		$blocked = $this->feature_gate( false );
		if ( null !== $blocked ) {
			return $blocked;
		}

		try {
			return $this->batch_response( $this->batches->start( (array) $request->get_param( 'order_ids' ) ), 202 );
		} catch ( \InvalidArgumentException $exception ) {
			return $this->error_response( 'shipbg_order_batch_invalid', $exception->getMessage(), 422 );
		} catch ( ApiException $exception ) {
			return $this->problem_response( $exception );
		}
	}

	/**
	 * Mark this completed batch as seen by this WordPress user.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function seen( $request ) {
		OrderBatchActivity::seen( (string) $request->get_param( 'id' ) );
		return $this->success_response( array( 'seen' => true ) );
	}

	/**
	 * Persist a per-user dismissal without calling ShipBG.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dismiss( $request ) {
		if ( ! OrderBatchActivity::dismiss( (string) $request->get_param( 'id' ) ) ) {
			return $this->error_response( 'shipbg_batch_dismiss_failed', __( 'Could not dismiss this run. Try again.', 'shipbg-for-woocommerce' ), 500 );
		}
		return $this->success_response( array( 'dismissed' => true ) );
	}

	/**
	 * One batch with every order; writes the stored results onto the orders.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( $request ) {
		$blocked = $this->feature_gate( true );
		if ( null !== $blocked ) {
			return $blocked;
		}

		try {
			return $this->batch_response( $this->batches->get( (string) $request->get_param( 'id' ) ) );
		} catch ( ApiException $exception ) {
			return $this->problem_response( $exception );
		}
	}

	/**
	 * Send orders of a batch again with their current data.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function retry( $request ) {
		$blocked = $this->feature_gate( false );
		if ( null !== $blocked ) {
			return $blocked;
		}

		try {
			return $this->batch_response(
				$this->batches->retry( (string) $request->get_param( 'id' ), (array) $request->get_param( 'order_ids' ) ),
				202
			);
		} catch ( \InvalidArgumentException $exception ) {
			return $this->error_response( 'shipbg_order_batch_invalid', $exception->getMessage(), 422 );
		} catch ( ApiException $exception ) {
			return $this->problem_response( $exception );
		}
	}

	/**
	 * Add WooCommerce customer names to the admin presentation.
	 *
	 * @param array<string, mixed> $batch Batch returned by ShipBG.
	 * @param int                  $status HTTP status.
	 * @return \WP_REST_Response
	 */
	private function batch_response( array $batch, int $status = 200 ): \WP_REST_Response {
		foreach ( $batch['items'] as &$item ) {
			$order                 = wc_get_order( absint( $item['external_order_id'] ) );
			$item['customer_name'] = $order instanceof \WC_Order ? $order->get_formatted_shipping_full_name() : '';
		}
		unset( $item );
		return $this->success_response( $batch, $status );
	}

	/**
	 * Stream a label pack or the batch packing list.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_Error|void
	 */
	public function document( $request ) {
		$blocked = $this->feature_gate( true );
		if ( null !== $blocked ) {
			return $blocked;
		}

		$document = (string) $request->get_param( 'document' );
		$response = $this->batches->fetch_document( (string) $request->get_param( 'id' ), $document );

		if ( is_wp_error( $response ) ) {
			return $this->error_response( 'shipbg_order_batch_document_unavailable', $response->get_error_message(), 502 );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );

		if ( $status < 200 || $status > 299 || '' === $body ) {
			$decoded = json_decode( $body, true );
			$message = is_array( $decoded ) && isset( $decoded['detail'] ) && is_string( $decoded['detail'] )
				? $decoded['detail']
				: sprintf(
					/* translators: %d: HTTP status code returned by ShipBG. */
					__( 'ShipBG could not return the document (HTTP %d).', 'shipbg-for-woocommerce' ),
					$status
				);

			return $this->error_response( 'shipbg_order_batch_document_unavailable', $message, $status >= 400 ? $status : 502 );
		}

		LabelService::send_label_headers( 'shipbg-' . str_replace( '/', '-', $document ), 'pdf', strlen( $body ), true );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $body is a binary PDF; escaping would corrupt it.
		exit( $body );
	}

	/**
	 * Refuse the request unless ShipBG enabled order batches for this store.
	 *
	 * @param bool $read_only Whether a recent verified answer may be reused.
	 *
	 * @return \WP_Error|null Null when the feature is enabled.
	 */
	private function feature_gate( bool $read_only ) {
		$enabled = $read_only
			? IntegrationFeatures::status_cached( IntegrationFeatures::ORDER_BATCHES )
			: IntegrationFeatures::resolve( IntegrationFeatures::ORDER_BATCHES );

		if ( is_wp_error( $enabled ) ) {
			return $enabled;
		}

		if ( true !== $enabled ) {
			return $this->error_response(
				'shipbg_feature_disabled',
				__( 'ShipBG has not enabled order batches for this store.', 'shipbg-for-woocommerce' ),
				403
			);
		}

		return null;
	}

	/**
	 * Argument schema for a list of order IDs.
	 *
	 * @return array<string, mixed>
	 */
	private function order_ids_arg(): array {
		return array(
			'required' => true,
			'type'     => 'array',
			'items'    => array( 'type' => 'integer' ),
			'minItems' => 1,
		);
	}
}
