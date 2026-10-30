<?php
/**
 * WebhookService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\Exceptions\ValidationException;

/**
 * Webhook lifecycle management service.
 *
 * Handles registration and unregistration of webhooks with the ShipBG API.
 * Webhooks enable real-time push notifications for shipment events, tracking
 * updates, COD status changes, and label readiness.
 *
 * The webhook secret is encrypted at rest using OpenSSL AES-256-CBC with a
 * key derived from the WordPress auth salt, following the same pattern as
 * AuthService token encryption.
 *
 * Hooks:
 * - Action `shipbg_webhook_registered`: Fires after successful webhook registration.
 * - Action `shipbg_webhook_unregistered`: Fires after successful webhook unregistration.
 * - Filter `shipbg_deregister_webhooks_on_disconnect`: Controls auto-unregistration on disconnect (default: true).
 * - Filter `shipbg_webhook_events`: Modify the list of webhook events to subscribe to.
 * - Filter `shipbg_webhook_url`: Override the webhook callback URL.
 *
 * @since 1.0.0
 */
class WebhookService {

	/**
	 * Option key for the registered webhook ID.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const OPTION_WEBHOOK_ID = 'shipbg_webhook_id';

	/**
	 * Option key for the encrypted webhook secret.
	 *
	 * The secret is stored encrypted using AES-256-CBC with a key
	 * derived from the WordPress auth salt.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const OPTION_WEBHOOK_SECRET = 'shipbg_webhook_secret';

	/**
	 * Option key for the site URL stored at registration time.
	 *
	 * Used to detect site URL changes (e.g., domain migrations)
	 * that require webhook re-registration with the new URL.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const OPTION_SITE_URL = 'shipbg_webhook_site_url';

	/**
	 * Option key holding the last webhook registration failure.
	 *
	 * Registration runs unattended after connecting, so a failure would
	 * otherwise be invisible: the store keeps working while tracking and
	 * shipment-status callbacks never arrive. The recorded state is what admin
	 * surfaces read to explain that to the merchant (#213).
	 *
	 * @since 1.9.0
	 * @var string
	 */
	const OPTION_REGISTRATION_FAILURE = 'shipbg_webhook_registration_failure';

	/**
	 * Failure reason: the store URL is not an HTTPS URL ShipBG can call.
	 *
	 * @since 1.9.0
	 * @var string
	 */
	const FAILURE_INSECURE_SITE_URL = 'insecure_site_url';

	/**
	 * Failure reason: registration failed for any other reason.
	 *
	 * @since 1.9.0
	 * @var string
	 */
	const FAILURE_GENERIC = 'registration_failed';

	/**
	 * OpenSSL cipher algorithm for webhook secret encryption.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const CIPHER = 'aes-256-cbc';

	/**
	 * All webhook events the plugin subscribes to.
	 *
	 * @since 1.0.0
	 * @var array<int, string>
	 */
	const EVENTS = array(
		'shipment.created',
		'shipment.status_changed',
		'shipment.delivered',
		'shipment.failed',
		'tracking.updated',
		'label.ready',
	);

