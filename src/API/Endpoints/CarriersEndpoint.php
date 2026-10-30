<?php
/**
 * CarriersEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;

/**
 * Carriers Endpoint class
 *
 * Handles carrier disconnect and lookup operations.
 *
 * @since 1.0.0
 */
class CarriersEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'carriers';

	/**
	 * Carrier service instance.
	 *
	 * @var CarrierService
	 */
	private $carrier_service;

	/**
	 * Constructor.
	 *
	 * @param CarrierService $carrier_service Carrier service instance.
	 */
	public function __construct( CarrierService $carrier_service ) {
		$this->carrier_service = $carrier_service;
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\w-]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_carrier' ),
					'permission_callback' => $this->operation_permission( 'manage_carriers' ),
					'args'                => array(
						'id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lookup/hs-codes',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_hs_codes' ),
					'permission_callback' => $this->operation_permission( 'manage_carriers' ),
					'args'                => array(
						'query'        => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'limit'        => array(
							'required'          => false,
							'type'              => 'integer',
							'default'           => 20,
							'sanitize_callback' => array( $this, 'sanitize_integer' ),
						),
						'jurisdiction' => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'source'       => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lookup/econt-agreements',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_econt_agreements' ),
					'permission_callback' => $this->operation_permission( 'manage_carriers' ),
					'args'                => array(
						'account_id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<account_id>[a-zA-Z0-9-]+)/discovery',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_discovery' ),
					'permission_callback' => $this->operation_permission( 'manage_carriers' ),
					'args'                => array(
						'account_id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Pass-through to the backend GET /api/v1/carrier-accounts/{id}/discovery
	 * endpoint. Returns whatever live data the merchant's carrier exposes
	 * (for example products, senders, insurances). Plugin UIs use this to
	 * populate dropdowns instead of asking the merchant to hand-type IDs.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_discovery( \WP_REST_Request $request ) {
		$account_id = $request->get_param( 'account_id' );
		$auth       = new AuthService();
		$token      = $auth->get_token();

		if ( empty( $token ) ) {
			return new \WP_Error(
				'shipbg_not_connected',
				__( 'ShipBG is not connected. Configure the API token first.', 'shipbg-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		try {
			$client   = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$response = $client->get( '/carrier-accounts/' . rawurlencode( $account_id ) . '/discovery' );
		} catch ( ApiException $e ) {
			return new \WP_Error(
				'shipbg_discovery_failed',
				$e->getMessage(),
				array( 'status' => $e->getCode() > 0 ? $e->getCode() : 502 )
			);
		}

		return rest_ensure_response( $response );
	}


	/**
	 * Delete a carrier account.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_carrier( \WP_REST_Request $request ) {
		$account_id = $request->get_param( 'id' );

		if ( empty( $account_id ) ) {
			return $this->error_response( 'missing_account_id', __( 'Account ID is required.', 'shipbg-for-woocommerce' ), 400 );
		}

		try {
			$this->carrier_service->delete_account( $account_id );

			return $this->success_response(
				array( 'message' => __( 'Carrier disconnected successfully.', 'shipbg-for-woocommerce' ) )
			);
		} catch ( ApiException $e ) {
			return $this->problem_response( $e );
		}
	}


	/**
	 * Get HS codes.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_hs_codes( \WP_REST_Request $request ) {
		$query        = $request->get_param( 'query' );
		$limit        = $request->get_param( 'limit' );
		$jurisdiction = strtoupper( trim( (string) $request->get_param( 'jurisdiction' ) ) );
		$source       = trim( (string) $request->get_param( 'source' ) );

		$auth  = new AuthService();
		$token = $auth->get_token();

		if ( empty( $token ) ) {
			return $this->error_response( 'not_connected', __( 'Not connected to ShipBG.', 'shipbg-for-woocommerce' ), 403 );
		}

		$api_url = rtrim( (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url(), '/' );

		if ( empty( $api_url ) ) {
			return $this->error_response( 'missing_api_url', __( 'ShipBG API URL not configured.', 'shipbg-for-woocommerce' ), 403 );
		}

		try {
			$client    = new Client( $api_url, $token );
			$api_query = array(
				'q'         => $query,
				'limit'     => min( (int) $limit, 20 ),
				'leaf_only' => true,
			);
			if ( '' !== $jurisdiction ) {
				$api_query['jurisdiction'] = $jurisdiction;
			}
			if ( '' !== $source ) {
				$api_query['source'] = $source;
			}

			$response = $client->get( '/hs-codes', $api_query );

			$results = array();
			if ( is_array( $response ) ) {
				foreach ( $response as $item ) {
					if ( isset( $item['hscode'], $item['description'] ) ) {
						$item_source       = isset( $item['source'] ) ? (string) $item['source'] : '';
						$item_jurisdiction = isset( $item['jurisdiction'] ) ? (string) $item['jurisdiction'] : '';
						$item_version      = isset( $item['hts_version'] ) ? (string) $item['hts_version'] : '';
						$catalog_label     = self::hs_catalog_label( $item_source, $item_jurisdiction, $item_version );
						$results[]         = array(
							'id'           => $item['hscode'],
							'text'         => '[' . $catalog_label . '] ' . $item['hscode'] . ' — ' . $item['description'],
							'source'       => $item_source,
							'jurisdiction' => $item_jurisdiction,
							'version'      => $item_version,
						);
					}
				}
			}

			return $this->success_response( array( 'results' => $results ) );
		} catch ( ApiException $e ) {
			return $this->problem_response( $e );
		}
	}

	/**
	 * Build an explicit source label for an HS catalog result.
	 *
	 * @param string $source       Catalog source identifier.
	 * @param string $jurisdiction Catalog jurisdiction.
	 * @param string $version      Catalog version.
	 *
	 * @return string
	 */
	private static function hs_catalog_label( string $source, string $jurisdiction, string $version ): string {
		$known_labels = array(
			'eu_cn_taric' => 'EU CN/TARIC',
			'usitc_hts'   => 'US HTS',
		);
		$label        = $known_labels[ $source ] ?? trim( strtoupper( $jurisdiction . ' ' . str_replace( '_', ' ', $source ) ) );

		return trim( $label . ' ' . $version );
	}



	/**
	 * Get Econt agreements.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_econt_agreements( \WP_REST_Request $request ) {
		$account_id = $request->get_param( 'account_id' );

		if ( empty( $account_id ) ) {
			return $this->error_response( 'missing_account_id', __( 'Account ID is required.', 'shipbg-for-woocommerce' ), 400 );
		}

		try {
			$agreements = $this->carrier_service->get_econt_agreements( $account_id );
			return $this->success_response( array( 'agreements' => $agreements ) );
		} catch ( ApiException $e ) {
			return $this->problem_response( $e );
		}
	}
}
