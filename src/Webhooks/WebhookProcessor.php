<?php
/**
 * WebhookProcessor file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Webhooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\Services\TrackingService;
use ShipBG\WooCommerce\Webhooks\Handlers\ShipmentStatusHandler;
use ShipBG\WooCommerce\Webhooks\Handlers\TrackingHandler;
use ShipBG\WooCommerce\Webhooks\Handlers\LabelHandler;
use ShipBG\WooCommerce\Webhooks\Handlers\CODHandler;

defined( 'ABSPATH' ) || exit;

/**
 * Webhook event dispatcher.
 *
 * Registers default webhook handlers and provides the
 * `shipbg_webhook_handlers` filter for custom handler registration.
 * Each handler is hooked into the `shipbg_webhook_event_{type}` action
 * fired by WebhookEndpoint.
 *
 * @since 1.0.0
 */
class WebhookProcessor {

	/**
	 * Tracking service instance (nullable for disconnected state).
	 *
	 * @var TrackingService|null
	 */
	private $tracking_service;

	/**
	 * Whether handlers have been registered.
	 *
	 * @var bool
	 */
	private $initialized = false;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param TrackingService|null $tracking_service Optional tracking service for API calls.
	 */
	public function __construct( $tracking_service = null ) {
		$this->tracking_service = $tracking_service;
	}

	/**
	 * Initialize webhook event handlers.
	 *
	 * Registers default handlers and applies the `shipbg_webhook_handlers`
	 * filter so third-party code can add or override handlers.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function init() {
		if ( $this->initialized ) {
			return;
		}

		$this->initialized = true;

		$handlers = $this->get_default_handlers();

		/**
		 * Filters the map of webhook event types to handler callbacks.
		 *
		 * Allows adding, removing, or replacing webhook event handlers.
		 * Each entry maps an event type string to a callable that receives
		 * the webhook payload array as its only argument.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, callable> $handlers Map of event_type => callable.
		 */
		$handlers = apply_filters( 'shipbg_webhook_handlers', $handlers );

		if ( ! is_array( $handlers ) ) {
			return;
		}

		foreach ( $handlers as $event_type => $callback ) {
			if ( ! is_string( $event_type ) || ! is_callable( $callback ) ) {
				continue;
			}

			add_action( 'shipbg_webhook_event_' . $event_type, $callback );
		}
	}

	/**
	 * Build the default handler map.
	 *
	 * Creates handler instances and maps each supported event type to
	 * the appropriate handler callback.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, callable> Map of event_type => callable.
	 */
	private function get_default_handlers() {
		$shipment_handler = new ShipmentStatusHandler();
		$tracking_handler = new TrackingHandler( $this->tracking_service );
		$label_handler    = new LabelHandler();
		$cod_handler      = new CODHandler();

		return array(
			'shipment.status_changed' => array( $shipment_handler, 'handle' ),
			'shipment.delivered'      => array( $shipment_handler, 'handle' ),
			'shipment.failed'         => array( $shipment_handler, 'handle' ),
			'tracking.updated'        => array( $tracking_handler, 'handle' ),
			'label.ready'             => array( $label_handler, 'handle' ),
			'cod.collected'           => array( $cod_handler, 'handle' ),
			'cod.transferred'         => array( $cod_handler, 'handle' ),
		);
	}
}
