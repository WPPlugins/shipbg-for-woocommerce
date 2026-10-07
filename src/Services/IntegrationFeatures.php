<?php
/**
 * Backend-owned integration feature lookup.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Services;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Core\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves enabled features from the backend-assigned integration context.
 */
final class IntegrationFeatures {

	public const EDITABLE_COD_AMOUNT = 'editable_cod_amount';

	/**
	 * Backend transport shared by checkout field and fragment rendering.
	 *
	 * @var Client|null
	 */
	private $client;

	/**
	 * Request-local effective Econt postcode feature state.
	 *
	 * @var bool|null
	 */
	private $econt_bg_city_postcode;

	/**
	 * Constructor.
	 *
	 * @param Client|null $client Backend client, or null when disconnected.
	 */
	public function __construct( ?Client $client = null ) {
		$this->client = $client;
	}

	/**
	 * Return the request-effective checkout feature, shared by field and fragment rendering.
	 *
	 * @return bool
	 */
	public function econt_bg_city_postcode_enabled(): bool {
		if ( null !== $this->econt_bg_city_postcode ) {
			return $this->econt_bg_city_postcode;
		}

		$this->econt_bg_city_postcode = false;
		if ( null === $this->client ) {
			return false;
		}

		try {
			$account = $this->client->get( '/account' );
		} catch ( ApiException $exception ) {
			Logger::error( 'Unable to confirm checkout features: ' . $exception->getMessage() );
			return false;
		}

		$integration = $account['integration'] ?? null;
		if ( ! is_array( $integration ) || ! in_array( $integration['api_contract'] ?? null, array( '2026-08-06', '2026-08-25' ), true ) ) {
			return false;
		}

		$this->econt_bg_city_postcode = in_array( $integration['features']['econt_bg_city_postcode'] ?? null, array( 'enabled', 'hotfix' ), true );
		return $this->econt_bg_city_postcode;
	}

	/**
	 * Resolve whether the backend enabled a declared feature for this integration.
	 *
	 * @param string $feature Feature identifier.
	 * @return bool|\WP_Error
	 */
	public static function resolve( string $feature ) {
		$auth    = new AuthService();
		$api_url = (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url();
		$token   = $auth->get_token();

		if ( '' === $api_url || empty( $token ) ) {
			return false;
		}

		try {
			$response = ( new Client( $api_url, $token ) )->get_with_meta( '/account' );
		} catch ( \Exception $exception ) {
			return new \WP_Error(
				'shipbg_feature_status_unavailable',
				__( 'ShipBG could not verify whether editable cash on delivery is enabled. Try again before creating the shipment.', 'shipbg-for-woocommerce' ),
				array( 'status' => 503 )
			);
		}
		$account       = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : null;
		$response_meta = isset( $response['response'] ) && is_array( $response['response'] ) ? $response['response'] : array();
		$api_version   = isset( $response_meta['api_version'] ) && is_string( $response_meta['api_version'] )
			? $response_meta['api_version']
			: '';

		$integration = is_array( $account ) && isset( $account['integration'] ) && is_array( $account['integration'] )
			? $account['integration']
			: null;
		if (
			is_array( $account )
			&& '2026-07' === $api_version
			&& null === $integration
			&& isset( $account['user'], $account['domain'], $account['usage'] )
		) {
			return false;
		}

		$features = is_array( $integration ) && isset( $integration['features'] ) && is_array( $integration['features'] )
			? $integration['features']
			: null;
		if ( null === $features ) {
			return new \WP_Error(
				'shipbg_feature_status_unavailable',
				__( 'ShipBG could not verify whether editable cash on delivery is enabled. Try again before creating the shipment.', 'shipbg-for-woocommerce' ),
				array( 'status' => 503 )
			);
		}

		$variant = is_array( $features ) && isset( $features[ $feature ] ) && is_string( $features[ $feature ] )
			? $features[ $feature ]
			: null;

		return in_array( $variant, array( 'enabled', 'hotfix' ), true );
	}
}
