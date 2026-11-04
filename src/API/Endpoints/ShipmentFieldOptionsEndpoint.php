<?php
/**
 * ShipmentFieldOptionsEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.10.2
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\API\Endpoints;

defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Services\AuthService;

/**
 * Shipment Field Options Endpoint class.
 *
 * GET /wp-json/shipbg/v1/carrier-accounts/{accountId}/shipment-fields/{fieldKey}/options
 *
 * A thin proxy of the backend lookup behind a per-shipment field the backend describes with a `source`
 * (the offices and lockers a merchant can hand a parcel in at). Same capability as the other order
 * box routes; the REST nonce is checked by WordPress. Only `q`, `value`, `limit` and `offset` are
 * forwarded, and the backend's options (or its error, unchanged) come back.
 *
 * @since 1.10.2
 */
final class ShipmentFieldOptionsEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'carrier-accounts';

	/**
	 * Query parameters forwarded to the backend, in the backend's own names.
	 *
	 * @var list<string>
	 */
	private const FORWARDED = array( 'q', 'value', 'limit', 'offset' );

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<account_id>[A-Za-z0-9-]+)/shipment-fields/(?P<field_key>[A-Za-z0-9_]+)/options',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $this->operation_permission( 'create_shipment' ),
					'args'                => array(
						'q'      => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'value'  => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'limit'  => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'offset' => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Look the options up in the backend.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		$params = array();
		foreach ( self::FORWARDED as $name ) {
			$value = $request->get_param( $name );
			if ( null !== $value && '' !== (string) $value ) {
				$params[ $name ] = $value;
			}
		}

		$client = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), ( new AuthService() )->get_token() );

		try {
			$result = $client->get(
				sprintf(
					'carrier-accounts/%s/shipment-fields/%s/options',
					rawurlencode( (string) $request->get_param( 'account_id' ) ),
					rawurlencode( (string) $request->get_param( 'field_key' ) )
				),
				$params,
				array( 'headers' => array( 'Accept-Language' => Client::accept_language() ) )
			);
		} catch ( ApiException $e ) {
			return $this->problem_response( $e );
		}

		return $this->success_response( $result );
	}
}
