<?php
/**
 * ShipmentService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Admin\ProductCustomsFields;
use ShipBG\WooCommerce\Admin\SenderSettings;
use ShipBG\WooCommerce\Core\Logger;
use ShipBG\WooCommerce\Shipping\CODHandler;

/**
 * Shipment management service.
 *
 * Provides CRUD operations for shipments via the ShipBG API,
 * plus WooCommerce order integration for automated shipment creation.
 *
 * Hooks:
 * - Filter `shipbg_shipment_data`: Modify shipment data before API call.
 * - Filter `shipbg_shipment_from_order`: Modify order-to-shipment mapping.
 * - Action `shipbg_shipment_created`: Fires after successful shipment creation.
 * - Action `shipbg_shipment_cancelled`: Fires after successful cancellation.
 *
 * @since 1.0.0
 */
class ShipmentService {

	/**
	 * Order meta key for the ShipBG shipment ID.
	 *
	 * @var string
	 */
	const META_SHIPMENT_ID = '_shipbg_shipment_id';

	/**
	 * Order meta key for the carrier used.
	 *
	 * @var string
	 */
	const META_CARRIER = '_shipbg_carrier';

	/**
	 * Order meta key for the cash-on-delivery amount sent to the carrier, in minor units.
	 *
	 * @var string
	 */
	const META_COD_AMOUNT = '_shipbg_cod_amount';

	/**
	 * Order meta key for the currency of the cash-on-delivery amount sent to the carrier.
	 *
	 * @var string
	 */
	const META_COD_CURRENCY = '_shipbg_cod_currency';

	/**
	 * Order meta that belongs to the order's shipment, cleared when that
	 * shipment is cancelled. The carrier choice, pickup selection, pricing
	 * snapshot and the merchant's metabox input are the order's and survive,
	 * so a replacement shipment needs nothing re-entered. Shared by every
	 * cancel surface.
	 *
	 * @since 1.9.0
	 * @var string[]
	 */
	const SHIPMENT_META_KEYS = array(
		self::META_SHIPMENT_ID,
		'_shipbg_tracking_code',
		'_shipbg_carrier_shipment_id',
		'_shipbg_label_url',
		'_shipbg_label_ready',
		'_shipbg_status',
		'_shipbg_tracking_events',
		'_shipbg_tracking_status',
		self::META_COD_AMOUNT,
		self::META_COD_CURRENCY,
	);

	/**
	 * Terminal tracking states where the carrier no longer permits cancellation.
	 *
	 * For every non-terminal state the cancel action stays offered and the
	 * carrier is the authority: if it rejects (e.g. already picked up), the
	 * endpoint surfaces the real error rather than the UI guessing the exact
	 * boundary. Shared by the order metabox and the orders-list row so both
	 * surfaces answer "can this still be cancelled?" the same way.
	 *
	 * @since 1.8.5
	 * @var string[]
	 */
	const NON_CANCELLABLE_STATUSES = array(
		'delivered',
		'returned',
		'returned_to_sender',
		'failed_delivery',
		'failed',
		'cancelled',
	);

	/**
	 * API client instance.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Sender settings instance.
	 *
	 * @var SenderSettings
	 */
	private $sender_settings;

	/**
	 * Carrier service instance.
	 *
	 * @var CarrierService|null
	 */
	private $carrier_service;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Client              $client          API client instance.
	 * @param SenderSettings      $sender_settings Sender settings instance.
	 * @param CarrierService|null $carrier_service Carrier service instance.
	 */
	public function __construct( Client $client, SenderSettings $sender_settings, ?CarrierService $carrier_service = null ) {
		$this->client          = $client;
		$this->sender_settings = $sender_settings;
		$this->carrier_service = $carrier_service;
	}

	/**
	 * Build the POST /shipments body without sending it.
	 *
	 * The single place that turns shipment parts into the wire body, shared by
	 * {@see self::create()} and by order batches, which hand the same body to
	 * the backend to create the shipment there.
	 *
	 * @since 1.9.0
	 *
	 * @param string                           $carrier            Carrier identifier.
	 * @param array<string, mixed>             $sender             Sender address data.
	 * @param array<string, mixed>             $recipient          Recipient address data.
	 * @param array<string, mixed>             $parcel             Parcel dimensions and weight.
	 * @param array<string, mixed>             $options            Shipment options (COD, declared value, etc.).
	 * @param string                           $service_type       Service type (e.g. door-to-door, door-to-office).
	 * @param string                           $order_ref          WooCommerce order reference number.
	 * @param array<string, mixed>             $carrier_options    Carrier-specific options keyed by carrier slug.
	 * @param string                           $service_code       Carrier-specific service code.
	 * @param string                           $carrier_account_id Carrier account UUID.
	 * @param string                           $display_currency   Currency to display rates in.
	 * @param float|null                       $rate_amount        Pre-computed rate amount, or null to let the backend price the shipment.
	 * @param string                           $rate_currency      Currency of the pre-computed rate amount.
	 * @param array<string, mixed>|null        $rate_snapshot      Rate snapshot payload.
	 * @param array<int, array<string, mixed>> $goods              Canonical order-item customs data.
	 * @param array<string, mixed>|null        $cod                Raw WooCommerce COD order facts.
	 * @param array<string, mixed>|null        $fiscal_document    The order's lines for a receipt the carrier issues with the COD.
	 *
	 * @return array<string, mixed> The shipment body for the ShipBG API.
	 *
	 * @throws ApiException If the carrier cannot be used for shipments yet.
	 */
	public function build_payload( $carrier, array $sender, array $recipient, array $parcel, array $options, $service_type, $order_ref, array $carrier_options = array(), $service_code = '', $carrier_account_id = '', $display_currency = '', $rate_amount = null, $rate_currency = '', $rate_snapshot = null, array $goods = array(), $cod = null, $fiscal_document = null ) {
		$carrier = (string) $carrier;
		if ( CarrierService::is_carrier_unavailable( $carrier ) ) {
			throw new ApiException(
				sprintf(
					/* translators: %s: carrier name */
					esc_html__( '%s is coming soon and cannot be used for shipments yet.', 'shipbg-for-woocommerce' ),
					esc_html( CarrierService::get_supported_carriers()[ $carrier ] ?? $carrier )
				),
				400
			);
		}

		// Backend collapsed the legacy `service_type`/`service_code` pair into a
		// single `service_code` field. Prefer the carrier-specific code when set,
		// fall back to the high-level service type (door-to-door / door-to-office).
		$resolved_service_code = '' !== $service_code ? $service_code : $service_type;

		$data = array(
			'carrier'      => $carrier,
			'from_address' => $sender,
			'to_address'   => $recipient,
			'parcel'       => $parcel,
			'options'      => $options,
			'service_code' => $resolved_service_code,
			'order_ref'    => $order_ref,
		);

		if ( ! empty( $carrier_options ) ) {
			$data['carrier_options'] = $carrier_options;
		}

		if ( '' !== $carrier_account_id ) {
			$data['carrier_account_id'] = $carrier_account_id;
		}

		if ( '' !== $display_currency ) {
			$data['currency'] = $display_currency;
		}

		if ( null !== $rate_amount && is_numeric( $rate_amount ) ) {
			$data['rate_amount'] = (int) $rate_amount;
		}

		if ( '' !== $rate_currency ) {
			$data['rate_currency'] = (string) $rate_currency;
		}

		if ( null !== $rate_snapshot && is_array( $rate_snapshot ) ) {
			$data['rate_snapshot'] = $rate_snapshot;
		}

		if ( ! empty( $goods ) ) {
			$data['goods'] = $goods;
		}

		if ( is_array( $cod ) ) {
			$data['cod'] = $cod;
		}

		if ( is_array( $fiscal_document ) ) {
			$data['fiscal_document'] = $fiscal_document;
		}

		/**
		 * Filters shipment data before sending to the ShipBG API.
		 *
		 * Allows modification of all shipment parameters before the API call.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $data Shipment data to send.
		 *
		 * @return array<string, mixed> Modified shipment data.
		 */
		$data = apply_filters( 'shipbg_shipment_data', $data );

		return $data;
	}

