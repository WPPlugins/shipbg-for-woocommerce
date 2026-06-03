<?php
/**
 * ApiException file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Base API exception class used by all API-specific exceptions.
 */
class ApiException extends Exceptions\ApiException {
}
