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
	 * Constructor.
	 *
	 * @param string $message Error message.
	 * @param int    $status_code HTTP status code.
	 * @param int    $code Exception code.
	 * @param mixed  $previous Previous throwable.
	 */
	public function __construct( $message = '', $status_code = 0, $code = 0, $previous = null ) {
		$this->status_code = (int) $status_code;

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
}
