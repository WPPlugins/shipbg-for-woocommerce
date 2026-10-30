<?php
/**
 * ApiException file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Exceptions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Base exception for ShipBG API errors.
 */
class ApiException extends \RuntimeException {

	/**
	 * HTTP status code.
	 *
	 * @var int
	 */
	protected $status_code;

	/**
	 * Problem type URI from the API response (RFC 7807 "type" field).
	 *
	 * @var string|null
	 */
	protected $type;

	/**
	 * Constructor.
	 *
	 * @param string      $message Error message.
	 * @param int         $status_code HTTP status code.
	 * @param int         $code Exception code.
	 * @param mixed       $previous Previous throwable.
	 * @param string|null $type Problem type URI (RFC 7807).
	 */
	public function __construct( $message = '', $status_code = 0, $code = 0, $previous = null, $type = null ) {
		$this->status_code = (int) $status_code;
		$this->type        = is_string( $type ) && '' !== $type ? $type : null;

		parent::__construct( (string) $message, (int) $code, $previous );
	}

	/**
	 * Get HTTP status code.
	 *
	 * @return int
	 */
	public function get_status_code() {
		return $this->status_code;
	}

	/**
	 * Get the RFC 7807 problem type URI, or null when the backend did not supply one.
	 *
	 * @return string|null
	 */
	public function get_type(): ?string {
		return $this->type;
	}

	/**
	 * Problem extension members (RFC 7807) other than the standard ones.
	 *
	 * @var array<string, mixed>
	 */
	protected $extensions = array();

	/**
	 * Attach the backend problem extensions unchanged.
	 *
	 * @param array<string, mixed> $extensions Extension members.
	 * @return static
	 */
	public function with_extensions( array $extensions ) {
		$this->extensions = $extensions;

		return $this;
	}

	/**
	 * The problem body exactly as the backend (or the client for a transport failure) produced it.
	 *
	 * @var array<string, mixed>
	 */
	protected $problem = array();

	/**
	 * Attach the normalized problem body.
	 *
	 * @param array<string, mixed> $problem Problem body.
	 * @return static
	 */
	public function with_problem( array $problem ) {
		$this->problem = $problem;

		return $this;
	}

	/**
	 * The normalized problem body; empty when the exception was not built from an API answer.
	 *
	 * @return array<string, mixed>
	 */
	public function problem(): array {
		return $this->problem;
	}

	/**
	 * Get the backend problem extensions.
	 *
	 * @return array<string, mixed>
	 */
	public function get_extensions(): array {
		return $this->extensions;
	}
}
