<?php
/**
 * AddressNormalizationService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Services;

defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;

/**
 * Reads merchant AI settings (provider + encrypted API key + model + account id),
 * proxies an address payload to the ShipBG backend, and returns a normalised
 * `["normalized", "address", "confidence", "provider"]` array shape that the
 * checkout JS layer can consume without further parsing.
 *
 * The plugin is a thin adapter: zero normalization logic lives here, only the
 * wire glue + per-merchant credential injection.
 *
 * @since 1.0.0
 */
final class AddressNormalizationService {

	const SETTING_PROVIDER         = 'shipbg_ai_provider';
	const SETTING_API_KEY          = 'shipbg_ai_api_key';
	const SETTING_MODEL            = 'shipbg_ai_model';
	const SETTING_ACCOUNT_ID       = 'shipbg_ai_account_id';
	const SETTING_CHECKOUT_ENABLED = 'shipbg_ai_checkout_enabled';
	const BACKEND_ENDPOINT         = 'addresses:normalize';

	/**
	 * Authenticated platform API client.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param  Client $client  API client (already authenticated with the platform token).
	 */
	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * Whether checkout normalization is configured to run for end customers.
	 *
	 * Requires the merchant to have explicitly enabled the toggle. We do NOT
	 * require a provider/key here — when the merchant has no BYOK configured
	 * we still send the request; the backend's env-key provider chain answers.
	 */
	public static function is_checkout_enabled(): bool {
		return 'yes' === get_option( self::SETTING_CHECKOUT_ENABLED, 'no' );
	}

	/**
	 * Normalize an address through the backend, returning a plain array
	 * ready for JSON encoding to the checkout JS layer.
	 *
	 * @param  array<string, string|null> $input  Address fields (address, city, postal_code, country).
	 * @return array{normalized: bool, address: array{address: string|null, city: string|null, postal_code: string|null, country: string|null}, confidence: float, provider: string|null}
	 *
	 * @throws ApiException When the backend returns a non-2xx response (caller decides UX).
	 */
	public function normalize( array $input ): array {
		$payload = $this->build_payload( $input );

		$response = $this->client->post( self::BACKEND_ENDPOINT, $payload );

		// Client::post() strips the {data:...} envelope.
		if ( ! is_array( $response ) ) {
			return $this->passthrough( $input );
		}

		$address = isset( $response['address'] ) && is_array( $response['address'] )
			? $response['address']
			: array();

		return array(
			'normalized' => ! empty( $response['normalized'] ),
			'address'    => array(
				'address'     => isset( $address['address'] ) ? (string) $address['address'] : null,
				'city'        => isset( $address['city'] ) ? (string) $address['city'] : null,
				'postal_code' => isset( $address['postal_code'] ) ? (string) $address['postal_code'] : null,
				'country'     => isset( $address['country'] ) ? (string) $address['country'] : null,
			),
			'confidence' => isset( $response['confidence'] ) ? (float) $response['confidence'] : 0.0,
			'provider'   => isset( $response['provider'] ) && '' !== $response['provider']
				? (string) $response['provider']
				: null,
		);
	}

	/**
	 * Build the wire payload, attaching BYOK credentials only when merchant
	 * has them configured. Cloudflare additionally requires account_id —
	 * absent → BYOK fields stripped so backend falls back to its env chain.
	 *
	 * @param  array<string, string|null> $input  Customer-facing address fields.
	 * @return array<string, mixed>
	 */
	private function build_payload( array $input ): array {
		$payload = array(
			'address'     => isset( $input['address'] ) ? (string) $input['address'] : '',
			'city'        => isset( $input['city'] ) ? $this->nullable_string( $input['city'] ) : null,
			'postal_code' => isset( $input['postal_code'] ) ? $this->nullable_string( $input['postal_code'] ) : null,
			'country'     => isset( $input['country'] ) ? strtoupper( substr( (string) $input['country'], 0, 2 ) ) : null,
		);

		$provider = (string) get_option( self::SETTING_PROVIDER, '' );
		$key_raw  = (string) get_option( self::SETTING_API_KEY, '' );
		$api_key  = '' !== $key_raw ? AiKeyCrypto::decrypt( $key_raw ) : '';

		if ( '' === $provider || '' === $api_key ) {
			return $payload;
		}

		$model      = $this->nullable_string( (string) get_option( self::SETTING_MODEL, '' ) );
		$account_id = $this->nullable_string( (string) get_option( self::SETTING_ACCOUNT_ID, '' ) );

		if ( 'cloudflare' === $provider && null === $account_id ) {
			return $payload;
		}

		$payload['provider'] = $provider;
		$payload['api_key']  = $api_key;
		if ( null !== $model ) {
			$payload['model'] = $model;
		}
		if ( null !== $account_id ) {
			$payload['account_id'] = $account_id;
		}

		return $payload;
	}

	/**
	 * Echo input fields back when the backend round-trip somehow returns
	 * a non-array (defensive only — the normal failure path is an
	 * ApiException which the endpoint translates to an error response).
	 *
	 * @param  array<string, string|null> $input  Original fields.
	 * @return array{normalized: bool, address: array{address: string|null, city: string|null, postal_code: string|null, country: string|null}, confidence: float, provider: string|null}
	 */
	private function passthrough( array $input ): array {
		return array(
			'normalized' => false,
			'address'    => array(
				'address'     => isset( $input['address'] ) ? (string) $input['address'] : null,
				'city'        => isset( $input['city'] ) ? $this->nullable_string( $input['city'] ) : null,
				'postal_code' => isset( $input['postal_code'] ) ? $this->nullable_string( $input['postal_code'] ) : null,
				'country'     => isset( $input['country'] ) ? strtoupper( substr( (string) $input['country'], 0, 2 ) ) : null,
			),
			'confidence' => 0.0,
			'provider'   => null,
		);
	}

	/**
	 * Trim → empty string → null.
	 *
	 * @param  string|null $value  Raw field value.
	 */
	private function nullable_string( $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		$trimmed = trim( (string) $value );
		return '' === $trimmed ? null : $trimmed;
	}
}
