<?php
/**
 * WebhookEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\Webhooks\WebhookEndpoint as SecureWebhookEndpoint;

defined( 'ABSPATH' ) || exit;

/**
 * Backward-compatible alias for the secure webhook endpoint.
 *
 * @since 1.0.0
 */
class WebhookEndpoint extends SecureWebhookEndpoint {}
