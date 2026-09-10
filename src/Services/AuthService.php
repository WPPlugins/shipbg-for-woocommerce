<?php
/**
 * AuthService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

use ShipBG\WooCommerce\API\Client;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Authentication service for the ShipBG API.
 *
 * Handles token-based authentication with the ShipBG API, including:
 * - Creating tokens via email/password authentication.
 * - Revoking tokens on disconnect.
 * - Encrypted token storage in wp_options.
 * - Account information management.
 *
 * Uses WordPress HTTP API directly rather than the API Client, because
 * authentication is the bootstrap step that creates the token before
 * a Client instance can exist.
 *
 * Hooks:
 * - Action `shipbg_connected`: Fires after successful API connection.
 * - Action `shipbg_disconnected`: Fires after successful disconnection.
 * - Filter `shipbg_encrypt_token`: Allows custom token encryption.
 * - Filter `shipbg_decrypt_token`: Allows custom token decryption.
 * - Filter `shipbg_api_base_url`: Allows overriding the API base URL.
 *
 * @since 1.0.0
 */
class AuthService {

	/**
	 * Option key for the encrypted API token.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	const TOKEN_OPTION = 'shipbg_api_token';

	/**
	 * Option key for the token ID used for revocation.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	const TOKEN_ID_OPTION = 'shipbg_token_id';

	/**
	 * Option key for the account ID.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	const ACCOUNT_ID_OPTION = 'shipbg_user_id';

	/**
	 * Option key for the user email.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	const USER_EMAIL_OPTION = 'shipbg_user_email';

	/**
	 * Option key for the user name.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	const USER_NAME_OPTION = 'shipbg_user_name';

	/**
	 * Option key for the connected domain.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	const DOMAIN_OPTION = 'shipbg_connected_domain';

	/**
	 * OpenSSL cipher algorithm for token encryption.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	const CIPHER = 'aes-256-cbc';

	/**
	 * API base URL.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private $api_url;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $api_url  Optional API base URL override.
	 */
	public function __construct( string $api_url = '' ) {
		if ( '' !== $api_url ) {
			$this->api_url = rtrim( $api_url, '/' );
		} else {
			$this->api_url = $this->get_default_api_url();
		}
	}

