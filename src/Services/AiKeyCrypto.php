<?php
/**
 * AiKeyCrypto file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Symmetric crypto for storing third-party AI provider API keys (BYOK)
 * in wp_options without leaving them in plaintext on disk.
 *
 * Mirrors AuthService's AES-256-CBC scheme so a fresh OpenSSL install
 * keeps the same security envelope as the ShipBG API token. Falls back
 * to XOR obfuscation only when OpenSSL is missing — same as AuthService.
 *
 * Ciphertext is base64-encoded and prefixed with "shipbg-aikey:v1:" so
 * read paths can short-circuit when they see a plaintext key written by
 * an older version of the plugin (no double-decrypt corruption).
 *
 * @since 1.0.0
 */
final class AiKeyCrypto {

	const CIPHER = 'AES-256-CBC';
	const PREFIX = 'shipbg-aikey:v1:';

	/**
	 * Encrypt a plaintext API key for wp_options storage.
	 *
	 * @param  string $plaintext  Raw API key.
	 * @return string Encrypted ciphertext with version prefix, or empty string when input empty.
	 */
	public static function encrypt( string $plaintext ): string {
		if ( '' === $plaintext ) {
			return '';
		}

		if ( self::is_encrypted( $plaintext ) ) {
			return $plaintext;
		}

		$key = self::derive_key();

		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv_length = openssl_cipher_iv_length( self::CIPHER );
			if ( false === $iv_length ) {
				return self::PREFIX . self::fallback_encrypt( $plaintext, $key );
			}
			$iv         = openssl_random_pseudo_bytes( $iv_length );
			$ciphertext = openssl_encrypt( $plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );
			if ( false === $ciphertext ) {
				return self::PREFIX . self::fallback_encrypt( $plaintext, $key );
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			return self::PREFIX . base64_encode( $iv . $ciphertext );
		}

		return self::PREFIX . self::fallback_encrypt( $plaintext, $key );
	}

	/**
	 * Decrypt a stored API key. Plain strings (no prefix) pass through unchanged
	 * so legacy unencrypted values keep working until the merchant re-saves.
	 *
	 * @param  string $stored  Value as read from wp_options.
	 * @return string Plaintext API key, or empty string on failure.
	 */
	public static function decrypt( string $stored ): string {
		if ( '' === $stored ) {
			return '';
		}

		if ( ! self::is_encrypted( $stored ) ) {
			return $stored;
		}

		$payload = substr( $stored, strlen( self::PREFIX ) );
		$key     = self::derive_key();

		if ( function_exists( 'openssl_decrypt' ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$data = base64_decode( $payload, true );
			if ( false === $data ) {
				return self::fallback_decrypt( $payload, $key );
			}
			$iv_length = openssl_cipher_iv_length( self::CIPHER );
			if ( false === $iv_length || strlen( $data ) <= $iv_length ) {
				return self::fallback_decrypt( $payload, $key );
			}
			$iv         = substr( $data, 0, $iv_length );
			$ciphertext = substr( $data, $iv_length );
			$plaintext  = openssl_decrypt( $ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );
			if ( false === $plaintext ) {
				return '';
			}
			return $plaintext;
		}

		return self::fallback_decrypt( $payload, $key );
	}

	/**
	 * Whether a stored value carries the version prefix.
	 *
	 * @param  string $value  Value to inspect.
	 */
	public static function is_encrypted( string $value ): bool {
		return 0 === strpos( $value, self::PREFIX );
	}

	/**
	 * Derive a 32-byte symmetric key from the WordPress AUTH salt.
	 */
	private static function derive_key(): string {
		$salt = defined( 'AUTH_KEY' ) && '' !== AUTH_KEY ? AUTH_KEY : 'shipbg-fallback-key';
		return hash( 'sha256', $salt, true );
	}

	/**
	 * XOR fallback used only when OpenSSL is unavailable.
	 *
	 * @param  string $plaintext  Raw text.
	 * @param  string $key        Derived binary key.
	 */
	private static function fallback_encrypt( string $plaintext, string $key ): string {
		$key_len = strlen( $key );
		$result  = '';
		for ( $i = 0, $len = strlen( $plaintext ); $i < $len; $i++ ) {
			$result .= chr( ord( $plaintext[ $i ] ) ^ ord( $key[ $i % $key_len ] ) );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( $result );
	}

	/**
	 * Reverse of fallback_encrypt.
	 *
	 * @param  string $encoded  Base64 payload (without prefix).
	 * @param  string $key      Derived binary key.
	 */
	private static function fallback_decrypt( string $encoded, string $key ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$data = base64_decode( $encoded, true );
		if ( false === $data ) {
			return '';
		}
		$key_len = strlen( $key );
		$result  = '';
		for ( $i = 0, $len = strlen( $data ); $i < $len; $i++ ) {
			$result .= chr( ord( $data[ $i ] ) ^ ord( $key[ $i % $key_len ] ) );
		}
		return $result;
	}
}
