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

	public const SPEEDY_FISCAL_RECEIPT = 'speedy_fiscal_receipt';

	public const ORDER_BATCHES = 'order_batches';

	public const FOREIGN_SHIPPING_METHOD_SWITCH = 'foreign_shipping_method_switch';

	public const COD_AMOUNT_PREVIEW = 'cod_amount_preview';

	/**
	 * How long a verified answer is reused for admin chrome (menus, bulk actions).
	 */
	private const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * How long an outage is remembered, so a ShipBG blip does not make every
	 * admin page wait on a timed-out /account request.
	 */
	private const OUTAGE_TTL = MINUTE_IN_SECONDS;

	/**
	 * Whether a feature is enabled, reusing a recent answer.
	 *
	 * For surfaces that render or read on every page (a menu entry, a bulk
	 * action, a refreshing screen), where one /account call per page load is
	 * too costly. A verified answer is kept for a few minutes; an outage is
	 * kept for a minute and reported as the outage, never as "disabled".
	 * Actions that change data must keep calling {@see self::resolve()}.
	 *
	 * @since 1.9.0
	 *
	 * @param string $feature Feature identifier.
	 * @return bool|\WP_Error
	 */
	public static function status_cached( string $feature ) {
		$key    = 'shipbg_feature_' . sanitize_key( $feature );
		$cached = get_transient( $key );
		if ( 'yes' === $cached || 'no' === $cached ) {
			return 'yes' === $cached;
		}
		if ( 'error' === $cached ) {
			return self::unavailable();
		}

		$resolved = self::resolve( $feature );
		if ( is_wp_error( $resolved ) ) {
			set_transient( $key, 'error', self::OUTAGE_TTL );

			return $resolved;
		}

		set_transient( $key, $resolved ? 'yes' : 'no', self::CACHE_TTL );

		return $resolved;
	}

	/**
	 * Whether admin chrome may show a feature: only when ShipBG confirmed it.
	 *
	 * @since 1.9.0
	 *
	 * @param string $feature Feature identifier.
	 * @return bool
	 */
	public static function is_enabled_cached( string $feature ): bool {
		return true === self::status_cached( $feature );
	}

	/**
	 * The error for a feature whose state ShipBG could not confirm.
	 *
	 * @return \WP_Error
	 */
	private static function unavailable(): \WP_Error {
		return new \WP_Error(
			'shipbg_feature_status_unavailable',
			// The same words for every feature: the merchant cannot act on which one.
			__( 'ShipBG could not verify which features are enabled for this store. Try again in a minute.', 'shipbg-for-woocommerce' ),
			array( 'status' => 503 )
		);
	}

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
		if ( ! is_array( $integration ) || ! in_array( $integration['api_contract'] ?? null, array( '2026-08-06', '2026-08-25', '2026-10-28' ), true ) ) {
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
			return self::unavailable();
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
			return self::unavailable();
		}

		$variant = is_array( $features ) && isset( $features[ $feature ] ) && is_string( $features[ $feature ] )
			? $features[ $feature ]
			: null;

		return in_array( $variant, array( 'enabled', 'hotfix' ), true );
	}
}