	/**
	 * Connect to the ShipBG API.
	 *
	 * Authenticates with email and password, stores the resulting encrypted token,
	 * and persists account information. Fires the 'shipbg_connected' action on success.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $email  User email address.
	 * @param  string $password  User password.
	 * @return array{token: string, user: array<string, mixed>, account_id: string}|\WP_Error
	 */
	public function connect( string $email, string $password ) {
		$request_body = wp_json_encode(
			array(
				'email'       => $email,
				'password'    => $password,
				'device_name' => 'woocommerce-plugin',
			)
		);

		if ( false === $request_body ) {
			return new \WP_Error(
				'shipbg_encoding_error',
				__( 'Failed to encode request data.', 'shipbg-for-woocommerce' )
			);
		}

		$response = wp_remote_post(
			$this->api_url . '/auth/tokens',
			array(
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
					'User-Agent'   => 'ShipBG-WooCommerce/' . $this->get_plugin_version(),
				),
				'body'    => $request_body,
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'shipbg_connection_failed',
				sprintf(
					/* translators: %s: Error message from the HTTP request. */
					__( 'Could not connect to ShipBG API: %s', 'shipbg-for-woocommerce' ),
					$response->get_error_message()
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 201 !== $code ) {
			return $this->handle_auth_error( $code, is_array( $body ) ? $body : null );
		}

		if ( ! is_array( $body ) ) {
			return new \WP_Error(
				'shipbg_invalid_response',
				__( 'Invalid response from ShipBG API.', 'shipbg-for-woocommerce' )
			);
		}

		if ( empty( $body['access_token'] ) || ! is_string( $body['access_token'] ) ) {
			return new \WP_Error(
				'shipbg_invalid_response',
				__( 'Invalid response from ShipBG API.', 'shipbg-for-woocommerce' )
			);
		}

		$token    = $body['access_token'];
		$token_id = isset( $body['token_id'] ) ? (string) $body['token_id'] : '';
		$user     = isset( $body['user'] ) && is_array( $body['user'] ) ? $body['user'] : array();

		$this->store_token( $token, $token_id );
		$this->store_account_info( $user );

		$result = array(
			'token'      => $token,
			'user'       => $user,
			'account_id' => isset( $user['id'] ) ? (string) $user['id'] : '',
		);

		/**
		 * Fires after a successful API connection.
		 *
		 * @since 1.0.0
		 *
		 * @param  array{token: string, user: array<string, mixed>, account_id: string}  $result  Connection result data.
		 */
		do_action( 'shipbg_connected', $result );

		return $result;
	}

	/**
	 * Disconnect from the ShipBG API.
	 *
	 * Revokes the current token via the API and clears all stored credentials.
	 * Always clears local data, even if the API revocation request fails.
	 * Fires the 'shipbg_disconnected' action after cleanup.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Always returns true.
	 */
	public function disconnect(): bool {
		$token    = $this->get_token();
		$token_id = get_option( self::TOKEN_ID_OPTION, '' );

		if ( '' !== $token && is_string( $token_id ) && '' !== $token_id ) {
			$plugin_version = $this->get_plugin_version();

			wp_remote_request(
				$this->api_url . '/auth/tokens/' . $token_id,
				array(
					'method'  => 'DELETE',
					'headers' => array_merge(
						array(
							'Authorization' => 'Bearer ' . $token,
							'Accept'        => 'application/json',
							'User-Agent'    => 'ShipBG-WooCommerce/' . $plugin_version,
						),
						Client::capability_headers( $plugin_version )
					),
					'timeout' => 30,
				)
			);
		}

		$this->clear_stored_data();

		/**
		 * Fires after a successful disconnection.
		 *
		 * @since 1.0.0
		 */
		do_action( 'shipbg_disconnected' );

		return true;
	}

	/**
	 * Check if connected to the ShipBG API.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if a valid token is stored, false otherwise.
	 */
	public function is_connected(): bool {
		$token = $this->get_token();

		return '' !== $token;
	}

	/**
	 * Get the decrypted API token.
	 *
	 * @since 1.0.0
	 *
	 * @return string Decrypted token or empty string if not stored.
	 */
	public function get_token(): string {
		$stored = get_option( self::TOKEN_OPTION, '' );

		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}

		// Sanctum tokens have the literal form "{id}|{40-char-hex}". If the
		// option was written as plaintext (e.g. manual `wp option update`
		// during development), self-heal by re-storing it encrypted.
		if ( preg_match( '/^\d+\|[A-Za-z0-9]{40,}$/', $stored ) === 1 ) {
			$this->store_token( $stored );
			return $stored;
		}

		return $this->decrypt_token( $stored );
	}

	/**
	 * Get stored account information.
	 *
	 * @since 1.0.0
	 *
	 * @return array{account_id: string, email: string, name: string, domain: string} Stored account data.
	 */
	public function get_account_info(): array {
		return array(
			'account_id' => (string) get_option( self::ACCOUNT_ID_OPTION, '' ),
			'email'      => (string) get_option( self::USER_EMAIL_OPTION, '' ),
			'name'       => (string) get_option( self::USER_NAME_OPTION, '' ),
			'domain'     => (string) get_option( self::DOMAIN_OPTION, '' ),
		);
	}

	/**
	 * Store a Sanctum token received via the Connect flow.
	 *
	 * @since 1.1.0
	 *
	 * @param  array<string, mixed> $data  Token exchange response data.
	 */
	public function store_connect_token( array $data ): void {
		$token   = isset( $data['token'] ) && is_string( $data['token'] ) ? $data['token'] : '';
		$account = isset( $data['user'] ) && is_array( $data['user'] ) ? $data['user'] : array();

		if ( '' !== $token ) {
			$this->store_token( $token );
		}

		$account_id = isset( $account['id'] ) ? sanitize_text_field( (string) $account['id'] ) : '';
		$email      = isset( $account['email'] ) ? sanitize_email( (string) $account['email'] ) : '';
		$name       = isset( $account['name'] ) ? sanitize_text_field( (string) $account['name'] ) : '';

		$domain = isset( $data['domain'] ) ? sanitize_text_field( (string) $data['domain'] ) : '';

		update_option( self::ACCOUNT_ID_OPTION, $account_id, false );
		update_option( self::USER_EMAIL_OPTION, $email, false );
		update_option( self::USER_NAME_OPTION, $name, false );
		update_option( self::DOMAIN_OPTION, $domain, false );

		do_action( 'shipbg_connected', $data );
	}

