<?php
/**
 * AuthorizationException file.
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
 * Exception for 403 API responses.
 */
class AuthorizationException extends ApiException {
}