	/**
	 * API client instance.
	 *
	 * @since 1.0.0
	 * @var Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Client $client API client instance for ShipBG communication.
	 */
	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * Initialize WordPress hooks for auto-registration lifecycle.
	 *
	 * Registers action hooks for automatic webhook registration on
	 * API connection and unregistration on disconnect. Should be
	 * called during plugin initialization.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'shipbg_connected', array( $this, 'on_connected' ) );
		add_action( 'shipbg_disconnected', array( $this, 'on_disconnected' ) );
	}

	/**
	 * Register a webhook subscription with the ShipBG API.
	 *
	 * Creates a subscription for all supported events. The **backend** is the
	 * source of truth for the signing secret — it generates a 64-char secret
	 * and returns it once in the creation response. We encrypt and store that
	 * returned secret (used by WebhookEndpoint to verify inbound HMAC), not a
	 * locally-generated one, so both ends share the same key.
	 *
	 * Any prior local registration is torn down first, and any backend
	 * subscription still pointing at this site URL (e.g. orphaned by a
	 * disconnect that could not authenticate a remote delete) is reconciled
	 * away, so re-connecting never accumulates duplicates.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Created subscription data from the API.
	 *
	 * @throws ApiException If the API request fails or the response is malformed.
	 */
	public function register(): array {
		// Prevent duplicate registrations.
		if ( $this->is_registered() ) {
			$this->unregister();
		}

		$url    = $this->get_webhook_url();
		$events = $this->get_events();

		// Reconcile any backend subscription already bound to this URL.
		$this->delete_remote_subscriptions_for_url( $url );

		$response = $this->client->post(
			'/webhook-subscriptions',
			array(
				'url'    => $url,
				'events' => $events,
			),
			// The backend words a refused address for the merchant, in their language.
			array( 'headers' => array( 'Accept-Language' => Client::accept_language() ) )
		);

		$webhook = is_array( $response ) ? $response : array();

		if ( empty( $webhook['id'] ) ) {
			throw new ApiException(
				esc_html__( 'Invalid webhook registration response: missing subscription ID.', 'shipbg-for-woocommerce' ),
				0
			);
		}

		$secret = isset( $webhook['secret'] ) && is_string( $webhook['secret'] ) ? $webhook['secret'] : '';

		if ( '' === $secret ) {
			throw new ApiException(
				esc_html__( 'Invalid webhook registration response: missing signing secret.', 'shipbg-for-woocommerce' ),
				0
			);
		}

		$webhook_id = sanitize_text_field( (string) $webhook['id'] );

		// Store webhook data locally; encrypt the backend-issued secret at rest.
		update_option( self::OPTION_WEBHOOK_ID, $webhook_id, false );
		update_option( self::OPTION_WEBHOOK_SECRET, $this->encrypt_secret( $secret ), false );
		update_option( self::OPTION_SITE_URL, get_site_url(), false );

		// Delivery is configured again — any recorded failure is now stale (#213).
		delete_option( self::OPTION_REGISTRATION_FAILURE );

		/**
		 * Fires after a webhook is successfully registered with the ShipBG API.
		 *
		 * @since 1.0.0
		 *
		 * @param string $webhook_id The registered subscription UUID.
		 */
		do_action( 'shipbg_webhook_registered', $webhook_id );

		return $webhook;
	}

	/**
	 * Delete any backend subscriptions currently bound to a given URL.
	 *
	 * Best-effort reconciliation: failures are swallowed so a transient API
	 * error never blocks a fresh registration.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url The callback URL to reconcile.
	 * @return void
	 */
	private function delete_remote_subscriptions_for_url( string $url ): void {
		try {
			$response = $this->client->get( '/webhook-subscriptions' );
		} catch ( \Exception $e ) {
			return;
		}

		if ( ! is_array( $response ) ) {
			return;
		}

		foreach ( $response as $subscription ) {
			if ( ! is_array( $subscription ) || empty( $subscription['id'] ) ) {
				continue;
			}

			if ( ! isset( $subscription['url'] ) || (string) $subscription['url'] !== $url ) {
				continue;
			}

			try {
				$this->client->delete( '/webhook-subscriptions/' . sanitize_text_field( (string) $subscription['id'] ) );
			} catch ( \Exception $e ) {
				// Intentionally swallowed: reconciliation is best-effort.
				unset( $e );
			}
		}
	}

	/**
	 * Unregister the webhook from the ShipBG API.
	 *
	 * Deletes the webhook from the ShipBG API and clears all locally
	 * stored webhook data (ID, encrypted secret, site URL). Always
	 * clears local data even if the API deletion request fails,
	 * following the same pattern as AuthService disconnect.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if a webhook was unregistered, false if none was registered.
	 */
	public function unregister(): bool {
		$webhook_id = $this->get_webhook_id();

		if ( '' === $webhook_id ) {
			return false;
		}

		// Best-effort API deletion — always clear local data regardless.
		try {
			$this->client->delete( '/webhook-subscriptions/' . $webhook_id );
		} catch ( \Exception $e ) {
			// Intentionally caught: local cleanup must always succeed.
			unset( $e );
		}

		$this->clear_stored_data();

		/**
		 * Fires after a webhook is unregistered.
		 *
		 * Fires regardless of whether the API deletion succeeded,
		 * as local data is always cleared.
		 *
		 * @since 1.0.0
		 */
		do_action( 'shipbg_webhook_unregistered' );

		return true;
	}

	/**
	 * Check if a webhook is currently registered.
	 *
	 * Checks whether a webhook ID is stored in WordPress options.
	 * This only verifies local state — use verify_registration()
	 * to confirm the webhook exists and is active in the ShipBG API.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if a webhook ID is stored and non-empty.
	 */
	public function is_registered(): bool {
		return '' !== $this->get_webhook_id();
	}

	/**
	 * Verify the registered webhook exists and is active in the ShipBG API.
	 *
	 * Calls GET /webhook-subscriptions to list all subscriptions and checks if
	 * the locally stored subscription ID is present with is_active set to true.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if the webhook exists and is active, false otherwise.
	 */
	public function verify_registration(): bool {
		$webhook_id = $this->get_webhook_id();

		if ( '' === $webhook_id ) {
			return false;
		}

		try {
			$response = $this->client->get( '/webhook-subscriptions' );
		} catch ( \Exception $e ) {
			return false;
		}

		$webhooks = is_array( $response ) ? $response : array();

		foreach ( $webhooks as $webhook ) {
			if ( ! is_array( $webhook ) ) {
				continue;
			}

			if ( isset( $webhook['id'] ) && (string) $webhook['id'] === $webhook_id ) {
				return ! empty( $webhook['is_active'] );
			}
		}

		return false;
	}

	/**
	 * Get the decrypted webhook secret.
	 *
	 * Retrieves the encrypted webhook secret from WordPress options
	 * and decrypts it. Used by the WebhookEndpoint for HMAC signature
	 * verification of incoming webhook payloads.
	 *
	 * @since 1.0.0
	 *
	 * @return string Decrypted webhook secret or empty string if not stored.
	 */
	public function get_secret(): string {
		$encrypted = get_option( self::OPTION_WEBHOOK_SECRET, '' );

		if ( ! is_string( $encrypted ) || '' === $encrypted ) {
			return '';
		}

		return $this->decrypt_secret( $encrypted );
	}

	/**
	 * Get the stored webhook ID.
	 *
	 * @since 1.0.0
	 *
	 * @return string Webhook UUID or empty string if not stored.
	 */
	public function get_webhook_id(): string {
		$webhook_id = get_option( self::OPTION_WEBHOOK_ID, '' );

		return is_string( $webhook_id ) ? $webhook_id : '';
	}

	/**
	 * Handle the shipbg_connected action.
	 *
	 * Auto-registers webhooks when the plugin successfully connects
	 * to the ShipBG API. If the site URL has changed since the last
	 * registration (e.g., domain migration), the old webhook is
	 * unregistered and a new one is created with the current URL.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $result Connection result data from AuthService.
	 * @return void
	 */
	public function on_connected( $result ): void {
		// Suppress unused parameter — required by action signature.
		unset( $result );

		// Detect site URL change and re-register if needed.
		if ( $this->has_site_url_changed() ) {
			try {
				$this->unregister();
			} catch ( \Exception $e ) {
				// Force-clear local data to allow fresh registration.
				$this->clear_stored_data();
			}
		}

		// Only register if not already registered.
		if ( $this->is_registered() ) {
			return;
		}

		try {
			$this->register();
		} catch ( \Exception $e ) {
			// Connection itself succeeded, so this must not abort it — but the
			// merchant has to learn that tracking and status callbacks will not
			// arrive. Record the reason for the admin surfaces (#213).
			$this->record_registration_failure( $e );
		}
	}

	/**
	 * Persist why webhook registration failed, for merchant-facing surfaces.
	 *
	 * A 422 on the `url` field is the backend refusing a store URL it cannot
	 * call back — a local hostname or a plain-HTTP site. That is a merchant
	 * configuration problem with a concrete fix, so it is separated from every
	 * other failure (backend down, auth, network), which is transient and
	 * resolves on the next connect.
	 *
	 * @since 1.9.0
	 *
	 * @param \Exception $e The exception raised by register().
	 * @return void
	 */
	private function record_registration_failure( \Exception $e ): void {
		$reason  = self::FAILURE_GENERIC;
		$message = $e->getMessage();

		if ( $e instanceof ValidationException ) {
			$errors = $e->get_errors();
			if ( array_key_exists( 'url', $errors ) ) {
				$reason = self::FAILURE_INSECURE_SITE_URL;
				// The envelope message is a generic "The given data was
				// invalid."; the `url` field error is the reason the backend
				// refused this address, so that is what the merchant reads.
				$url_errors = (array) $errors['url'];
				if ( isset( $url_errors[0] ) && is_string( $url_errors[0] ) && '' !== $url_errors[0] ) {
					$message = $url_errors[0];
				}
			}
		}

		update_option(
			self::OPTION_REGISTRATION_FAILURE,
			array(
				'reason'  => $reason,
				'message' => $message,
				'url'     => $this->get_webhook_url(),
				'time'    => time(),
			),
			false
		);
	}

	/**
	 * Describe the current failure in merchant-facing terms.
	 *
	 * The copy lives beside the state it describes so the admin notice and the
	 * connection panel read it from one place instead of one surface reaching
	 * into the other's rendering class (#213). Returns null while webhook
	 * delivery is configured, which is the normal state.
	 *
	 * @since 1.9.0
	 *
	 * @return array{reason:string,title:string,impact:string,detail:string,url:string,steps:array<int,string>,signature:string}|null
	 */
	public static function describe_registration_failure(): ?array {
		$failure = self::get_registration_failure();

		if ( null === $failure ) {
			return null;
		}

		$impact = __( 'Tracking events and shipment status updates will not reach this store until this is fixed. Shipments and labels are unaffected.', 'shipbg-for-woocommerce' );

		// Dismissal is bound to this signature, so a different reason or a
		// different store URL re-surfaces instead of staying hidden.
		$signature = md5( $failure['reason'] . '|' . $failure['url'] );

		if ( self::FAILURE_INSECURE_SITE_URL === $failure['reason'] ) {
			return array(
				'reason'    => $failure['reason'],
				'title'     => __( 'ShipBG cannot send tracking updates to this store', 'shipbg-for-woocommerce' ),
				'impact'    => $impact,
				'detail'    => sprintf(
					/* translators: %s: reason returned by the ShipBG API, e.g. "The url field must start with one of the following: https://." */
					__( 'ShipBG sends updates only to a public store address that starts with https://, and it refused this store\'s address. Reason from ShipBG: %s', 'shipbg-for-woocommerce' ),
					$failure['message']
				),
				'url'       => $failure['url'],
				'steps'     => array(
					__( 'Serve the store over HTTPS on a public domain, then update the WordPress Site Address.', 'shipbg-for-woocommerce' ),
					__( 'Reconnect ShipBG afterwards — the webhook is registered again automatically with the new address.', 'shipbg-for-woocommerce' ),
					__( 'On a local development site this is expected; tracking updates arrive once the store is live.', 'shipbg-for-woocommerce' ),
				),
				'signature' => $signature,
			);
		}

		return array(
			'reason'    => $failure['reason'],
			'title'     => __( 'ShipBG could not set up tracking updates for this store', 'shipbg-for-woocommerce' ),
			'impact'    => $impact,
			/* translators: %s: error message returned by the ShipBG API. */
			'detail'    => sprintf( __( 'The ShipBG API refused the webhook registration: %s', 'shipbg-for-woocommerce' ), $failure['message'] ),
			'url'       => $failure['url'],
			'steps'     => array(
				__( 'Reconnect ShipBG from the connection settings to retry the registration.', 'shipbg-for-woocommerce' ),
				__( 'If it keeps failing, contact ShipBG support with the message above.', 'shipbg-for-woocommerce' ),
			),
			'signature' => $signature,
		);
	}

	/**
	 * The last recorded webhook registration failure, if any.
	 *
	 * Static so admin notices can read it without constructing a client the
	 * merchant may not be able to authenticate yet.
	 *
	 * @since 1.9.0
	 *
	 * @return array{reason:string,message:string,url:string,time:int}|null Null when registration is healthy.
	 */
	public static function get_registration_failure(): ?array {
		$stored = get_option( self::OPTION_REGISTRATION_FAILURE, null );

		if ( ! is_array( $stored ) || ! isset( $stored['reason'] ) ) {
			return null;
		}

		return array(
			'reason'  => (string) $stored['reason'],
			'message' => isset( $stored['message'] ) ? (string) $stored['message'] : '',
			'url'     => isset( $stored['url'] ) ? (string) $stored['url'] : '',
			'time'    => isset( $stored['time'] ) ? (int) $stored['time'] : 0,
		);
	}

	/**
	 * Handle the shipbg_disconnected action.
	 *
	 * Auto-unregisters webhooks when the plugin disconnects from the
	 * ShipBG API. This behavior can be disabled via the
	 * `shipbg_deregister_webhooks_on_disconnect` filter.
	 *
	 * Note: The API token may already be revoked by the time this
	 * handler runs, so the API deletion is best-effort only.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function on_disconnected(): void {
		/**
		 * Filters whether webhooks should be deregistered on disconnect.
		 *
		 * Return false to keep the webhook registered after disconnecting.
		 * This may be useful during temporary disconnections or debugging.
		 *
		 * @since 1.0.0
		 *
		 * @param bool $deregister Whether to deregister webhooks. Default true.
		 */
		$should_deregister = apply_filters( 'shipbg_deregister_webhooks_on_disconnect', true );

		if ( ! $should_deregister ) {
			return;
		}

		// Best-effort unregistration — token may already be revoked.
		try {
			$this->unregister();
		} catch ( \Exception $e ) {
			/**
			 * Fires after a webhook is unregistered.
			 *
			 * @since 1.0.0
			 */
			do_action( 'shipbg_webhook_unregistered' );
		}

		// Unconditionally, because unregister() returns early without clearing
		// when no subscription was ever registered — which is precisely the
		// insecure-URL case the failure record describes. Disconnecting takes
		// local state with it on every path (#213).
		$this->clear_stored_data();
	}

	/**
	 * Check if the site URL has changed since webhook registration.
	 *
	 * Compares the stored site URL from registration time against the
	 * current site URL to detect domain changes, migrations, or
	 * environment switches that would invalidate the webhook endpoint.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if the site URL has changed, false otherwise.
	 */
	public function has_site_url_changed(): bool {
		if ( ! $this->is_registered() ) {
			return false;
		}

		$stored_url = get_option( self::OPTION_SITE_URL, '' );

		if ( ! is_string( $stored_url ) || '' === $stored_url ) {
			return false;
		}

		return get_site_url() !== $stored_url;
	}

	/**
	 * Get the webhook callback URL.
	 *
	 * Returns the REST API endpoint URL where ShipBG will send webhook
	 * payloads. Defaults to {site_url}/wp-json/shipbg/v1/webhook.
	 * Can be overridden via the `shipbg_webhook_url` filter.
	 *
	 * @since 1.0.0
	 *
	 * @return string Webhook callback URL.
	 */
	private function get_webhook_url(): string {
		$url = rest_url( 'shipbg/v1/webhook' );

		/**
		 * Filters the webhook callback URL registered with ShipBG.
		 *
		 * Useful for custom REST URL structures, reverse proxies,
		 * or development environments with non-standard URLs.
		 *
		 * @since 1.0.0
		 *
		 * @param string $url The webhook endpoint URL.
		 */
		return (string) apply_filters( 'shipbg_webhook_url', $url );
	}

	/**
	 * Get the list of webhook events to subscribe to.
	 *
	 * Returns all supported webhook events by default. Can be modified
	 * via the `shipbg_webhook_events` filter to subscribe to a subset
	 * of events.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, string> Array of event names.
	 */
	private function get_events(): array {
		/**
		 * Filters the webhook events to subscribe to.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, string> $events Default list of all supported events.
		 */
		return (array) apply_filters( 'shipbg_webhook_events', self::EVENTS );
	}

	/**
	 * Encrypt a webhook secret for storage.
	 *
	 * Uses OpenSSL AES-256-CBC encryption with a key derived from the
	 * WordPress auth salt. Falls back to XOR obfuscation if OpenSSL
	 * is unavailable.
	 *
	 * @since 1.0.0
	 *
	 * @param string $secret Raw secret to encrypt.
	 * @return string Encrypted secret string.
	 */
	private function encrypt_secret( string $secret ): string {
		if ( function_exists( 'openssl_encrypt' ) ) {
			return $this->openssl_encrypt_secret( $secret );
		}

		return $this->fallback_encrypt_secret( $secret );
	}

	/**
	 * Decrypt a stored webhook secret.
	 *
	 * Uses OpenSSL AES-256-CBC decryption with a key derived from the
	 * WordPress auth salt. Falls back to XOR de-obfuscation if OpenSSL
	 * is unavailable.
	 *
	 * @since 1.0.0
	 *
	 * @param string $encrypted Encrypted secret string.
	 * @return string Decrypted secret or empty string on failure.
	 */
	private function decrypt_secret( string $encrypted ): string {
		if ( function_exists( 'openssl_encrypt' ) ) {
			return $this->openssl_decrypt_secret( $encrypted );
		}

		return $this->fallback_decrypt_secret( $encrypted );
	}

	/**
	 * Encrypt secret using OpenSSL AES-256-CBC.
	 *
	 * Generates a random IV, encrypts the secret as raw binary,
	 * and returns the IV prepended to the ciphertext, all base64-encoded.
	 *
	 * @since 1.0.0
	 *
	 * @param string $secret Raw secret to encrypt.
	 * @return string Base64-encoded encrypted string, or empty on failure.
	 */
	private function openssl_encrypt_secret( string $secret ): string {
		$key       = $this->get_encryption_key();
		$iv_length = openssl_cipher_iv_length( self::CIPHER );

		if ( false === $iv_length ) {
			return '';
		}

		$iv = openssl_random_pseudo_bytes( $iv_length );

		$encrypted = openssl_encrypt( $secret, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );

		if ( false === $encrypted ) {
			return '';
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( $iv . $encrypted );
	}

	/**
	 * Decrypt secret using OpenSSL AES-256-CBC.
	 *
	 * Decodes the base64 string, extracts the IV, and decrypts the ciphertext.
	 *
	 * @since 1.0.0
	 *
	 * @param string $encrypted Base64-encoded encrypted string.
	 * @return string Decrypted secret or empty string on failure.
	 */
	private function openssl_decrypt_secret( string $encrypted ): string {
		$key = $this->get_encryption_key();

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$data = base64_decode( $encrypted, true );

		if ( false === $data ) {
			return '';
		}

		$iv_length = openssl_cipher_iv_length( self::CIPHER );

		if ( false === $iv_length ) {
			return '';
		}

		if ( strlen( $data ) <= $iv_length ) {
			return '';
		}

		$iv             = substr( $data, 0, $iv_length );
		$encrypted_data = substr( $data, $iv_length );

		if ( ! is_string( $iv ) || ! is_string( $encrypted_data ) ) {
			return '';
		}

		$decrypted = openssl_decrypt( $encrypted_data, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );

		if ( false === $decrypted ) {
			return '';
		}

		return $decrypted;
	}

	/**
	 * Fallback encryption using XOR with WordPress salt.
	 *
	 * Used when the OpenSSL extension is not available.
	 * Provides obfuscation rather than cryptographic security.
	 *
	 * @since 1.0.0
	 *
	 * @param string $secret Raw secret to encrypt.
	 * @return string Base64-encoded obfuscated string.
	 */
	private function fallback_encrypt_secret( string $secret ): string {
		$key     = $this->get_encryption_key();
		$key_len = strlen( $key );
		$result  = '';

		for ( $i = 0, $len = strlen( $secret ); $i < $len; $i++ ) {
			$result .= chr( ord( $secret[ $i ] ) ^ ord( $key[ $i % $key_len ] ) );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( $result );
	}

	/**
	 * Fallback decryption using XOR with WordPress salt.
	 *
	 * Used when the OpenSSL extension is not available.
	 *
	 * @since 1.0.0
	 *
	 * @param string $encrypted Base64-encoded obfuscated string.
	 * @return string Decrypted secret or empty string on failure.
	 */
	private function fallback_decrypt_secret( string $encrypted ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$data = base64_decode( $encrypted, true );

		if ( false === $data ) {
			return '';
		}

		$key     = $this->get_encryption_key();
		$key_len = strlen( $key );
		$result  = '';

		for ( $i = 0, $len = strlen( $data ); $i < $len; $i++ ) {
			$result .= chr( ord( $data[ $i ] ) ^ ord( $key[ $i % $key_len ] ) );
		}

		return $result;
	}

	/**
	 * Get the encryption key derived from the WordPress auth salt.
	 *
	 * Uses SHA-256 to derive a 32-byte binary key from the WordPress
	 * AUTH salt, suitable for AES-256 encryption.
	 *
	 * @since 1.0.0
	 *
	 * @return string 32-byte binary encryption key.
	 */
	private function get_encryption_key(): string {
		return hash( 'sha256', wp_salt( 'auth' ), true );
	}

	/**
	 * Clear all stored webhook data.
	 *
	 * Removes the webhook ID, encrypted secret, and stored site URL
	 * from the WordPress options table.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function clear_stored_data(): void {
		delete_option( self::OPTION_WEBHOOK_ID );
		delete_option( self::OPTION_WEBHOOK_SECRET );
		delete_option( self::OPTION_SITE_URL );
		// The recorded failure describes a connection that no longer exists,
		// and a merchant whose site URL is still unreachable cannot clear it by
		// re-registering successfully — so it goes with the rest (#213).
		delete_option( self::OPTION_REGISTRATION_FAILURE );
	}
}
