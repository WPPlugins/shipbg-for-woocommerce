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
}
