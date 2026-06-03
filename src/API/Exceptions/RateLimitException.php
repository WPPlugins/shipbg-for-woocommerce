<?php
/**
 * RateLimitException file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Exceptions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\API\ApiException;

defined( 'ABSPATH' ) || exit;

/**
 * Exception for 429 API responses.
 */
class RateLimitException extends ApiException {

	/**
	 * Retry delay in seconds.
	 *
	 * @var int
	 */
	protected $retry_after;

	/**
	 * Constructor.
	 *
	 * @param string $message Error message.
	 * @param int    $status_code HTTP status code.
	 * @param int    $retry_after Retry delay in seconds.
	 * @param int    $code Exception code.
	 * @param mixed  $previous Previous throwable.
	 */
	public function __construct( $message = '', $status_code = 429, $retry_after = 0, $code = 0, $previous = null ) {
		$this->retry_after = max( 0, (int) $retry_after );

		parent::__construct( $message, $status_code, $code, $previous );
	}

	/**
	 * Get retry delay in seconds.
	 *
	 * @return int
	 */
	public function get_retry_after() {
		return $this->retry_after;
	}
}
