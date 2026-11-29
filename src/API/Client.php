<?php
/**
 * Client file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\API\ApiException;
use ShipBG\WooCommerce\API\Exceptions\AuthenticationException;
use ShipBG\WooCommerce\API\Exceptions\AuthorizationException;
use ShipBG\WooCommerce\API\Exceptions\ConnectionException;
use ShipBG\WooCommerce\API\Exceptions\NotFoundException;
use ShipBG\WooCommerce\API\Exceptions\RateLimitException;
use ShipBG\WooCommerce\API\Exceptions\ValidationException;
use ShipBG\WooCommerce\Services\CarrierService;

defined( 'ABSPATH' ) || exit;

/**
 * Central HTTP client for ShipBG API communication.
 */
class Client {

	/**
	 * Longest Retry-After delay this client waits before retrying a 429.
	 *
	 * Longer delays surface as RateLimitException so a shop request never
	 * hangs (#723, option A).
	 */
	public const MAX_RETRY_WAIT_SECONDS = 5;

	/**
	 * Ecommerce platform identifier advertised to the backend.
	 */
	private const CLIENT_PLATFORM = 'woocommerce';

	/**
	 * API contracts this plugin can consume.
	 */
	private const SUPPORTED_CONTRACTS = '2026-07,2026-08-06,2026-08-25,2026-10-28';

	/**
	 * Backend-controlled features this plugin can render.
	 */
	private const SUPPORTED_FEATURES = 'integration_pilot_badge,editable_cod_amount,econt_bg_city_postcode,carrier_adjustment_review,order_batches,checkout_address_rejection,speedy_fiscal_receipt,shipment_sender_handover,declared_value_usage,foreign_shipping_method_switch,cod_amount_preview,pickup_point_details';

	/**
	 * Option holding the `ShipBG-API-Version` of the last backend response.
	 */
	private const API_VERSION_OPTION = 'shipbg_api_version';

	/**
	 * Base API URL.
	 *
	 * @var string
	 */
	private $api_url;

	/**
	 * Sanctum bearer token.
	 *
	 * @var string
	 */
	private $token;

	/**
	 * `X-Request-ID` of the most recent backend response.
	 *
	 * The backend stamps every API response with it and keys its own request
	 * log by the same value, so it is the identifier a merchant or operator
	 * quotes when a checkout rejection has to be traced back to the carrier
	 * request that caused it.
	 *
	 * @var string
	 */
	private $last_request_id = '';

	/**
	 * `ShipBG-API-Version` of the most recent backend response: the contract
	 * the backend served it under.
	 *
	 * @var string
	 */
	private $last_api_version = '';

	/**
	 * Constructor.
	 *
	 * @param string $api_url Base API URL.
	 * @param string $token Bearer token.
	 */
	public function __construct( $api_url, $token ) {
		$this->api_url = rtrim( (string) $api_url, '/' );
		$this->token   = (string) $token;
	}

	/**
	 * Language the backend should answer in: the current user's, Bulgarian or English.
	 *
	 * @return string
	 */
	public static function accept_language(): string {
		return 0 === strpos( get_user_locale(), 'bg' ) ? 'bg' : 'en';
	}

	/**
	 * The one failure the plugin words itself: ShipBG gave no usable answer.
	 *
	 * Every other problem is the backend's own body, passed through unchanged. This shape matches it
	 * (`type`, `status`, `title`, `errors`, `actions`) so the JS renders both the same way.
	 *
	 * @return array<string, mixed>
	 */
	public static function transport_problem(): array {
		return array(
			'type'    => 'shipbg_unreachable',
			'status'  => 503,
			'title'   => __( 'ShipBG did not respond. Please try again in a moment.', 'shipbg-for-woocommerce' ),
			'errors'  => array(),
			'actions' => array(),
		);
	}

	/**
	 * The one failure of the Connect callback page: whatever went wrong, the merchant starts again.
	 *
	 * @return array<string, mixed>
	 */
	public static function connect_failed_problem(): array {
		return array(
			'type'    => 'shipbg_connect_failed',
			'status'  => 400,
			'title'   => __( 'We could not complete the connection. Start again.', 'shipbg-for-woocommerce' ),
			'errors'  => array(),
			'actions' => array(),
		);
	}

