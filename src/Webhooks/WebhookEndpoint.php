<?php
/**
 * WebhookEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Webhooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\API\RestController;

defined( 'ABSPATH' ) || exit;

/**
 * Secure webhook endpoint controller.
 *
 * Route: POST /wp-json/shipbg/v1/webhook
 *
 * This endpoint is intentionally public (`permission_callback` => `__return_true`)
 * because requests originate from ShipBG servers, not from authenticated
 * WordPress users. Request authenticity is enforced via HMAC signature
 * verification with a shared secret.
 *
 * @since 1.0.0
 */
class WebhookEndpoint extends RestController {

	/**
	 * Webhook route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'webhook';

	/**
	 * Signature header key in $_SERVER.
	 *
	 * @var string
	 */
	private const SIGNATURE_HEADER = 'HTTP_X_SHIPBG_SIGNATURE';

	/**
	 * Event type header key in $_SERVER.
	 *
	 * @var string
	 */
	private const EVENT_HEADER = 'HTTP_X_SHIPBG_EVENT';

	/**
	 * Option key containing webhook secret.
	 *
	 * @var string
	 */
	private const SECRET_OPTION_KEY = 'shipbg_webhook_secret';

	/**
	 * Transient key for webhook debug log.
	 *
	 * @var string
	 */
	private const LOG_TRANSIENT_KEY = 'shipbg_webhook_log';

	/**
	 * Maximum number of entries kept in webhook debug log.
	 *
	 * @var int
	 */
	private const LOG_LIMIT = 50;

