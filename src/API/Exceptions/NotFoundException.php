<?php
/**
 * NotFoundException file.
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
 * Exception for 404 API responses.
 */
class NotFoundException extends ApiException {
}