	/**
	 * Scripts that load rest-client.js: its URL, nonce and the one transport sentence.
	 *
	 * @return array<string, mixed>
	 */
	public static function rest_script_data(): array {
		return array(
			'base_url'   => esc_url_raw( rest_url( 'shipbg/v1/' ) ),
			'rest_nonce' => wp_create_nonce( 'wp_rest' ),
			'i18n'       => array(
				'transport' => self::transport_problem()['title'],
				'retry'     => __( 'Try again', 'shipbg-for-woocommerce' ),
			),
		);
	}

	/**
	 * Fail with the transport problem.
	 *
	 * @throws ConnectionException Always.
	 *
	 * @return never
	 */
	private static function fail_transport(): void {
		throw self::transport_exception();
	}

	/**
	 * Build the exception for a failure with no usable backend answer.
	 *
	 * @param \Throwable|null $cause Raw cause, kept for logs only.
	 * @return ConnectionException
	 */
	private static function transport_exception( ?\Throwable $cause = null ): ConnectionException {
		$problem = self::transport_problem();

		return ( new ConnectionException( $problem['title'], 503, 0, $cause, $problem['type'] ) )->with_problem( $problem );
	}

	/**
	 * Execute GET request.
	 *
	 * @param string               $endpoint API endpoint.
	 * @param array<string, mixed> $query Query params.
	 * @param array<string, mixed> $args Additional request args.
	 * @return mixed
	 */
	public function get( $endpoint, array $query = array(), array $args = array() ) {
		return $this->request( 'GET', $endpoint, null, $query, $args );
	}

	/**
	 * Build a full URL for direct HTTP requests (e.g. binary downloads).
	 *
	 * @param string               $endpoint Relative endpoint.
	 * @param array<string, mixed> $query    Query args.
	 * @return string
	 */
	public function get_download_url( string $endpoint, array $query = array() ): string {
		return $this->build_url( $endpoint, $query );
	}