	/**
	 * Store encrypted token and token ID.
	 *
	 * Token ID is supplied by the backend as a separate field on the
	 * /auth/tokens response. As a fallback (e.g. when called from the
	 * Connect flow which only has the raw token), the leading "id|"
	 * segment is parsed when no explicit ID is provided.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $token     Raw API token.
	 * @param  string $token_id  Token ID for revocation (optional).
	 */
	private function store_token( string $token, string $token_id = '' ): void {
		if ( '' === $token_id ) {
			$parts    = explode( '|', $token, 2 );
			$token_id = isset( $parts[1] ) ? $parts[0] : '';
		}

		$encrypted = $this->encrypt_token( $token );

		update_option( self::TOKEN_OPTION, $encrypted, false );
		update_option( self::TOKEN_ID_OPTION, sanitize_text_field( $token_id ), false );
	}

	/**
	 * Store account information from the API response.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed> $user  User data from the API response.
	 */
	private function store_account_info( array $user ): void {
		$account_id = isset( $user['id'] ) ? sanitize_text_field( (string) $user['id'] ) : '';
		$email      = isset( $user['email'] ) ? sanitize_email( (string) $user['email'] ) : '';
		$name       = isset( $user['name'] ) ? sanitize_text_field( (string) $user['name'] ) : '';

		update_option( self::ACCOUNT_ID_OPTION, $account_id, false );
		update_option( self::USER_EMAIL_OPTION, $email, false );
		update_option( self::USER_NAME_OPTION, $name, false );
	}

	/**
	 * Clear all stored authentication data.
	 *
	 * Removes the encrypted token, token ID, and all account information
	 * from the WordPress options table.
	 *
	 * @since 1.0.0
	 */
	private function clear_stored_data(): void {
		delete_option( self::TOKEN_OPTION );
		delete_option( self::TOKEN_ID_OPTION );
		delete_option( self::ACCOUNT_ID_OPTION );
		delete_option( self::USER_EMAIL_OPTION );
		delete_option( self::USER_NAME_OPTION );
		delete_option( self::DOMAIN_OPTION );
	}

	/**
	 * Encrypt a token for storage.
	 *
	 * Uses OpenSSL AES-256-CBC encryption with a key derived from the WordPress
	 * auth salt. Falls back to XOR obfuscation if OpenSSL is unavailable.
	 * Can be overridden via the 'shipbg_encrypt_token' filter.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $token  Raw token to encrypt.
	 * @return string Encrypted token string.
	 */
	private function encrypt_token( string $token ): string {
		/**
		 * Filters the encrypted token value.
		 *
		 * Allows plugins to provide custom token encryption.
		 * Return a non-null string to override default encryption.
		 *
		 * @since 1.0.0
		 *
		 * @param  string|null  $encrypted  Encrypted value, or null to use default.
		 * @param  string  $token  Raw token to encrypt.
		 */
		$custom = apply_filters( 'shipbg_encrypt_token', null, $token );

		if ( is_string( $custom ) ) {
			return $custom;
		}

		if ( function_exists( 'openssl_encrypt' ) ) {
			return $this->openssl_encrypt_token( $token );
		}

		return $this->fallback_encrypt_token( $token );
	}

	/**
	 * Decrypt a stored token.
	 *
	 * Uses OpenSSL AES-256-CBC decryption with a key derived from the WordPress
	 * auth salt. Falls back to XOR de-obfuscation if OpenSSL is unavailable.
	 * Can be overridden via the 'shipbg_decrypt_token' filter.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $encrypted  Encrypted token string.
	 * @return string Decrypted token or empty string on failure.
	 */
	private function decrypt_token( string $encrypted ): string {
		/**
		 * Filters the decrypted token value.
		 *
		 * Allows plugins to provide custom token decryption.
		 * Return a non-null string to override default decryption.
		 *
		 * @since 1.0.0
		 *
		 * @param  string|null  $decrypted  Decrypted value, or null to use default.
		 * @param  string  $encrypted  Encrypted token to decrypt.
		 */
		$custom = apply_filters( 'shipbg_decrypt_token', null, $encrypted );

		if ( is_string( $custom ) ) {
			return $custom;
		}

		if ( function_exists( 'openssl_encrypt' ) ) {
			return $this->openssl_decrypt_token( $encrypted );
		}

		return $this->fallback_decrypt_token( $encrypted );
	}

	/**
	 * Encrypt token using OpenSSL AES-256-CBC.
	 *
	 * Generates a random IV, encrypts the token as raw binary,
	 * and returns the IV prepended to the ciphertext, all base64-encoded.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $token  Raw token to encrypt.
	 * @return string Base64-encoded encrypted string, or empty on failure.
	 */
	private function openssl_encrypt_token( string $token ): string {
		$key       = $this->get_encryption_key();
		$iv_length = openssl_cipher_iv_length( self::CIPHER );

		if ( false === $iv_length ) {
			return '';
		}

		$iv = openssl_random_pseudo_bytes( $iv_length );

		$encrypted = openssl_encrypt( $token, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );

		if ( false === $encrypted ) {
			return '';
		}

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( $iv . $encrypted );
	}