	/**
	 * Create a shipment via the ShipBG API.
	 *
	 * Sends shipment data to POST /shipments and returns the created shipment.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>             $carrier         Carrier identifier.
	 * @param array<string, mixed>             $sender          Sender address data.
	 * @param array<string, mixed>             $recipient       Recipient address data.
	 * @param array<string, mixed>             $parcel          Parcel dimensions and weight.
	 * @param array<string, mixed>             $options         Shipment options (COD, declared value, etc.).
	 * @param string                           $service_type    Service type (e.g. door-to-door, door-to-office).
	 * @param string                           $order_ref       WooCommerce order reference number.
	 * @param array<string, mixed>             $carrier_options Carrier-specific options keyed by carrier slug.
	 * @param string                           $service_code    Carrier-specific service code.
	 * @param string                           $carrier_account_id Carrier account UUID.
	 * @param string                           $display_currency   Currency to display rates in.
	 * @param float|null                       $rate_amount        Pre-computed rate amount, or null to let the backend price the shipment.
	 * @param string                           $rate_currency      Currency of the pre-computed rate amount.
	 * @param array<string, mixed>|null        $rate_snapshot      Rate snapshot payload.
	 * @param array<int, array<string, mixed>> $goods       Canonical order-item customs data.
	 * @param array<string, mixed>|null        $cod         Raw WooCommerce COD order facts.
	 *
	 * @return array<string, mixed> Created shipment data from the API.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function create( $carrier, array $sender, array $recipient, array $parcel, array $options, $service_type, $order_ref, array $carrier_options = array(), $service_code = '', $carrier_account_id = '', $display_currency = '', $rate_amount = null, $rate_currency = '', $rate_snapshot = null, array $goods = array(), $cod = null ) {
		$data = $this->build_payload( $carrier, $sender, $recipient, $parcel, $options, $service_type, $order_ref, $carrier_options, $service_code, $carrier_account_id, $display_currency, $rate_amount, $rate_currency, $rate_snapshot, $goods, $cod );

		$shipment = $this->post_shipment( $data );
		$this->announce_created( $shipment, $data, null );

		return $shipment;
	}

	/**
	 * Fire `shipbg_shipment_created` for a shipment the API created.
	 *
	 * Post-creation hooks are side effects: a listener crash must never hide
	 * the fact that the shipment was already created on the API.
	 *
	 * @param array<string, mixed> $shipment Created shipment data.
	 * @param array<string, mixed> $data     The data sent to the API.
	 * @param \WC_Order|null       $order    The order the shipment was created for, or null when
	 *                                       it was created through create() without an order.
	 *
	 * @return void
	 */
	public function announce_created( array $shipment, array $data, ?\WC_Order $order ): void {
		try {
			/**
			 * Fires once per created shipment. For shipments created from an
			 * order, it fires after the order's `_shipbg_*` shipment meta has
			 * been saved.
			 *
			 * `$data` has two shapes. Order and direct paths (metabox, orders-list
			 * row, legacy REST): the payload sent to the API (`order_ref`,
			 * `carrier`, `recipient`, `parcel`, ...). Batch path: the stored batch
			 * item as ShipBG returned it (`external_order_id`, `order_ref`,
			 * `status`, `linkable`, `in_progress`, `shipment`, ...) plus
			 * `batch_id`; the request body that was sent is not available there.
			 * `order_ref` is present in both.
			 *
			 * `$order` is the WooCommerce order the shipment was created for, on
			 * every order path including batches. It is null only for shipments
			 * created through `ShipmentService::create()` without an order. Use it
			 * instead of looking the order up by `order_ref`: that is the order
			 * number, which can differ from the order ID.
			 *
			 * @since 1.0.0
			 * @since 1.9.3 Added `$order`.
			 *
			 * @param array<string, mixed> $shipment The created shipment data.
			 * @param array<string, mixed> $data     The payload sent to the API, or on the
			 *                                       batch path the stored batch item plus `batch_id`.
			 * @param \WC_Order|null       $order    The WooCommerce order, or null without one.
			 */
			do_action( 'shipbg_shipment_created', $shipment, $data, $order );
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'shipbg_shipment_created hook error: %s', $e->getMessage() ) );
		}
	}

	/**
	 * POST a built shipment payload to the API.
	 *
	 * Does not fire `shipbg_shipment_created`; callers announce it once their
	 * own persistence is done.
	 *
	 * @param array<string, mixed> $data Built shipment payload.
	 *
	 * @return array<string, mixed> Created shipment data from the API.
	 *
	 * @throws ApiException If the API request fails.
	 */
	private function post_shipment( array $data ) {
		// `idempotent` opts this call into the Client's transport-layer
		// Idempotency-Key minting. The middleware on POST /shipments rejects
		// requests without the header.
		// The backend words an error the merchant fixes in the order in their language.
		$response = $this->client->post(
			'/shipments',
			$data,
			array(
				'idempotent' => true,
				'headers'    => array( 'Accept-Language' => Client::accept_language() ),
			)
		);

		return isset( $response['data'] ) ? $response['data'] : $response;
	}

	/**
	 * Ask ShipBG which cash-on-delivery amount creating this order's shipment would send.
	 *
	 * Sends the same body {@see self::create_from_order()} would POST; the backend
	 * resolves the amount with the creation's own rules and calls no carrier.
	 *
	 * @since 1.10.6
	 *
	 * @param \WC_Order            $order     WooCommerce order instance.
	 * @param array<string, mixed> $overrides Request choices from OrderShipmentService::prepare_shipment().
	 *
	 * @return array{cod_amount: int|null, cod_currency: string|null} Amount in minor units, null when nothing is collected.
	 *
	 * @throws \InvalidArgumentException If required order data is missing.
	 * @throws ApiException              If the API request fails.
	 */
	public function preview_cod_amount( \WC_Order $order, array $overrides ): array {
		$response = $this->client->post(
			'/shipments:cod-amount',
			$this->build_order_payload( $order, array( 'creation_source' => 'metabox' ), $overrides ),
			array( 'headers' => array( 'Accept-Language' => Client::accept_language() ) )
		);
		$data     = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : $response;

		return array(
			'cod_amount'   => isset( $data['cod_amount'] ) && is_int( $data['cod_amount'] ) ? $data['cod_amount'] : null,
			'cod_currency' => isset( $data['cod_currency'] ) && is_string( $data['cod_currency'] ) ? $data['cod_currency'] : null,
		);
	}

	/**
	 * Get a shipment by ID from the ShipBG API.
	 *
	 * @since 1.0.0
	 *
	 * @param string $shipment_id ShipBG shipment UUID.
	 *
	 * @return array<string, mixed> Shipment data from the API.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get( $shipment_id ) {
		$response = $this->client->get( '/shipments/' . $shipment_id );

		return isset( $response['data'] ) ? $response['data'] : $response;
	}

	/**
	 * List shipments from the ShipBG API with optional filters.
	 *
	 * Returns paginated shipment data including links and meta.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $filters Query filters (carrier, status, order_ref, page, per_page, etc.).
	 *
	 * @return array<string, mixed> Paginated response with data, links, and meta keys.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function list_shipments( array $filters = array() ) {
		return $this->client->get_paginated( '/shipments', $filters );
	}

	/**
	 * Get shipments by WooCommerce order reference.
	 *
	 * Convenience wrapper around list_shipments() that filters by order_ref.
	 *
	 * @since 1.0.0
	 *
	 * @param string $order_ref WooCommerce order reference number.
	 *
	 * @return array<int, array<string, mixed>> Array of matching shipment data.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_by_order_ref( $order_ref ) {
		$result = $this->list_shipments(
			array(
				'order_ref' => $order_ref,
			)
		);

		return isset( $result['data'] ) ? $result['data'] : array();
	}

	/**
	 * Cancel a shipment via the ShipBG API.
	 *
	 * @since 1.0.0
	 *
	 * @param string $shipment_id ShipBG shipment UUID.
	 *
	 * @return array<string, mixed> Cancellation response data.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function cancel( $shipment_id ) {
		$response = $this->client->post( '/shipments/' . $shipment_id . ':cancel' );
		$result   = isset( $response['data'] ) ? $response['data'] : $response;

		/**
		 * Fires after a shipment is cancelled successfully via the API.
		 *
		 * @since 1.0.0
		 *
		 * @param string               $shipment_id The cancelled shipment UUID.
		 * @param array<string, mixed> $result      The cancellation response data.
		 */
		do_action( 'shipbg_shipment_cancelled', $shipment_id, $result );

		return $result;
	}

	/**
	 * Create a shipment from a WooCommerce order.
	 *
	 * Higher-level method that extracts all necessary data from a WC_Order,
	 * builds the shipment payload, and sends it to the ShipBG API.
	 * Stores the resulting shipment ID and carrier in order meta.
	 *
	 * Does NOT auto-create shipments on order placement — this must be
	 * called explicitly (e.g. from admin meta box or REST endpoint).
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order            $order            WooCommerce order instance.
	 * @param array<string, mixed> $overrides        Optional overrides from explicit user input.
	 * @param array<string, mixed> $creation_context Shipment creation context.
	 *
	 * @return array<string, mixed> Created shipment data from the API.
	 *
	 * @throws \InvalidArgumentException If required order data is missing.
	 */
	public function create_from_order( \WC_Order $order, array $overrides = array(), array $creation_context = array() ) {
		$shipment_data = $this->build_order_shipment_data( $order, $overrides, $creation_context );

		$data     = $this->build_payload( ...$this->payload_arguments( $shipment_data ) );
		$shipment = $this->post_shipment( $data );

		// Store shipment ID and carrier in order meta.
		// Meta persistence is a side effect — if it fails, the shipment still
		// exists on the API and must be reported as created to the UI.
		if ( ! empty( $shipment['id'] ) ) {
			try {
				$order->update_meta_data( self::META_SHIPMENT_ID, $shipment['id'] );
				$order->update_meta_data( self::META_CARRIER, $shipment_data['carrier'] );

				if ( ! empty( $shipment['tracking_code'] ) ) {
					$order->update_meta_data( '_shipbg_tracking_code', (string) $shipment['tracking_code'] );
				}

				self::project_lifecycle_meta( $order, $shipment );

				if ( ! empty( $shipment['carrier_shipment_id'] ) ) {
					$order->update_meta_data( '_shipbg_carrier_shipment_id', (string) $shipment['carrier_shipment_id'] );
				}

				if ( ! empty( $shipment['rate_amount'] ) ) {
					$order->update_meta_data( '_shipbg_rate_amount', (string) $shipment['rate_amount'] );
				}

				if ( ! empty( $shipment['rate_currency'] ) ) {
					$order->update_meta_data( '_shipbg_rate_currency', (string) $shipment['rate_currency'] );
				}

				self::project_cod_meta( $order, $shipment );

				$order->save();
			} catch ( \Throwable $e ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( 'ShipBG: Failed to save shipment meta for order #%s: %s', $order->get_order_number(), $e->getMessage() ) );
			}
		}

		$this->announce_created( $shipment, $data, $order );

		return $shipment;
	}

	/**
	 * Build the shipment body for an order exactly as {@see self::create_from_order()} would send it.
	 *
	 * Order batches use this to hand the backend the same body a metabox
	 * create sends, so there is one order → shipment mapping, not two.
	 *
	 * @since 1.9.0
	 *
	 * @param \WC_Order            $order            WooCommerce order instance.
	 * @param array<string, mixed> $creation_context Shipment creation context.
	 * @param array<string, mixed> $overrides        Request choices from OrderShipmentService::prepare_shipment().
	 *
	 * @return array<string, mixed> The POST /shipments body for this order.
	 *
	 * @throws \InvalidArgumentException If required order data is missing.
	 * @throws ApiException              If the order's carrier cannot be used yet.
	 */
	public function build_order_payload( \WC_Order $order, array $creation_context = array(), array $overrides = array() ): array {
		return $this->build_payload( ...$this->payload_arguments( $this->build_order_shipment_data( $order, $overrides, $creation_context ) ) );
	}

	/**
	 * Map an order's shipment data onto the positional arguments of {@see self::create()}.
	 *
	 * @since 1.9.0
	 *
	 * @param array<string, mixed> $shipment_data Shipment data from {@see self::build_order_shipment_data()}.
	 *
	 * @return array<int, mixed> Arguments for create() / build_payload().
	 */
	private function payload_arguments( array $shipment_data ): array {
		return array(
			$shipment_data['carrier'],
			$shipment_data['sender'],
			$shipment_data['recipient'],
			$shipment_data['parcel'],
			$shipment_data['options'],
			$shipment_data['service_type'],
			$shipment_data['order_ref'],
			isset( $shipment_data['carrier_options'] ) && is_array( $shipment_data['carrier_options'] ) ? $shipment_data['carrier_options'] : array(),
			isset( $shipment_data['service_code'] ) ? (string) $shipment_data['service_code'] : '',
			isset( $shipment_data['carrier_account_id'] ) ? (string) $shipment_data['carrier_account_id'] : '',
			isset( $shipment_data['display_currency'] ) ? (string) $shipment_data['display_currency'] : '',
			isset( $shipment_data['rate_amount'] ) ? $shipment_data['rate_amount'] : null,
			isset( $shipment_data['rate_currency'] ) ? (string) $shipment_data['rate_currency'] : '',
			isset( $shipment_data['rate_snapshot'] ) ? $shipment_data['rate_snapshot'] : null,
			isset( $shipment_data['goods'] ) && is_array( $shipment_data['goods'] ) ? $shipment_data['goods'] : array(),
			isset( $shipment_data['cod'] ) && is_array( $shipment_data['cod'] ) ? $shipment_data['cod'] : null,
			isset( $shipment_data['fiscal_document'] ) && is_array( $shipment_data['fiscal_document'] ) ? $shipment_data['fiscal_document'] : null,
		);
	}

	/**
	 * Extract every shipment field from a WooCommerce order.
	 *
	 * @since 1.9.0
	 *
	 * @param \WC_Order            $order            WooCommerce order instance.
	 * @param array<string, mixed> $overrides        Optional overrides from explicit user input.
	 * @param array<string, mixed> $creation_context Shipment creation context.
	 *
	 * @return array<string, mixed> Shipment data after the `shipbg_shipment_from_order` filter.
	 *
	 * @throws \InvalidArgumentException If required order data is missing.
	 */
	private function build_order_shipment_data( \WC_Order $order, array $overrides, array $creation_context ): array {
		$carrier = '';

		if ( isset( $overrides['courier'] ) && '' !== (string) $overrides['courier'] ) {
			$carrier = sanitize_text_field( (string) $overrides['courier'] );
		}

		if ( '' === $carrier ) {
			$carrier = $this->extract_carrier( $order );
		}

		$carrier = sanitize_key( $carrier );

		if ( ! array_key_exists( $carrier, CarrierService::CARRIERS ) ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: %s: unsupported carrier slug. */
					esc_html__( 'Unknown ShipBG carrier: %s.', 'shipbg-for-woocommerce' ),
					esc_html( $carrier )
				)
			);
		}

		$creation_source = $this->resolve_creation_source( $creation_context );

		$service_type = '';

		if ( isset( $overrides['service_type'] ) && '' !== (string) $overrides['service_type'] ) {
			$service_type = sanitize_text_field( (string) $overrides['service_type'] );
		}

		if ( '' === $service_type ) {
			$service_type = $this->extract_service_type( $order );
		}

		$service_code = '';

		if ( isset( $overrides['service_code'] ) && '' !== (string) $overrides['service_code'] ) {
			$service_code = sanitize_text_field( (string) $overrides['service_code'] );
		}

		if ( '' === $service_code ) {
			$service_code = $this->extract_service_code( $order );
		}

		$sender           = array();
		$recipient        = $this->build_recipient( $order );
		$parcel           = $this->build_parcel( $order );
		$goods            = $this->build_goods( $order );
		$original_content = isset( $parcel['description'] ) ? (string) $parcel['description'] : '';
		$content_origin   = 'order_items';

		if ( isset( $overrides['weight'] ) && is_numeric( $overrides['weight'] ) ) {
			$override_weight = (float) $overrides['weight'];

			if ( $override_weight <= 0 ) {
				throw new \InvalidArgumentException( esc_html__( 'Weight must be a positive number.', 'shipbg-for-woocommerce' ) );
			}
			$parcel['weight'] = $override_weight; // Rounded after unit conversion.
		}

		if ( isset( $overrides['description'] ) && '' !== (string) $overrides['description'] ) {
			$parcel['description'] = sanitize_textarea_field( (string) $overrides['description'] );
			$content_origin        = 'manual_override';
		}

		foreach ( array( 'length', 'width', 'height' ) as $dim ) {
			if ( array_key_exists( $dim, $overrides ) && null === $overrides[ $dim ] ) {
				// The merchant explicitly left this dimension blank: send none
				// rather than the product/default size build_parcel() derived.
				unset( $parcel[ $dim ] );
				continue;
			}

			if ( isset( $overrides[ $dim ] ) && is_numeric( $overrides[ $dim ] ) ) {
				if ( (float) $overrides[ $dim ] < 0 ) {
					throw new \InvalidArgumentException( esc_html( self::negative_dimension_error( $dim ) ) );
				}
				$parcel[ $dim ] = (float) $overrides[ $dim ]; // Rounded after unit conversion.
			}
		}

		if ( isset( $overrides['count'] ) && is_numeric( $overrides['count'] ) ) {
			if ( (float) $overrides['count'] < 1 || floor( (float) $overrides['count'] ) !== (float) $overrides['count'] ) {
				throw new \InvalidArgumentException( esc_html__( 'Parcel count must be a whole number of at least 1.', 'shipbg-for-woocommerce' ) );
			}
			$parcel['count'] = (int) $overrides['count'];
		}

		$canonical_content = isset( $parcel['description'] ) ? (string) $parcel['description'] : '';
		$canonical_input   = $this->normalize_shipment_content( $canonical_content );

		if ( '' === $canonical_input ) {
			throw new \InvalidArgumentException(
				esc_html__( 'Shipment content requires order items or a manual description.', 'shipbg-for-woocommerce' )
			);
		}

		$content_context = array(
			'carrier_slug'     => $carrier,
			'service_type'     => $service_type,
			'service_code'     => $service_code,
			'creation_source'  => $creation_source,
			'content_origin'   => $content_origin,
			'original_content' => $original_content,
		);

		/**
		 * Filters the canonical shipment content for every ShipBG carrier.
		 *
		 * @since 1.8.5
		 *
		 * @param string               $canonical_content Current canonical shipment content.
		 * @param \WC_Order            $order             Source WooCommerce order.
		 * @param array<string, string> $content_context   Carrier-neutral shipment context.
		 *
		 * @return string Filtered shipment content.
		 */
		$filtered_content = apply_filters( 'shipbg_shipment_content', $canonical_content, $order, $content_context );

		/**
		 * Filters the canonical shipment content for a specific ShipBG carrier.
		 *
		 * The dynamic portion of the hook name is a validated carrier slug, for
		 * example `shipbg_shipment_content_speedy` or
		 * `shipbg_shipment_content_econt`.
		 *
		 * @since 1.8.5
		 *
		 * @param string               $filtered_content Current canonical shipment content.
		 * @param \WC_Order            $order            Source WooCommerce order.
		 * @param array<string, string> $content_context  Carrier-neutral shipment context.
		 *
		 * @return string Filtered shipment content.
		 */
		$filtered_content = apply_filters( 'shipbg_shipment_content_' . $carrier, $filtered_content, $order, $content_context );

		if ( ! is_string( $filtered_content ) ) {
			throw new \InvalidArgumentException(
				esc_html__( 'Shipment content filter must return a string.', 'shipbg-for-woocommerce' )
			);
		}

		$final_content = $this->normalize_shipment_content( $filtered_content );

		if ( '' === $final_content ) {
			throw new \InvalidArgumentException(
				esc_html__( 'Shipment content cannot be empty.', 'shipbg-for-woocommerce' )
			);
		}

		$parcel['description'] = $final_content;
		$final_content_changed = $final_content !== $canonical_input;

		$parcel = ( new UnitConverter() )->convert_parcel( $parcel );

		$options = $this->build_options( $order );

		if ( isset( $overrides['cod_amount_cents'] ) && is_int( $overrides['cod_amount_cents'] ) && $overrides['cod_amount_cents'] > 0 ) {
			$options['cod_amount']   = $overrides['cod_amount_cents'];
			$options['cod_currency'] = (string) $order->get_currency();
		} elseif ( isset( $overrides['cod_amount'] ) ) {
			$cod_amount = Money::try_parse_positive_decimal( $overrides['cod_amount'] );
			if ( null === $cod_amount ) {
				throw new \InvalidArgumentException( esc_html__( 'Cash on delivery amount must be a positive number with no more than two decimal places.', 'shipbg-for-woocommerce' ) );
			}
			$options['cod_amount']   = $cod_amount;
			$options['cod_currency'] = (string) $order->get_currency();
		}

		// The override carries integer minor units already; anything else is a
		// caller bug and must fail instead of being truncated. 0 is a real value.
		if ( array_key_exists( 'declared_value', $overrides ) ) {
			try {
				$options['declared_value'] = Money::assert_minor_units( $overrides['declared_value'] );
			} catch ( InvalidMoneyException $money_error ) {
				throw new \InvalidArgumentException( esc_html__( 'Declared value override must be an integer number of minor units (cents).', 'shipbg-for-woocommerce' ) );
			}
		}

		if ( isset( $overrides['fragile'] ) ) {
			$options['fragile'] = (bool) $overrides['fragile'];
		}

		if ( isset( $overrides['note'] ) && '' !== (string) $overrides['note'] ) {
			$options['note'] = sanitize_textarea_field( (string) $overrides['note'] );
		}

		if ( 'speedy' === $carrier && isset( $overrides['speedy_package_type'] ) ) {
			$options['package_type'] = $overrides['speedy_package_type'];
		}

		$order_ref       = $order->get_order_number();
		$carrier_options = $this->build_carrier_options( $order, $carrier, $overrides );

		if ( $final_content_changed ) {
			$carrier_options = $this->project_legacy_content( $carrier_options, $carrier, $final_content );
		}

		if ( isset( $overrides['note'] ) && '' !== (string) $overrides['note'] ) {
			$carrier_options[ $carrier ]         = isset( $carrier_options[ $carrier ] ) && is_array( $carrier_options[ $carrier ] ) ? $carrier_options[ $carrier ] : array();
			$carrier_options[ $carrier ]['note'] = sanitize_textarea_field( (string) $overrides['note'] );
		}

		// Resolve the pickup-point ID the customer chose at checkout.
		// The metabox stores the universal pickup point UUID as _shipbg_pickup_point_id
		// and passes it via overrides['pickup_point_id']; legacy meta keys are a fallback.
		// A caller that states its point (even an empty one: a home service)
		// is believed; only a caller that states nothing gets the stored point.
		if ( array_key_exists( 'pickup_point_id', $overrides ) ) {
			$pickup_point_id = (string) $overrides['pickup_point_id'];
		} else {
			$pickup_point_id = (string) $order->get_meta( '_shipbg_pickup_point_id' );

			if ( '' === $pickup_point_id ) {
				$pickup_point_id = (string) $order->get_meta( '_shipbg_office_id' );
			}

			if ( '' === $pickup_point_id ) {
				$pickup_point_id = (string) $order->get_meta( '_shipbg_locker_id' );
			}
		}

		// Send the canonical pickup point id; the backend resolves each carrier's wire
		// field (office_code / recipient_office_id / locker_id / destination_location_id)
		// and the Econt office id→code lookup. Keeping that mapping server-side is the
		// thin-adapter contract — do not reintroduce a per-carrier switch here.
		if ( '' !== $pickup_point_id ) {
			if ( ! isset( $carrier_options[ $carrier ] ) || ! is_array( $carrier_options[ $carrier ] ) ) {
				$carrier_options[ $carrier ] = array();
			}
			$carrier_options[ $carrier ]['pickup_point_id'] = $pickup_point_id;
		}

		$carrier_account_id = '';
		if ( isset( $overrides['carrier_account_id'] ) && '' !== (string) $overrides['carrier_account_id'] ) {
			$carrier_account_id = sanitize_text_field( (string) $overrides['carrier_account_id'] );
		}

		if ( '' === $carrier_account_id ) {
			$carrier_account_id = (string) $order->get_meta( '_shipbg_carrier_account_id' );
		}

		$order_currency = (string) $order->get_currency();

		$shipment_data = array(
			'carrier'          => $carrier,
			'sender'           => $sender,
			'recipient'        => $recipient,
			'parcel'           => $parcel,
			'options'          => $options,
			'service_type'     => $service_type,
			'service_code'     => $service_code,
			'order_ref'        => (string) $order_ref,
			'carrier_options'  => $carrier_options,
			'goods'            => $goods,
			'display_currency' => '' !== $order_currency ? $order_currency : 'EUR',
		);

		if ( '' !== $carrier_account_id ) {
			$shipment_data['carrier_account_id'] = $carrier_account_id;
		}

		// A carrier can issue the receipt for the cash it collects, made from
		// the order's own lines (#445); the backend decides whether this
		// shipment carries one. The block travels only for a store with the
		// feature, so every other store's request stays byte-identical; the
		// cached answer only decides that, the backend checks the feature itself.
		if ( CODHandler::is_cod_order( $order ) && IntegrationFeatures::is_enabled_cached( IntegrationFeatures::SPEEDY_FISCAL_RECEIPT ) ) {
			$shipment_data['fiscal_document'] = ( new FiscalDocumentBuilder() )->document( $order );
		}

		// Forward the rate quoted to the customer at checkout. These are
		// produced by ShipBGShippingMethod::process_delivery_options from
		// the selected DeliveryOption.price / .currency and mirrored onto
		// the order by ClassicCheckoutHandler::save_order_shipping_item_meta,
		// so the backend can bill the same amount even when the carrier's
		// create-shipment response omits pricing (PostOne).
		$rate_amount_meta = (string) $order->get_meta( '_shipbg_rate_amount' );
		if ( '' !== $rate_amount_meta && is_numeric( $rate_amount_meta ) ) {
			$shipment_data['rate_amount'] = (int) $rate_amount_meta;
		}
		$rate_currency_meta = (string) $order->get_meta( '_shipbg_rate_currency' );
		if ( '' !== $rate_currency_meta ) {
			$shipment_data['rate_currency'] = $rate_currency_meta;
		}

		$rate_snapshot_meta = (string) $order->get_meta( '_shipbg_rate_snapshot' );
		if ( '' !== $rate_snapshot_meta ) {
			$decoded_snapshot = json_decode( $rate_snapshot_meta, true );
			if ( is_array( $decoded_snapshot ) ) {
				$shipment_data['rate_snapshot'] = $decoded_snapshot;
			}
		}

		/**
		 * Filters the shipment data built from a WooCommerce order.
		 * Filters the shipment data built from a WooCommerce order.
		 *
		 * Allows modification of the order-to-shipment mapping before the API call.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $shipment_data The built shipment data.
		 * @param \WC_Order            $order         The source WooCommerce order.
		 *
		 * @return array<string, mixed> Modified shipment data.
		 */
		$shipment_data = apply_filters( 'shipbg_shipment_from_order', $shipment_data, $order );

		if ( ! is_array( $shipment_data ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Shipment payload must be an array.', 'shipbg-for-woocommerce' ) );
		}

		$required_keys = array( 'carrier', 'sender', 'recipient', 'parcel', 'options', 'service_type', 'order_ref' );

		foreach ( $required_keys as $required_key ) {
			if ( ! isset( $shipment_data[ $required_key ] ) ) {
				throw new \InvalidArgumentException(
					sprintf(
						/* translators: %s: missing shipment payload field key. */
						esc_html__( 'Missing shipment field: %s.', 'shipbg-for-woocommerce' ),
						esc_html( $required_key )
					)
				);
			}
		}

		return $shipment_data;
	}

	/**
	 * Project backend lifecycle facts onto order meta, verbatim.
	 *
	 * The backend is the single authority on shipment status and label
	 * readiness; the plugin stores exactly what the API said and never
	 * computes lifecycle state itself. Readiness absence is stored as an
	 * absent key so empty() checks stay correct.
	 *
	 * @since 1.8.3
	 *
	 * @param \WC_Order            $order    WooCommerce order to stamp.
	 * @param array<string, mixed> $shipment Shipment payload from the ShipBG API.
	 *
	 * @return void
	 */
	public static function project_lifecycle_meta( \WC_Order $order, array $shipment ): void {
		if ( ! empty( $shipment['status'] ) && is_string( $shipment['status'] ) ) {
			$order->update_meta_data( '_shipbg_status', sanitize_text_field( $shipment['status'] ) );
		}

		if ( ! empty( $shipment['label_ready'] ) ) {
			$order->update_meta_data( '_shipbg_label_ready', '1' );
		} else {
			$order->delete_meta_data( '_shipbg_label_ready' );
		}
	}

	/**
	 * Store the cash-on-delivery amount the backend sent to the carrier, verbatim.
	 *
	 * The created shipment's `options.cod_amount` (minor units) and
	 * `options.cod_currency` are what the carrier collects; the order box shows
	 * them. A shipment without COD clears any earlier value.
	 *
	 * @since 1.10.6
	 *
	 * @param \WC_Order            $order    WooCommerce order to stamp.
	 * @param array<string, mixed> $shipment Shipment payload from the ShipBG API.
	 *
	 * @return void
	 */
	public static function project_cod_meta( \WC_Order $order, array $shipment ): void {
		$options  = isset( $shipment['options'] ) && is_array( $shipment['options'] ) ? $shipment['options'] : array();
		$amount   = $options['cod_amount'] ?? null;
		$currency = $options['cod_currency'] ?? null;
		if ( is_int( $amount ) && $amount > 0 && is_string( $currency ) && '' !== $currency ) {
			$order->update_meta_data( self::META_COD_AMOUNT, (string) $amount );
			$order->update_meta_data( self::META_COD_CURRENCY, sanitize_text_field( $currency ) );

			return;
		}

		$order->delete_meta_data( self::META_COD_AMOUNT );
		$order->delete_meta_data( self::META_COD_CURRENCY );
	}

	/**
	 * Extract carrier slug from order shipping method meta.
	 *
	 * Reads the carrier from the first shipping method's meta data.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return string Carrier slug (e.g. 'econt', 'speedy').
	 *
	 * @throws \InvalidArgumentException If no carrier is found in order data.
	 */
	private function extract_carrier( \WC_Order $order ) {
		// Check order-level meta first.
		$carrier = $order->get_meta( '_shipbg_carrier' );

		if ( ! empty( $carrier ) ) {
			return (string) $carrier;
		}

		// Fall back to shipping method meta.
		$shipping_methods = $order->get_shipping_methods();

		foreach ( $shipping_methods as $method ) {
			$method_carrier = $method->get_meta( 'carrier' );

			if ( ! empty( $method_carrier ) ) {
				return (string) $method_carrier;
			}
		}

		throw new \InvalidArgumentException(
			sprintf(
				/* translators: %s: WooCommerce order number. */
				esc_html__( 'No carrier found for order #%s.', 'shipbg-for-woocommerce' ),
				esc_html( (string) $order->get_order_number() )
			)
		);
	}

	/**
	 * Extract service type from order shipping method meta.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return string Service type (e.g. 'door-to-door', 'door-to-office').
	 *
	 * @throws \InvalidArgumentException If no service type is found in order data.
	 */
	private function extract_service_type( \WC_Order $order ) {
		// Check order-level meta first.
		$service_type = $order->get_meta( '_shipbg_service_type' );

		if ( ! empty( $service_type ) ) {
			return (string) $service_type;
		}

		// Fall back to shipping method meta.
		$shipping_methods = $order->get_shipping_methods();

		foreach ( $shipping_methods as $method ) {
			$method_service_type = $method->get_meta( 'service_type' );

			if ( ! empty( $method_service_type ) ) {
				return (string) $method_service_type;
			}
		}

		throw new \InvalidArgumentException(
			sprintf(
				/* translators: %s: WooCommerce order number. */
				esc_html__( 'No service type found for order #%s.', 'shipbg-for-woocommerce' ),
				esc_html( (string) $order->get_order_number() )
			)
		);
	}

	/**
	 * Extract carrier-specific service code from order meta.
	 *
	 * Returns the carrier product code captured during rate calculation
	 * (e.g. PostOne: 'LTR', Speedy: '505'). Returns empty string if not found.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return string Service code or empty string.
	 */
	private function extract_service_code( \WC_Order $order ): string {
		$service_code = $order->get_meta( '_shipbg_service_code' );

		if ( ! empty( $service_code ) ) {
			return (string) $service_code;
		}

		// Fall back to shipping method meta.
		foreach ( $order->get_shipping_methods() as $method ) {
			$method_service_code = $method->get_meta( '_shipbg_service_code' );

			if ( ! empty( $method_service_code ) ) {
				return (string) $method_service_code;
			}
		}

		return '';
	}

	/**
	 * Build recipient address from WooCommerce order shipping data.
	 *
	 * Uses HPOS-compatible WC_Order getter methods exclusively.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return array<string, string> Recipient address data.
	 */
	private function build_recipient( \WC_Order $order ) {
		$shipping_name      = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
		$shipping_company   = trim( (string) $order->get_shipping_company() );
		$shipping_address_2 = trim( (string) $order->get_shipping_address_2() );
		$recipient          = array(
			'name'         => '' !== $shipping_name ? $shipping_name : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'phone'        => $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone(),
			'email'        => $order->get_billing_email(),
			'company'      => '' !== $shipping_company ? $shipping_company : trim( (string) $order->get_billing_company() ),
			'city'         => $order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city(),
			'postal_code'  => $order->get_shipping_postcode() ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
			'street'       => $order->get_shipping_address_1() ? $order->get_shipping_address_1() : $order->get_billing_address_1(),
			'address_line' => '' !== $shipping_address_2 ? $shipping_address_2 : trim( (string) $order->get_billing_address_2() ),
			'region'       => $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state(),
			'country_code' => $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country(),
		);

		return array_filter(
			$recipient,
			static function ( $value ) {
				return '' !== $value && null !== $value;
			}
		);
	}

	/**
	 * Build parcel data from order items.
	 *
	 * Weight and dimensions come from ParcelCalculator, the same calculation
	 * as the checkout quote; the description is built from item names.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return array<string, mixed> Parcel data with weight, dimensions and description.
	 */
	private function build_parcel( \WC_Order $order ) {
		$descriptions = array();

		foreach ( $order->get_items() as $item ) {
			$quantity = (int) $item->get_quantity();

			if ( $quantity < 1 ) {
				continue;
			}

			$descriptions[] = (string) $item->get_name() . ' x' . $quantity;
		}

		$measured = ( new ParcelCalculator() )->for_order( $order );

		return array(
			// Store units: rounding happens once, after conversion to cm/kg, in UnitConverter.
			'weight'      => $measured['weight'],
			'length'      => $measured['length'],
			'width'       => $measured['width'],
			'height'      => $measured['height'],
			'count'       => 1,
			'description' => implode( ', ', $descriptions ),
		);
	}

	/**
	 * Resolve and validate the shipment creation source.
	 *
	 * @since 1.8.5
	 *
	 * @param array<string, mixed> $creation_context Shipment creation context.
	 *
	 * @return string Valid creation source.
	 *
	 * @throws \InvalidArgumentException If the source is not a public contract value.
	 */
	private function resolve_creation_source( array $creation_context ): string {
		$creation_source = isset( $creation_context['creation_source'] ) ? $creation_context['creation_source'] : 'programmatic';

		if ( ! is_string( $creation_source ) || ! in_array( $creation_source, array( 'metabox', 'order_list', 'bulk', 'legacy_rest', 'programmatic' ), true ) ) {
			throw new \InvalidArgumentException(
				esc_html__( 'Invalid shipment creation source.', 'shipbg-for-woocommerce' )
			);
		}

		return $creation_source;
	}

	/**
	 * Normalize shipment content to non-HTML plain text.
	 *
	 * @since 1.8.5
	 *
	 * @param string $content Shipment content.
	 *
	 * @return string Normalized shipment content.
	 */
	private function normalize_shipment_content( string $content ): string {
		return trim( sanitize_textarea_field( wp_strip_all_tags( $content ) ) );
	}

	/**
	 * Project changed canonical content onto old-contract carrier fields.
	 *
	 * These mirrors remain until the contracts that require them are retired.
	 *
	 * @since 1.8.5
	 *
	 * @param array<string, array<string, mixed>> $carrier_options Carrier options.
	 * @param string                              $carrier         Valid carrier slug.
	 * @param string                              $content         Final canonical content.
	 *
	 * @return array<string, array<string, mixed>> Carrier options with required legacy mirror.
	 */
	private function project_legacy_content( array $carrier_options, string $carrier, string $content ): array {
		if ( in_array( $carrier, array( 'postone', 'direx' ), true ) ) {
			$carrier_options[ $carrier ]            = isset( $carrier_options[ $carrier ] ) && is_array( $carrier_options[ $carrier ] ) ? $carrier_options[ $carrier ] : array();
			$carrier_options[ $carrier ]['content'] = $content;
		}

		if ( 'pigeon' === $carrier ) {
			$carrier_options['pigeon']                    = isset( $carrier_options['pigeon'] ) && is_array( $carrier_options['pigeon'] ) ? $carrier_options['pigeon'] : array();
			$carrier_options['pigeon']['inventory_items'] = array(
				array(
					'description' => $content,
					'quantity'    => 1,
				),
			);
		}

		return $carrier_options;
	}

	/**
	 * Project immutable order-line customs snapshots onto the canonical API DTO.
	 *
	 * Missing HS, origin, or unit-weight values remain missing. The carrier owns
	 * validation when its product or destination requires those fields.
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return array<int, array<string, mixed>> Canonical goods items.
	 */
	private function build_goods( \WC_Order $order ): array {
		$goods = array();

		foreach ( $order->get_items() as $item ) {
			$quantity = (int) $item->get_quantity();
			if ( $quantity < 1 ) {
				continue;
			}

			if ( ! ParcelCalculator::line_needs_shipping( $item ) ) {
				continue;
			}

			$goods_item = array(
				'description' => (string) $item->get_name(),
			);

			$hs_code = trim( (string) $item->get_meta( ProductCustomsFields::META_HS_CODE, true ) );
			if ( '' !== $hs_code ) {
				$goods_item['hs_code'] = $hs_code;
			}

			$goods_item['quantity']   = $quantity;
			$goods_item['unit_value'] = Money::from_store_amount( (float) $item->get_subtotal() / $quantity );

			$unit_weight = $item->get_meta( ProductCustomsFields::META_UNIT_WEIGHT_KG, true );
			if ( is_numeric( $unit_weight ) && (float) $unit_weight > 0 ) {
				$goods_item['unit_weight'] = (float) $unit_weight;
			}

			$origin_country = strtoupper( trim( (string) $item->get_meta( ProductCustomsFields::META_ORIGIN_COUNTRY, true ) ) );
			if ( '' !== $origin_country ) {
				$goods_item['origin_country_code'] = $origin_country;
			}

			$goods[] = $goods_item;
		}

		return $goods;
	}

	/**
	 * Build shipment options from WooCommerce order data.
	 *
	 * Includes COD amount for applicable payment methods and
	 * declared value from the merchandise subtotal.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return array<string, mixed> Shipment options.
	 */
	private function build_options( \WC_Order $order ) {
		$options = array(
			'declared_value' => Money::from_store_amount( $order->get_subtotal() ),
		);

		// COD is handled by CODHandler via the shipbg_shipment_from_order filter.
		// Do NOT add COD options here to avoid duplication.

		return $options;
	}

	/**
	 * Build carrier-specific options from settings defaults, order meta, and request overrides.
	 *
	 * Merge priority (highest wins):
	 * 1. Per-order overrides from REST request (metabox selections)
	 * 2. Carrier defaults injected via `shipbg_carrier_options` filter
	 * 3. Order meta legacy fallback (_shipbg_carrier_options)
	 *
	 * Per-order Speedy overrides from $overrides are injected into
	 * $options['speedy'] BEFORE the filter fires, so they count as
	 * "existing" values and win over carrier defaults.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order            $order     WooCommerce order instance.
	 * @param string               $carrier   Carrier slug.
	 * @param array<string, mixed> $overrides Per-order overrides from the endpoint.
	 *
	 * @return array<string, array<string, mixed>> Carrier options keyed by carrier slug.
	 * @throws ApiException When the carrier manifest cannot be read or is not valid.
	 */
	private function build_carrier_options( \WC_Order $order, string $carrier, array $overrides = array() ) {
		$options = array();

		// Which keys are per-shipment handover fields decides what may travel, so an unreadable or invalid
		// manifest refuses the create (ApiException) instead of reading as "no such fields".
		$handover_keys = $this->handover_field_keys( $carrier );
		$meta_options  = $order->get_meta( '_shipbg_carrier_options' );

		if ( is_array( $meta_options ) && ! empty( $meta_options ) ) {
			// A handover field (mode, point) is exactly what the request or the saved order settings chose,
			// or absent: the legacy meta must not fill it in underneath.
			$meta_options        = array_diff_key( $meta_options, array_flip( $handover_keys ) );
			$options[ $carrier ] = array_merge( $options[ $carrier ] ?? array(), $meta_options );
		}

		// Auto-serialized carrier_options from the metabox JS (data-shipbg-scope="carrier:*").
		// These are already structured as { carrier_slug: { key: value } } — merge directly.
		if ( isset( $overrides['carrier_options'] ) && is_array( $overrides['carrier_options'] ) ) {
			foreach ( $overrides['carrier_options'] as $slug => $opts ) {
				if ( is_array( $opts ) && $slug === $carrier ) {
					$options[ $carrier ] = array_merge( $options[ $carrier ] ?? array(), $opts );
				}
			}
		}

		if ( 'econt' === $carrier ) {
			$econt_override      = array();
			$force_econt_address = false;

			if ( isset( $overrides['econt_send_from'] ) ) {
				if ( 'address' === $overrides['econt_send_from'] ) {
					$force_econt_address = true;
				}
			}
			if ( isset( $overrides['econt_payment_side'] ) ) {
				$econt_override['payment_side'] = $overrides['econt_payment_side'];
			}
			if ( isset( $overrides['econt_payment_method'] ) ) {
				$econt_override['payment_method'] = $overrides['econt_payment_method'];
			}
			if ( isset( $overrides['econt_pay_after'] ) ) {
				$econt_override['pay_after'] = $overrides['econt_pay_after'];
			}
			if ( isset( $overrides['econt_sender_office_code'] ) && '' !== (string) $overrides['econt_sender_office_code'] ) {
				// An explicit sender office means office-to-office. Send it under
				// the backend's sender field (NOT office_code, which is the
				// RECEIVER office) and flag send_from so the backend keeps it.
				$econt_override['sender_office_code'] = (string) $overrides['econt_sender_office_code'];
				$econt_override['send_from']          = 'office';
			}
			if ( isset( $overrides['econt_cod_agreement_num'] ) ) {
				$econt_override['cod_agreement_num'] = $overrides['econt_cod_agreement_num'];
			}
			if ( isset( $overrides['econt_sms_notification'] ) ) {
				$econt_override['sms_notification'] = $overrides['econt_sms_notification'];
			}
			if ( ! empty( $econt_override ) ) {
				$options['econt'] = array_merge( $options['econt'] ?? array(), $econt_override );
			}

			if ( $force_econt_address ) {
				$options['econt'] = isset( $options['econt'] ) && is_array( $options['econt'] ) ? $options['econt'] : array();
				// Explicit door pickup. Drop any sender office and signal the
				// backend NOT to re-apply the account's office default, so we
				// honour the merchant's choice instead of silently overriding it.
				unset( $options['econt']['office_code'], $options['econt']['sender_office_code'] );
				$options['econt']['send_from'] = 'address';
			}
		}

		// Inject per-order Speedy overrides so they exist before the defaults filter.
		if ( 'speedy' === $carrier ) {
			$speedy_override  = array();
			$speedy_send_from = $overrides['speedy_send_from'] ?? null;

			if ( 'address' === $speedy_send_from ) {
				$speedy_override['sender_office_id'] = 0;
			}

			if ( isset( $overrides['speedy_payer'] ) ) {
				$speedy_override['payer'] = $overrides['speedy_payer'];
			}
			if ( 'address' !== $speedy_send_from && isset( $overrides['speedy_sender_office_id'] ) ) {
				$speedy_override['sender_office_id'] = (int) $overrides['speedy_sender_office_id'];
			}
			if ( isset( $overrides['speedy_cod_processing_type'] ) ) {
				$speedy_override['cod_processing_type'] = $overrides['speedy_cod_processing_type'];
			}
			if ( isset( $overrides['speedy_saturday_delivery'] ) ) {
				$speedy_override['saturday_delivery'] = $overrides['speedy_saturday_delivery'];
			}
			if ( isset( $overrides['speedy_obp_option'] ) ) {
				$speedy_override['open_before_payment'] = array( 'option' => $overrides['speedy_obp_option'] );
			}
			if ( ! empty( $speedy_override ) ) {
				$options['speedy'] = isset( $options['speedy'] ) && is_array( $options['speedy'] ) ? $options['speedy'] : array();
				$options['speedy'] = array_merge( $options['speedy'], $speedy_override );
			}

			// Transform flat obp_option (from metabox) to nested open_before_payment (backend API format).
			if ( isset( $options['speedy']['obp_option'] ) && is_string( $options['speedy']['obp_option'] ) && '' !== $options['speedy']['obp_option'] ) {
				if ( ! isset( $options['speedy']['open_before_payment'] ) ) {
					$options['speedy']['open_before_payment'] = array( 'option' => $options['speedy']['obp_option'] );
				}
				unset( $options['speedy']['obp_option'] );
			}
		}

		/**
		 * Filters carrier-specific options for a shipment.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, array<string, mixed>> $options Carrier options.
		 * @param \WC_Order                            $order   The WooCommerce order.
		 * @param string                                $carrier Carrier slug.
		 *
		 * @return array<string, array<string, mixed>> Modified carrier options.
		 */
		$options = (array) apply_filters( 'shipbg_carrier_options', $options, $order, $carrier );

		if ( 'speedy' === $carrier ) {
			$options['speedy'] = isset( $options['speedy'] ) && is_array( $options['speedy'] ) ? $options['speedy'] : array();

			if ( ! isset( $options['speedy']['ref1'] ) || '' === (string) $options['speedy']['ref1'] ) {
				$options['speedy']['ref1'] = (string) $order->get_order_number();
			}

			if ( ! isset( $options['speedy']['recipient_email'] ) || '' === (string) $options['speedy']['recipient_email'] ) {
				$billing_email = $order->get_billing_email();
				if ( ! empty( $billing_email ) ) {
					$options['speedy']['recipient_email'] = $billing_email;
				}
			}

			// The declared-value (insurance) toggle is a settings-page-only
			// field — it has no metabox control and therefore never round-trips
			// through the metabox form like other Speedy defaults. Inject it
			// from the merchant's saved carrier defaults so shipment creation
			// gates the Speedy declaredValue service exactly like checkout
			// quotes do.
			if ( ! isset( $options['speedy']['declared_value_enabled'] ) ) {
				$declared_value_enabled = $this->get_declared_value_enabled_default( $order, 'speedy', $overrides );
				if ( null !== $declared_value_enabled ) {
					$options['speedy']['declared_value_enabled'] = $declared_value_enabled;
				}
			}
		}

		if ( 'econt' === $carrier ) {
			$options['econt'] = isset( $options['econt'] ) && is_array( $options['econt'] ) ? $options['econt'] : array();

			if ( ! isset( $options['econt']['order_number'] ) || '' === (string) $options['econt']['order_number'] ) {
				$options['econt']['order_number'] = (string) $order->get_order_number();
			}
		}

		if ( 'sameday' === $carrier ) {
			$options['sameday'] = isset( $options['sameday'] ) && is_array( $options['sameday'] ) ? $options['sameday'] : array();

			// Insurance toggle (settings-page-only, mirrors Speedy): inject from
			// merchant defaults so creation gates insuredValue like checkout.
			if ( ! isset( $options['sameday']['declared_value_enabled'] ) ) {
				$declared_value_enabled = $this->get_declared_value_enabled_default( $order, 'sameday', $overrides );
				if ( null !== $declared_value_enabled ) {
					$options['sameday']['declared_value_enabled'] = $declared_value_enabled;
				}
			}
		}

		if ( 'pigeon' === $carrier ) {
			$options['pigeon'] = isset( $options['pigeon'] ) && is_array( $options['pigeon'] ) ? $options['pigeon'] : array();

			if ( isset( $overrides['description'] ) && '' !== (string) $overrides['description'] ) {
				$options['pigeon']['inventory_items'] = array(
					array(
						'description' => sanitize_textarea_field( (string) $overrides['description'] ),
						'quantity'    => 1,
					),
				);
			} elseif ( ! isset( $options['pigeon']['inventory_items'] ) ) {
				$inventory_items = array();
				foreach ( $order->get_items() as $item ) {
					$inventory_items[] = array(
						'description' => $item->get_name(),
						'quantity'    => (int) $item->get_quantity(),
					);
				}
				$options['pigeon']['inventory_items'] = $inventory_items;
			}
		}

		return $options;
	}

	/**
	 * Keys of the carrier's per-shipment handover fields the backend declares (none while the feature is off).
	 *
	 * @param string $carrier Carrier slug.
	 * @return array<int, string>
	 * @throws ApiException When the manifest cannot be read.
	 */
	private function handover_field_keys( string $carrier ): array {
		$carrier_service = $this->carrier_service ? $this->carrier_service : new CarrierService( $this->client );

		return ( new CarrierOptionDefaults( $carrier_service ) )->handover_field_keys( $carrier );
	}

	/**
	 * Read the merchant's Speedy declared-value (insurance) toggle from the
	 * saved carrier defaults (`courier_account.settings.speedy_defaults`).
	 *
	 * Returns null when no Speedy defaults are available (no Speedy account,
	 * or the defaults endpoint failed) so the caller leaves the option unset
	 * and the backend keeps its default (insurance off).
	 *
	 * @since 1.7.0
	 *
	 * @param \WC_Order $order Order naming the selected account.
	 * @param string    $carrier Carrier slug (speedy, sameday).
	 * @param array     $overrides Submitted overrides including an explicit account selection.
	 * @return bool|null True/false when the merchant has defaults, null when unknown.
	 */
	private function get_declared_value_enabled_default( \WC_Order $order, string $carrier, array $overrides ) {
		try {
			$carrier_service = $this->carrier_service ? $this->carrier_service : new CarrierService( $this->client );
			$account_id      = isset( $overrides['carrier_account_id'] ) && '' !== (string) $overrides['carrier_account_id'] ? (string) $overrides['carrier_account_id'] : null;
			return ( new CarrierOptionDefaults( $carrier_service ) )->declared_value_enabled_for_order( $order, $carrier, $account_id );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- surfacing a defaults-fetch failure for admins; no WC context here.
			error_log( sprintf( 'ShipBG: Failed to load %s carrier defaults: %s', $carrier, $e->getMessage() ) );

			return null;
		}
	}

	/**
	 * Translated error for a negative parcel dimension.
	 *
	 * @param string $dim length, width or height.
	 * @return string
	 */
	private static function negative_dimension_error( string $dim ): string {
		switch ( $dim ) {
			case 'length':
				return __( 'Parcel length must be a number of 0 or more.', 'shipbg-for-woocommerce' );
			case 'width':
				return __( 'Parcel width must be a number of 0 or more.', 'shipbg-for-woocommerce' );
			default:
				return __( 'Parcel height must be a number of 0 or more.', 'shipbg-for-woocommerce' );
		}
	}
}