	/**
	 * Execute a raw GET request that returns the WP HTTP response (not JSON-decoded).
	 *
	 * Used for binary downloads (e.g. PDF labels) where JSON decoding would corrupt the content.
	 *
	 * @param string $url     Full URL.
	 * @param int    $timeout Timeout in seconds.
	 * @return array<string, mixed>|\WP_Error Raw WP HTTP response.
	 */
	public function raw_get( string $url, int $timeout = 30 ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => max( 1, $timeout ),
				'headers' => $this->build_client_headers( 'application/pdf' ),
			)
		);

		if ( ! is_wp_error( $response ) ) {
			$this->observe_api_version( (string) wp_remote_retrieve_header( $response, 'ShipBG-API-Version' ) );
		}

		return $response;
	}

	/**
	 * Return the capability declaration shared by every authenticated backend request.
	 *
	 * @param string $client_version Installed plugin version.
	 * @return array<string, string>
	 */
	public static function capability_headers( $client_version ) {
		return array(
			'ShipBG-Client-Platform'     => self::CLIENT_PLATFORM,
			'ShipBG-Client-Version'      => (string) $client_version,
			'ShipBG-Supported-Contracts' => self::SUPPORTED_CONTRACTS,
			'ShipBG-Supported-Features'  => self::SUPPORTED_FEATURES,
		);
	}

	/**
	 * `X-Request-ID` of the most recent backend response, or an empty string
	 * when no request has been made or the header was absent.
	 *
	 * @return string
	 */
	public function last_request_id(): string {
		return $this->last_request_id;
	}

	/**
	 * `ShipBG-API-Version` of the most recent backend response, or an empty
	 * string when no request has been made or the header was absent.
	 *
	 * @return string
	 */
	public function last_api_version(): string {
		return $this->last_api_version;
	}

	/**
	 * Clear the carrier caches once the backend answers under another contract.
	 *
	 * The cached manifest, defaults and accounts describe the contract they were
	 * fetched under. The plugin only compares the header value; which fields a
	 * contract carries stays the backend's decision. A response without the
	 * header says nothing about the contract and changes nothing.
	 *
	 * @param string $api_version `ShipBG-API-Version` of the response.
	 */
	private function observe_api_version( string $api_version ): void {
		if ( '' === $api_version || $api_version === $this->call_wp_function( 'get_option', array( self::API_VERSION_OPTION ) ) ) {
			return;
		}

		CarrierService::flush_reference_caches();
		$this->call_wp_function( 'update_option', array( self::API_VERSION_OPTION, $api_version ) );
	}

	/**
	 * Execute POST request.
	 *
	 * @param string               $endpoint API endpoint.
	 * @param array<string, mixed> $data Request payload.
	 * @param array<string, mixed> $args Additional request args.
	 * @return mixed
	 */
	public function post( $endpoint, array $data = array(), array $args = array() ) {
		return $this->request( 'POST', $endpoint, $data, array(), $args );
	}

	/**
	 * Execute PUT request.
	 *
	 * @param string               $endpoint API endpoint.
	 * @param array<string, mixed> $data Request payload.
	 * @param array<string, mixed> $args Additional request args.
	 * @return mixed
	 */
	public function put( $endpoint, array $data = array(), array $args = array() ) {
		return $this->request( 'PUT', $endpoint, $data, array(), $args );
	}

	/**
	 * Execute PATCH request.
	 *
	 * @param string               $endpoint API endpoint.
	 * @param array<string, mixed> $data Request payload.
	 * @param array<string, mixed> $args Additional request args.
	 * @return mixed
	 */
	public function patch( $endpoint, array $data = array(), array $args = array() ) {
		return $this->request( 'PATCH', $endpoint, $data, array(), $args );
	}

	/**
	 * Execute DELETE request.
	 *
	 * @param string               $endpoint API endpoint.
	 * @param array<string, mixed> $data Request payload.
	 * @param array<string, mixed> $args Additional request args.
	 * @return mixed
	 */
	public function delete( $endpoint, array $data = array(), array $args = array() ) {
		return $this->request( 'DELETE', $endpoint, $data, array(), $args );
	}

	/**
	 * Execute GET request and return pagination metadata.
	 *
	 * @param string               $endpoint API endpoint.
	 * @param array<string, mixed> $query Query params.
	 * @param array<string, mixed> $args Additional request args.
	 * @return array<string, mixed>
	 */
	public function get_paginated( $endpoint, array $query = array(), array $args = array() ) {
		$response = $this->request( 'GET', $endpoint, null, $query, $args, true );

		return array(
			'data'  => isset( $response['data'] ) ? $response['data'] : array(),
			'links' => isset( $response['links'] ) && is_array( $response['links'] ) ? $response['links'] : array(),
			'meta'  => isset( $response['meta'] ) && is_array( $response['meta'] ) ? $response['meta'] : array(),
		);
	}

	/**
	 * Execute GET and include API response metadata.
	 *
	 * @param string               $endpoint API endpoint.
	 * @param array<string, mixed> $query Query params.
	 * @param array<string, mixed> $args Additional request args.
	 * @return array<string, mixed>
	 */
	public function get_with_meta( $endpoint, array $query = array(), array $args = array() ) {
		return $this->request( 'GET', $endpoint, null, $query, $args, true );
	}

	/**
	 * Execute API request with one-time 429 retry support.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $endpoint API endpoint.
	 * @param array<string, mixed>|null $body Request body.
	 * @param array<string, mixed>      $query Query params.
	 * @param array<string, mixed>      $args Additional request args.
	 * @param bool                      $include_meta Include links/meta in output.
	 * @param bool                      $has_retried Whether a rate-limit retry already happened.
	 *
	 * @throws ConnectionException When transport fails.
	 * @throws ApiException On HTTP error responses (including subtypes).
	 *
	 * @return mixed
	 */
	private function request( $method, $endpoint, $body = null, array $query = array(), array $args = array(), $include_meta = false, $has_retried = false ) {
		$method = strtoupper( (string) $method );
		$url    = $this->build_url( (string) $endpoint, $query );

		$timeout = (int) $this->call_wp_function(
			'apply_filters',
			array(
				'shipbg_api_timeout',
				30,
				$method,
				$endpoint,
			)
		);

		$headers = $this->build_client_headers( 'application/json' );

		// Only advertise a JSON body when we actually have one. Some
		// Laravel middleware pipelines treat `Content-Type: application/json`
		// on a GET as "look for params in the body" and ignore the
		// query string — which silently blanked out /geocode?q=... for
		// months until we isolated it against the staging backend.
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}

		// Merge caller-supplied headers (e.g. cache directives) into the base
		// set without losing Authorization / Accept / User-Agent. A plain
		// array_merge at the request_args level would replace the whole
		// 'headers' entry whenever a caller passed even a single extra header.
		$caller_args = $args;
		if ( isset( $caller_args['headers'] ) && is_array( $caller_args['headers'] ) ) {
			$headers = array_merge( $headers, $caller_args['headers'] );
			unset( $caller_args['headers'] );
		}

		// Transport-layer idempotency. Endpoints protected by the backend's
		// EnforceIdempotency middleware require a non-empty Idempotency-Key
		// header. Callers declare intent with `'idempotent' => true`; the
		// Client mints one fresh UUID per call so that the internal 429-retry
		// path replays the same key (replay protection), while each fresh
		// `post(...)` invocation is treated as a distinct attempt
		// (Stripe convention). Centralising this here keeps Service classes
		// free of HTTP-level concerns — see "Architectural Role" in AGENTS.md.
		if ( isset( $caller_args['idempotent'] ) && true === $caller_args['idempotent'] ) {
			if ( ! isset( $headers['Idempotency-Key'] ) || '' === (string) $headers['Idempotency-Key'] ) {
				$headers['Idempotency-Key'] = (string) $this->call_wp_function( 'wp_generate_uuid4', array() );
			}
		}
		unset( $caller_args['idempotent'] );

		$request_args = array_merge(
			array(
				'timeout' => max( 1, $timeout ),
				'headers' => $headers,
			),
			$caller_args
		);

		if ( null !== $body ) {
			$request_args['body'] = (string) $this->call_wp_function( 'wp_json_encode', array( $body ) );
		}

		/**
		 * Filters ShipBG API request arguments before dispatch.
		 *
		 * @param array<string, mixed> $request_args Prepared request args.
		 * @param string               $method HTTP method.
		 * @param string               $url Resolved request URL.
		 * @param string               $endpoint Relative endpoint.
		 * @return array<string, mixed>
		 */
		$request_args = $this->call_wp_function( 'apply_filters', array( 'shipbg_api_request_args', $request_args, $method, $url, $endpoint ) );

		try {
			$response = $this->dispatch_request( $method, $url, $request_args );

			if ( ( is_object( $response ) && 'WP_Error' === get_class( $response ) ) || (bool) $this->call_wp_function( 'is_wp_error', array( $response ) ) ) {
				$cause = is_object( $response ) && method_exists( $response, 'get_error_message' )
					? new \RuntimeException( (string) $response->get_error_message() )
					: null;

				throw self::transport_exception( $cause );
			}

			$status_code = (int) $this->call_wp_function( 'wp_remote_retrieve_response_code', array( $response ) );
			$body_data   = $this->decode_response_body( (string) $this->call_wp_function( 'wp_remote_retrieve_body', array( $response ) ) );
			if ( null === $body_data ) {
				self::fail_transport();
			}
			$this->last_request_id  = (string) $this->call_wp_function( 'wp_remote_retrieve_header', array( $response, 'X-Request-ID' ) );
			$this->last_api_version = (string) $this->call_wp_function( 'wp_remote_retrieve_header', array( $response, 'ShipBG-API-Version' ) );
			$this->observe_api_version( $this->last_api_version );

			if ( 429 === $status_code && ! $has_retried ) {
				$retry_after = $this->get_retry_after_seconds( $response );

				// Longer delays bypass automatic retry and surface the server's 429.
				if ( $retry_after <= self::MAX_RETRY_WAIT_SECONDS ) {
					/**
					 * Filters whether the client retries once on HTTP 429.
					 *
					 * @param bool                 $should_retry Whether retry should happen.
					 * @param int                  $retry_after Retry delay in seconds.
					 * @param string               $method HTTP method.
					 * @param string               $endpoint Relative endpoint.
					 * @param array<string, mixed> $response Raw WP HTTP response.
					 * @return bool
					 */
					$should_retry = (bool) $this->call_wp_function(
						'apply_filters',
						array( 'shipbg_rate_limit_retry', true, $retry_after, $method, $endpoint, $response )
					);

					if ( $should_retry ) {
						if ( $retry_after > 0 ) {
							$this->wait_before_retry( $retry_after );
						}

						$retry_args = $args;
						if ( isset( $headers['Idempotency-Key'] ) ) {
							$retry_args['headers']['Idempotency-Key'] = $headers['Idempotency-Key'];
						}

						return $this->request( $method, $endpoint, $body, $query, $retry_args, $include_meta, true );
					}
				}
			}

			if ( $status_code < 200 || $status_code > 299 ) {
				$this->throw_for_http_status( $status_code, $body_data, $response, (string) $endpoint );
			}

			$parsed_response = $this->parse_success_response( $body_data, $include_meta );
			if ( $include_meta && is_array( $parsed_response ) ) {
				$parsed_response['response'] = array(
					'api_version'    => (string) $this->call_wp_function( 'wp_remote_retrieve_header', array( $response, 'ShipBG-API-Version' ) ),
					'integration_id' => (string) $this->call_wp_function( 'wp_remote_retrieve_header', array( $response, 'ShipBG-Integration-ID' ) ),
				);
			}

			/**
			 * Filters ShipBG API parsed response.
			 *
			 * @param mixed                $parsed_response Parsed response data.
			 * @param int                  $status_code HTTP status code.
			 * @param array<string, mixed> $response Raw WP HTTP response.
			 * @param string               $endpoint Relative endpoint.
			 * @param string               $method HTTP method.
			 * @return mixed
			 */
			return $this->call_wp_function( 'apply_filters', array( 'shipbg_api_response', $parsed_response, $status_code, $response, $endpoint, $method ) );
		} catch ( ApiException $exception ) {
			/**
			 * Fires when a ShipBG API request fails with an exception.
			 *
			 * @param ApiException $exception API exception instance.
			 * @param string       $method HTTP method.
			 * @param string       $endpoint Relative endpoint.
			 * @param array<string, mixed> $args Request arguments used for request.
			 */
			$this->call_wp_function( 'do_action', array( 'shipbg_api_request_failed', $exception, $method, $endpoint, $request_args ) );

			throw $exception;
		}
	}

	/**
	 * Wait before the single automatic 429 retry.
	 *
	 * Overridable so tests can record the delay without sleeping.
	 *
	 * @param int $seconds Number of seconds to wait.
	 */
	protected function wait_before_retry( int $seconds ): void {
		sleep( $seconds );
	}

	/**
	 * Dispatches request using WordPress HTTP API methods.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $url URL.
	 * @param array<string, mixed> $request_args Request args.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function dispatch_request( $method, $url, array $request_args ) {
		if ( 'GET' === $method ) {
			return $this->call_wp_function( 'wp_remote_get', array( $url, $request_args ) );
		}

		if ( 'POST' === $method ) {
			return $this->call_wp_function( 'wp_remote_post', array( $url, $request_args ) );
		}

		$request_args['method'] = $method;

		return $this->call_wp_function( 'wp_remote_request', array( $url, $request_args ) );
	}

	/**
	 * Builds full request URL.
	 *
	 * @param string               $endpoint Relative endpoint.
	 * @param array<string, mixed> $query Query args.
	 * @return string
	 */
	private function build_url( $endpoint, array $query ) {
		$endpoint = ltrim( $endpoint, '/' );
		$url      = $this->api_url . '/' . $endpoint;

		if ( ! empty( $query ) ) {
			$url = (string) $this->call_wp_function( 'add_query_arg', array( $query, $url ) );
		}

		return $url;
	}

	/**
	 * Decode JSON response body.
	 *
	 * @param string $body Raw body.
	 * @return array<string, mixed>|null Null when the body is not readable JSON.
	 */
	private function decode_response_body( $body ) {
		if ( '' === trim( $body ) ) {
			return array();
		}

		$decoded = json_decode( $body, true );

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Parse successful API response.
	 *
	 * @param array<string, mixed> $body_data Decoded JSON body.
	 * @param bool                 $include_meta Include links/meta metadata.
	 * @return mixed
	 */
	private function parse_success_response( array $body_data, $include_meta ) {
		$data = isset( $body_data['data'] ) ? $body_data['data'] : $body_data;

		if ( ! $include_meta ) {
			return $data;
		}

		return array(
			'data'  => $data,
			'links' => isset( $body_data['links'] ) && is_array( $body_data['links'] ) ? $body_data['links'] : array(),
			'meta'  => isset( $body_data['meta'] ) && is_array( $body_data['meta'] ) ? $body_data['meta'] : array(),
		);
	}

	/**
	 * Resolve Retry-After header value.
	 *
	 * @param mixed $response Raw response.
	 * @return int
	 */
	private function get_retry_after_seconds( $response ) {
		$retry_after = (string) $this->call_wp_function( 'wp_remote_retrieve_header', array( $response, 'retry-after' ) );

		if ( '' === $retry_after ) {
			$retry_after = (string) $this->call_wp_function( 'wp_remote_retrieve_header', array( $response, 'Retry-After' ) );
		}

		$seconds = (int) $this->call_wp_function( 'absint', array( $retry_after ) );

		if ( $seconds > 0 ) {
			return $seconds;
		}

		$timestamp = strtotime( $retry_after );

		if ( false === $timestamp ) {
			return 1;
		}

		return max( 1, $timestamp - time() );
	}

	/**
	 * Throw typed exception for HTTP error status.
	 *
	 * @param int                  $status_code HTTP status code.
	 * @param array<string, mixed> $body_data Decoded response body.
	 * @param mixed                $response Raw response.
	 * @param string               $endpoint Relative endpoint.
	 *
	 * @throws ConnectionException When the body is not a usable problem.
	 * @throws AuthenticationException On 401 responses.
	 * @throws AuthorizationException On 403 responses.
	 * @throws NotFoundException On 404 responses.
	 * @throws ValidationException On 422 responses.
	 * @throws RateLimitException On 429 responses.
	 * @throws ApiException On other error responses.
	 *
	 * @return void
	 */
	private function throw_for_http_status( $status_code, array $body_data, $response, $endpoint ) {
		if ( ! self::is_usable_problem( $body_data ) || ( $status_code >= 500 && self::is_unhandled_error( $body_data, $endpoint ) ) ) {
			self::fail_transport();
		}

		$has_detail   = isset( $body_data['detail'] ) && is_string( $body_data['detail'] ) && '' !== trim( $body_data['detail'] );
		$message      = $has_detail ? $body_data['detail'] : $body_data['title'];
		$extensions   = array_diff_key( $body_data, array_flip( array( 'type', 'title', 'status', 'detail', 'message', 'errors', 'instance' ) ) );
		$problem_type = $body_data['type'];

		// The message stays the backend's raw text (quotes, ampersands) so the
		// merchant reads it as sent; each display site escapes it (#562).
		if ( 401 === $status_code ) {
			$exception = new AuthenticationException( $message, 401 );
			$exception->with_extensions( $extensions )->with_problem( $body_data );
			throw $exception;
		}

		if ( 403 === $status_code ) {
			$exception = new AuthorizationException( $message, 403 );
			$exception->with_extensions( $extensions )->with_problem( $body_data );
			throw $exception;
		}

		if ( 404 === $status_code ) {
			$exception = new NotFoundException( $message, 404 );
			$exception->with_extensions( $extensions )->with_problem( $body_data );
			throw $exception;
		}

		if ( 422 === $status_code ) {
			$exception = new ValidationException( $message, $this->normalize_validation_errors( $body_data ), 422, 0, null, $problem_type );
			$exception->with_extensions( $extensions )->with_problem( $body_data );
			throw $exception;
		}

		if ( 429 === $status_code ) {
			$exception = new RateLimitException( $message, 429, $this->get_retry_after_seconds( $response ) );
			$exception->with_extensions( $extensions )->with_problem( $body_data );
			throw $exception;
		}

		$exception = new ApiException( $message, (int) $status_code, 0, null, $problem_type );
		$exception->with_extensions( $extensions )->with_problem( $body_data );
		throw $exception;
	}

	/**
	 * A usable backend answer is a JSON object with a string `type` and `title`.
	 *
	 * @param array<string, mixed> $body_data Decoded response body.
	 * @return bool
	 */
	private static function is_usable_problem( array $body_data ): bool {
		return isset( $body_data['type'], $body_data['title'] )
			&& is_string( $body_data['type'] ) && '' !== $body_data['type']
			&& is_string( $body_data['title'] ) && '' !== trim( $body_data['title'] );
	}

	/**
	 * The backend's catch-all 500 outside the onboarding routes, which word their own internal errors.
	 *
	 * @param array<string, mixed> $body_data Decoded response body.
	 * @param string               $endpoint  Relative endpoint.
	 * @return bool
	 */
	private static function is_unhandled_error( array $body_data, string $endpoint ): bool {
		return '/internal_error' === substr( $body_data['type'], -15 )
			&& 0 !== strpos( ltrim( $endpoint, '/' ), 'onboarding/carriers' );
	}

	/**
	 * Normalize validation errors into field => messages[] map.
	 *
	 * @param array<string, mixed> $body_data Decoded response body.
	 * @return array<string, array<int, string>>
	 */
	private function normalize_validation_errors( array $body_data ) {
		if ( ! isset( $body_data['errors'] ) || ! is_array( $body_data['errors'] ) ) {
			return array();
		}

		$normalized = array();

		$is_rfc7807_list = self::is_list_array( $body_data['errors'] )
			&& isset( $body_data['errors'][0] )
			&& is_array( $body_data['errors'][0] )
			&& array_key_exists( 'field', $body_data['errors'][0] );

		if ( $is_rfc7807_list ) {
			foreach ( $body_data['errors'] as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$field   = isset( $entry['field'] ) && is_string( $entry['field'] ) ? $entry['field'] : '';
				$message = isset( $entry['message'] ) && is_string( $entry['message'] ) ? $entry['message'] : '';
				if ( '' === $field || '' === $message ) {
					continue;
				}
				$normalized[ $field ][] = $message;
			}

			return $normalized;
		}

		foreach ( $body_data['errors'] as $field => $messages ) {
			$field_key = is_string( $field ) ? $field : (string) $field;

			if ( is_string( $messages ) ) {
				$normalized[ $field_key ] = array( $messages );
				continue;
			}

			if ( ! is_array( $messages ) ) {
				continue;
			}

			$normalized[ $field_key ] = array_values(
				array_filter(
					$messages,
					'is_string'
				)
			);
		}

		return $normalized;
	}

	/**
	 * Determine whether an array is a zero-indexed list.
	 *
	 * @param array<mixed> $value Value to inspect.
	 * @return bool
	 */
	private static function is_list_array( array $value ) {
		return array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * Call a WordPress function by name.
	 *
	 * @param string            $callable_name Function name.
	 * @param array<int, mixed> $arguments Function arguments.
	 *
	 * @throws ApiException When the function does not exist.
	 *
	 * @return mixed
	 */
	private function call_wp_function( $callable_name, array $arguments = array() ) {
		if ( ! function_exists( $callable_name ) ) {
			throw new ApiException( sprintf( 'Required WordPress function is unavailable: %s', esc_html( (string) $callable_name ) ), 500 );
		}

		return call_user_func_array( $callable_name, $arguments );
	}

	/**
	 * Build the headers that identify this plugin and its supported API capabilities.
	 *
	 * @param string $accept Accepted response media type.
	 * @return array<string, string>
	 */
	private function build_client_headers( $accept ) {
		$plugin_version = $this->get_plugin_version();

		return array_merge(
			array(
				'Authorization' => 'Bearer ' . $this->token,
				'Accept'        => (string) $accept,
				'User-Agent'    => 'ShipBG-WooCommerce/' . $plugin_version,
			),
			self::capability_headers( $plugin_version )
		);
	}

	/**
	 * Get plugin version for HTTP user agent.
	 *
	 * @return string
	 */
	private function get_plugin_version() {
		if ( defined( 'SHIPBG_VERSION' ) ) {
			return (string) constant( 'SHIPBG_VERSION' );
		}

		return '1.0.0';
	}
}