	/**
	 * Decrypt token using OpenSSL AES-256-CBC.
	 *
	 * Decodes the base64 string, extracts the IV, and decrypts the ciphertext.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $encrypted  Base64-encoded encrypted string.
	 * @return string Decrypted token or empty string on failure.
	 */
	private function openssl_decrypt_token( string $encrypted ): string {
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
	 * @param  string $token  Raw token to encrypt.
	 * @return string Base64-encoded obfuscated string.
	 */
	private function fallback_encrypt_token( string $token ): string {
		$key     = $this->get_encryption_key();
		$key_len = strlen( $key );
		$result  = '';

		for ( $i = 0, $len = strlen( $token ); $i < $len; $i++ ) {
			$result .= chr( ord( $token[ $i ] ) ^ ord( $key[ $i % $key_len ] ) );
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
	 * @param  string $encrypted  Base64-encoded obfuscated string.
	 * @return string Decrypted token or empty string on failure.
	 */
	private function fallback_decrypt_token( string $encrypted ): string {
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
	 * Handle authentication error responses.
	 *
	 * Converts HTTP error codes to user-friendly WP_Error objects.
	 *
	 * @since 1.0.0
	 *
	 * @param  int                       $code  HTTP response code.
	 * @param  array<string, mixed>|null $body  Parsed response body.
	 */
	private function handle_auth_error( int $code, ?array $body ): \WP_Error {
		$message = '';

		if ( null !== $body && isset( $body['message'] ) && is_string( $body['message'] ) ) {
			$message = $body['message'];
		}

		switch ( $code ) {
			case 401:
				return new \WP_Error(
					'shipbg_invalid_credentials',
					__( 'Invalid email or password. Please check your credentials.', 'shipbg-for-woocommerce' )
				);

			case 422:
				return $this->handle_validation_error( $body );

			case 429:
				return new \WP_Error(
					'shipbg_rate_limited',
					__( 'Too many connection attempts. Please try again later.', 'shipbg-for-woocommerce' )
				);

			default:
				return new \WP_Error(
					'shipbg_auth_error',
					sprintf(
						/* translators: 1: HTTP status code, 2: Error message from the API. */
						__( 'Authentication failed (HTTP %1$d): %2$s', 'shipbg-for-woocommerce' ),
						$code,
						'' !== $message ? $message : __( 'Unknown error', 'shipbg-for-woocommerce' )
					)
				);
		}
	}

	/**
	 * Handle 422 validation error response.
	 *
	 * Extracts field-level error messages from the API response body.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>|null $body  Parsed response body.
	 */
	private function handle_validation_error( ?array $body ): \WP_Error {
		if ( null === $body || ! isset( $body['errors'] ) || ! is_array( $body['errors'] ) ) {
			return new \WP_Error(
				'shipbg_validation_error',
				__( 'Invalid data provided.', 'shipbg-for-woocommerce' )
			);
		}

		$error_messages = array();

		foreach ( $body['errors'] as $field_errors ) {
			if ( is_array( $field_errors ) ) {
				foreach ( $field_errors as $error ) {
					if ( is_string( $error ) ) {
						$error_messages[] = $error;
					}
				}
			}
		}

		$display_message = ! empty( $error_messages )
			? implode( ' ', $error_messages )
			: __( 'Invalid data provided.', 'shipbg-for-woocommerce' );

		return new \WP_Error( 'shipbg_validation_error', $display_message );
	}

	/**
	 * Get the default API base URL.
	 *
	 * Delegates to {@see \ShipBG\WooCommerce\Core\Plugin::get_api_url()} so all
	 * resolution (constant → filter → default) lives in one place.
	 *
	 * @since 1.0.0
	 *
	 * @return string API base URL with trailing slash removed.
	 */
	private function get_default_api_url(): string {
		return \ShipBG\WooCommerce\Core\Plugin::get_api_url();
	}
	/**
	 * Get the plugin version for HTTP User-Agent header.
	 *
	 * @since 1.0.0
	 *
	 * @return string Plugin version string.
	 */
	private function get_plugin_version(): string {
		if ( defined( 'SHIPBG_VERSION' ) ) {
			return (string) constant( 'SHIPBG_VERSION' );
		}

		return '1.0.0';
	}
}