	/**
	 * Register webhook route.
	 *
	 * @return void
	 */
	public function register_routes() {
		\call_user_func(
			'register_rest_route',
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'handle_webhook' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Handle incoming webhook callback.
	 *
	 * @param \WP_REST_Request $request Full request object.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_webhook( $request ) {
		$secret = $this->get_webhook_secret();
		if ( '' === $secret ) {
			return $this->error_response(
				'shipbg_webhook_secret_missing',
				\__( 'Webhook endpoint is not configured.', 'shipbg-for-woocommerce' ),
				503
			);
		}

		$body      = (string) $request->get_body();
		$signature = $this->get_header_value( self::SIGNATURE_HEADER );
		if ( '' === $signature ) {
			return $this->error_response(
				'shipbg_webhook_missing_signature',
				\__( 'Missing webhook signature.', 'shipbg-for-woocommerce' ),
				401
			);
		}

		if ( ! $this->is_valid_signature( $body, $signature, $secret ) ) {
			return $this->error_response(
				'shipbg_webhook_invalid_signature',
				\__( 'Invalid webhook signature.', 'shipbg-for-woocommerce' ),
				401
			);
		}

		$event_type = $this->get_header_value( self::EVENT_HEADER );

		try {
			$payload = $this->decode_payload( $body );
		} catch ( \JsonException $exception ) {
			$this->log_webhook_event( $event_type, 'invalid_json' );

			/**
			 * Fires after a webhook was received and failed JSON parsing.
			 *
			 * @since 1.0.0
			 *
			 * @param string $event_type Event type from header.
			 * @param array  $payload    Empty payload due to parse failure.
			 * @param bool   $processed  Processing result (false on parse failure).
			 */
			\call_user_func( 'do_action', 'shipbg_webhook_processed', $event_type, array(), false );

			return $this->success_response(
				array(
					'received'  => true,
					'processed' => false,
				)
			);
		}

		if ( '' === $event_type && isset( $payload['event'] ) && is_string( $payload['event'] ) ) {
			$event_type = (string) \call_user_func( 'sanitize_text_field', $payload['event'] );
		}

		if ( '' === $event_type ) {
			$this->log_webhook_event( 'unknown', 'missing_event' );
			\call_user_func( 'do_action', 'shipbg_webhook_processed', '', $payload, false );

			return $this->success_response(
				array(
					'received'  => true,
					'processed' => false,
				)
			);
		}

		/**
		 * Fires before webhook event processing starts.
		 *
		 * @since 1.0.0
		 *
		 * @param string $event_type Event type.
		 * @param array  $payload    Parsed webhook payload.
		 */
		\call_user_func( 'do_action', 'shipbg_webhook_received', $event_type, $payload );

		/**
		 * Filters webhook payload before event dispatch.
		 *
		 * @since 1.0.0
		 *
		 * @param array            $payload    Parsed webhook payload.
		 * @param string           $event_type Event type.
		 * @param \WP_REST_Request $request   Full request.
		 */
		$filtered_payload = \call_user_func( 'apply_filters', 'shipbg_webhook_payload', $payload, $event_type, $request );

		if ( ! is_array( $filtered_payload ) ) {
			$filtered_payload = $payload;
		}

		$processed = $this->dispatch_event( $event_type, $filtered_payload );

		/**
		 * Fires after webhook processing completes.
		 *
		 * @since 1.0.0
		 *
		 * @param string $event_type Event type.
		 * @param array  $payload    Filtered payload.
		 * @param bool   $processed  Whether processing completed without errors.
		 */
		\call_user_func( 'do_action', 'shipbg_webhook_processed', $event_type, $filtered_payload, $processed );

		$this->log_webhook_event(
			$event_type,
			$processed ? 'processed' : 'processing_failed'
		);

		return $this->success_response(
			array(
				'received'  => true,
				'processed' => $processed,
			)
		);
	}

	/**
	 * Read and sanitize a webhook header from $_SERVER.
	 *
	 * @param string $header_key Server header key.
	 * @return string
	 */
	private function get_header_value( $header_key ) {

		$header_value = filter_input( INPUT_SERVER, $header_key, FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		if ( ! is_string( $header_value ) ) {
			return '';
		}

		return sanitize_text_field( wp_unslash( $header_value ) );
	}
	/**
	 * Read webhook secret from plugin settings.
	 *
	 * @return string
	 */
	private function get_webhook_secret() {
		$secret = \call_user_func( 'get_option', self::SECRET_OPTION_KEY, '' );

		if ( ! is_string( $secret ) ) {
			return '';
		}

		$secret = trim( $secret );
		if ( '' === $secret ) {
			return '';
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Required for decrypting encrypted-at-rest webhook secrets via openssl_decrypt.
		$decoded = base64_decode( $secret, true );
		if ( false === $decoded || strlen( $decoded ) <= 16 || ! function_exists( 'openssl_decrypt' ) ) {
			return $secret;
		}

		$key        = hash( 'sha256', wp_salt( 'auth' ), true );
		$iv         = substr( $decoded, 0, 16 );
		$ciphertext = substr( $decoded, 16 );
		$decrypted  = openssl_decrypt( $ciphertext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );

		if ( is_string( $decrypted ) && '' !== $decrypted ) {
			return trim( $decrypted );
		}

		return $secret;
	}

	/**
	 * Verify incoming webhook HMAC signature.
	 *
	 * @param string $payload   Raw request body.
	 * @param string $signature Signature from header.
	 * @param string $secret    Shared webhook secret.
	 * @return bool
	 */
	private function is_valid_signature( $payload, $signature, $secret ) {
		$expected_signature = hash_hmac( 'sha256', $payload, $secret );

		return hash_equals( $expected_signature, $signature );
	}

	/**
	 * Decode webhook JSON payload.
	 *
	 * @param string $body Raw request body.
	 * @return array<string, mixed>
	 * @throws \JsonException When payload is invalid JSON.
	 */
	private function decode_payload( $body ) {
		$decoded = json_decode( $body, true, 512, JSON_THROW_ON_ERROR );

		if ( ! is_array( $decoded ) ) {
			throw new \JsonException( 'Decoded payload must be an object.' );
		}

		return $decoded;
	}

	/**
	 * Dispatch webhook event to listeners.
	 *
	 * @param string               $event_type Event type.
	 * @param array<string, mixed> $payload    Filtered payload.
	 * @return bool
	 */
	private function dispatch_event( $event_type, array $payload ) {
		try {
			\call_user_func( 'do_action', 'shipbg_webhook_event_' . $event_type, $payload );
			return true;
		} catch ( \Throwable $exception ) {
			\call_user_func( 'do_action', 'shipbg_webhook_processing_error', $event_type, $exception->getMessage() );
			return false;
		}
	}

	/**
	 * Store a safe debug log for webhook activity.
	 *
	 * Logs event metadata only (event type, status, timestamp). Raw payload is
	 * intentionally excluded to avoid sensitive data storage.
	 *
	 * @param string $event_type Event type.
	 * @param string $status     Processing status.
	 * @return void
	 */
	private function log_webhook_event( $event_type, $status ) {
		$events = \call_user_func( 'get_transient', self::LOG_TRANSIENT_KEY );

		if ( ! is_array( $events ) ) {
			$events = array();
		}

		$events[] = array(
			'event_type' => (string) \call_user_func( 'sanitize_text_field', $event_type ),
			'status'     => (string) \call_user_func( 'sanitize_text_field', $status ),
			'timestamp'  => \gmdate( 'c' ),
		);

		$events = array_slice( $events, -self::LOG_LIMIT );

		\call_user_func( 'set_transient', self::LOG_TRANSIENT_KEY, $events, DAY_IN_SECONDS );
	}
}
