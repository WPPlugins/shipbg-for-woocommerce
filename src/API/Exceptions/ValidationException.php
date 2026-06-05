<?php
/**
 * ValidationException file.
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
 * Exception for 422 API responses.
 */
class ValidationException extends ApiException {

	/**
	 * Field-level validation errors.
	 *
	 * @var array<string, array<int, string>>
	 */
	protected $errors;

	/**
	 * Constructor.
	 *
	 * @param string                            $message Error message.
	 * @param array<string, array<int, string>> $errors Validation errors.
	 * @param int                               $status_code HTTP status code.
	 * @param int                               $code Exception code.
	 * @param mixed                             $previous Previous throwable.
	 * @param string|null                       $type Problem type URI (RFC 7807).
	 */
	public function __construct( $message = '', array $errors = array(), $status_code = 422, $code = 0, $previous = null, $type = null ) {
		$this->errors = $errors;

		parent::__construct( $message, $status_code, $code, $previous, $type );
	}

	/**
	 * Get validation errors by field.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function get_errors() {
		return $this->errors;
	}
}
