<?php
/**
 * Invalid monetary value.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by Money when a value is not a valid amount. Callers surface it as a
 * visible error; there is no guessed or defaulted amount.
 */
final class InvalidMoneyException extends \InvalidArgumentException {
}
