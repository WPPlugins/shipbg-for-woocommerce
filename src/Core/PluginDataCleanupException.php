<?php
/**
 * Plugin data cleanup exception.
 *
 * @package ShipBG\WooCommerce
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Raised when ShipBG-owned data cannot be deleted completely.
 */
final class PluginDataCleanupException extends \RuntimeException {
}
