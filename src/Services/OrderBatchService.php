<?php
/**
 * Order batches: selected WooCommerce orders processed as one ShipBG batch.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Services;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Internal\OrderBatchActivity;

defined( 'ABSPATH' ) || exit;

/**
 * Platform glue for ShipBG order batches.
 *
 * The plugin only reads orders, builds each shipment body with the same
 * order mapping the metabox uses, and hands the batch to ShipBG. Creating,
 * labelling, retry rules and print documents all live in the backend; the
 * plugin projects the stored results back onto the orders when the batch is
 * opened.
 *
 * @since 1.9.0
 */
class OrderBatchService {

	/**
	 * Order meta: the batch the order was last sent in.
	 */
	public const META_BATCH_ID = '_shipbg_batch_id';

	public const META_PROBLEM_MESSAGE   = '_shipbg_batch_reason';
	public const META_PROBLEM_CODE      = '_shipbg_batch_reason_code';
	public const META_PROBLEM_RETRYABLE = '_shipbg_batch_retryable';

	/**
	 * Order meta: batch, item status and reason of the last announced batch failure.
	 */
	private const META_FAILURE_ANNOUNCED = '_shipbg_batch_failure_announced';

	/**
	 * ShipBG API client.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Shipment service that turns an order and its request into the body.
	 *
	 * @var ShipmentService
	 */
	private $shipments;

	/**
	 * The request every create surface shares (metabox, orders-list row, batch).
	 *
	 * @var OrderShipmentService
	 */
	private $order_shipments;

	/**
	 * Constructor.
	 *
	 * @param Client               $client          ShipBG API client.
	 * @param ShipmentService      $shipments       Shipment service.
	 * @param OrderShipmentService $order_shipments Shared shipment request builder.
	 */
	public function __construct( Client $client, ShipmentService $shipments, OrderShipmentService $order_shipments ) {
		$this->client          = $client;
		$this->shipments       = $shipments;
		$this->order_shipments = $order_shipments;
	}

	/**
	 * Start a batch for the selected orders that have no ShipBG shipment yet.
	 *
	 * @param array<int, int|string> $order_ids Selected order IDs.
	 *
	 * @return array<string, mixed> The batch as ShipBG stored it.
	 *
	 * @throws \InvalidArgumentException When none of the selected orders can be sent; ShipBG rejections surface as ApiException.
	 */
	public function start( array $order_ids ): array {
		$items = array();

		foreach ( $this->unique_ids( $order_ids ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			$items[] = $this->item( $order, null );
		}

		if ( empty( $items ) ) {
			throw new \InvalidArgumentException( esc_html__( 'None of the selected orders can be sent: they already have a ShipBG shipment.', 'shipbg-for-woocommerce' ) );
		}

		$batch = $this->data( $this->client->post( '/order-batches', array( 'items' => $items ), array( 'idempotent' => true ) ) );
		$this->mark_orders( $batch, $items );
		$this->sync_orders( $batch );
		OrderBatchActivity::remember( $batch );

		return $batch;
	}

	/**
	 * Send orders of a batch again, rebuilt from their current data.
	 *
	 * @param string                 $batch_id  Batch UUID.
	 * @param array<int, int|string> $order_ids Order IDs to send again.
	 *
	 * @return array<string, mixed> The batch as ShipBG stored it.
	 *
	 * @throws \InvalidArgumentException When no listed order exists; ShipBG refusals surface as ApiException.
	 */
	public function retry( string $batch_id, array $order_ids ): array {
		$items = array();

		foreach ( $this->unique_ids( $order_ids ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				$items[] = $this->item( $order, $batch_id );
			}
		}

		if ( empty( $items ) ) {
			throw new \InvalidArgumentException( esc_html__( 'None of the orders to send again exist any more.', 'shipbg-for-woocommerce' ) );
		}

		$batch = $this->data( $this->client->post( '/order-batches/' . rawurlencode( $batch_id ) . ':retry', array( 'items' => $items ), array( 'idempotent' => true ) ) );
		$this->mark_orders( $batch, $items );
		$this->sync_orders( $batch );
		OrderBatchActivity::remember( $batch );

		return $batch;
	}

	/**
	 * Read one batch and project its stored results onto the orders.
	 *
	 * @param string $batch_id Batch UUID.
	 *
	 * @return array<string, mixed> The batch with every order.
	 *
	 * @throws ApiException When ShipBG cannot return the batch.
	 */
	public function get( string $batch_id ): array {
		$batch = $this->fetch( $batch_id );
		$this->sync_orders( $batch );
		OrderBatchActivity::remember( $batch );

		return $batch;
	}

	/**
	 * One batch as ShipBG stored it, without touching any order.
	 *
	 * @param string $batch_id Batch UUID.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws ApiException When ShipBG cannot return the batch.
	 */
	private function fetch( string $batch_id ): array {
		return $this->data( $this->client->get( '/order-batches/' . rawurlencode( $batch_id ) ) );
	}

	/**
	 * The store's most recent batches.
	 *
	 * @param int $limit How many batches to return (1–100).
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws ApiException When ShipBG cannot list the batches.
	 */
	public function recent( int $limit ): array {
		$batches = $this->data( $this->client->get( '/order-batches', array( 'limit' => $limit ) ) );

		return array_values( $batches );
	}

	/**
	 * Fetch a batch document (a label pack or its packing list) from ShipBG.
	 *
	 * @param string $batch_id Batch UUID.
	 * @param string $document Route-validated document: `labels/{pack}` or `packing-list`.
	 *
	 * @return array<string, mixed>|\WP_Error Raw WP HTTP response.
	 */
	public function fetch_document( string $batch_id, string $document ) {
		return $this->client->raw_get(
			$this->client->get_download_url(
				'/order-batches/' . rawurlencode( $batch_id ) . '/documents/' . $document
			)
		);
	}

	/**
	 * Why the metabox must not create a shipment for this order now, if it
	 * must not.
	 *
	 * Batch results reach an order when its batch or the order is opened. An
	 * order still queued or processing in its batch, or one whose batch
	 * shipment is not linked yet, would otherwise get a second shipment from
	 * the metabox. Orders outside any batch cost no request.
	 *
	 * @param \WC_Order $order The order about to be created from the metabox.
	 *
	 * @return string|null The reason to refuse, or null to go ahead.
	 */
	public function create_blocker( \WC_Order $order ): ?string {
		$batch_id = (string) $order->get_meta( self::META_BATCH_ID );
		if ( '' === $batch_id || '' !== (string) $order->get_meta( ShipmentService::META_SHIPMENT_ID ) ) {
			return null;
		}

		try {
			$batch = $this->fetch( $batch_id );
		} catch ( ApiException $exception ) {
			if ( $this->forget_missing_batch( $order, $exception ) ) {
				return null;
			}

			return sprintf(
				/* translators: 1: batch number, 2: error message. */
				__( 'This order was sent in ShipBG batch %1$s, and ShipBG could not confirm its result: %2$s', 'shipbg-for-woocommerce' ),
				self::batch_number( $batch_id ),
				$exception->getMessage()
			);
		}

		$this->sync_orders( $batch, $order->get_id() );
		$order->read_meta_data( true );
		if ( '' !== (string) $order->get_meta( ShipmentService::META_SHIPMENT_ID ) ) {
			return sprintf(
				/* translators: %s: batch number. */
				__( 'This order already has a shipment from ShipBG batch %s. Reload the order to see it.', 'shipbg-for-woocommerce' ),
				self::batch_number( $batch_id )
			);
		}

		foreach ( isset( $batch['items'] ) && is_array( $batch['items'] ) ? $batch['items'] : array() as $item ) {
			if ( ! is_array( $item ) || (string) ( $item['external_order_id'] ?? '' ) !== (string) $order->get_id() ) {
				continue;
			}

			if ( ! empty( $item['in_progress'] ) ) {
				return sprintf(
					/* translators: %s: batch number. */
					__( 'This order is being processed in ShipBG batch %s. Wait for the batch to finish.', 'shipbg-for-woocommerce' ),
					self::batch_number( $batch_id )
				);
			}
		}

		return null;
	}

	/**
	 * Bring an opened order up to date with its batch, so the metabox shows
	 * the batch shipment instead of offering to create one.
	 *
	 * @param \WC_Order $order The order being opened.
	 *
	 * @return void
	 */
	public function sync_opened_order( \WC_Order $order ): void {
		$batch_id = (string) $order->get_meta( self::META_BATCH_ID );
		if ( '' === $batch_id || '' !== (string) $order->get_meta( ShipmentService::META_SHIPMENT_ID ) ) {
			return;
		}

		try {
			$batch = $this->fetch( $batch_id );
		} catch ( ApiException $exception ) {
			// The metabox still renders; creating from it re-checks the batch
			// and refuses while its result cannot be confirmed.
			$this->forget_missing_batch( $order, $exception );
			return;
		}

		// Only the opened order: a metabox render never writes other orders.
		$this->sync_orders( $batch, $order->get_id() );

		$order->read_meta_data( true );
	}

	/**
	 * Remember on each sent order which batch it went in.
	 *
	 * @param array<string, mixed>             $batch Batch payload from ShipBG.
	 * @param array<int, array<string, mixed>> $items Items that were sent.
	 *
	 * @return void
	 */
	private function mark_orders( array $batch, array $items ): void {
		if ( empty( $batch['id'] ) ) {
			return;
		}

		foreach ( $items as $item ) {
			$order = wc_get_order( absint( $item['external_order_id'] ?? 0 ) );
			// An order already linked to its shipment (a retry that only
			// relabels it) has nothing left to take from the batch.
			if ( $order instanceof \WC_Order && '' === (string) $order->get_meta( ShipmentService::META_SHIPMENT_ID ) ) {
				$order->update_meta_data( self::META_BATCH_ID, (string) $batch['id'] );
				$order->delete_meta_data( self::META_FAILURE_ANNOUNCED );
				$order->save();
			}
		}
	}

	/**
	 * What to tell the merchant about a problem order, translated now.
	 * The one place the activity corner and the order metabox read from.
	 *
	 * @return array{checkOrder: string, tryAgain: string, unknownOutcome: string}
	 */
	public static function instructions(): array {
		return array(
			'checkOrder'     => __( 'Check the order details before creating the shipment.', 'shipbg-for-woocommerce' ),
			'tryAgain'       => __( 'The shipment could not be completed. Try again.', 'shipbg-for-woocommerce' ),
			'unknownOutcome' => __( 'Check whether the carrier already has a shipment before trying again.', 'shipbg-for-woocommerce' ),
		);
	}

	/**
	 * The text a problem order shows: the carrier's message when it gave one,
	 * otherwise the corner's instruction for the stored reason code.
	 *
	 * @param \WC_Order $order The order.
	 *
	 * @return string Empty when the order has no stored problem.
	 */
	public static function problem_text( \WC_Order $order ): string {
		$message = (string) $order->get_meta( self::META_PROBLEM_MESSAGE );
		if ( '' !== $message ) {
			return $message;
		}
		$code = (string) $order->get_meta( self::META_PROBLEM_CODE );
		if ( '' === $code ) {
			return '';
		}
		$text = self::instructions();
		if ( 'create_outcome_unknown' === $code ) {
			return $text['unknownOutcome'];
		}
		return '1' === (string) $order->get_meta( self::META_PROBLEM_RETRYABLE ) ? $text['tryAgain'] : $text['checkOrder'];
	}

	/**
	 * Forget the stored problem facts.
	 *
	 * @param \WC_Order $order The order.
	 *
	 * @return void
	 */
	private static function clear_problem( \WC_Order $order ): void {
		$order->delete_meta_data( self::META_PROBLEM_MESSAGE );
		$order->delete_meta_data( self::META_PROBLEM_CODE );
		$order->delete_meta_data( self::META_PROBLEM_RETRYABLE );
	}

	/**
	 * Link each order to the shipment ShipBG stored for it, once.
	 *
	 * Runs when a batch or one of its orders is opened (there is no background
	 * write-back). An order is linked only when its result for this attempt is
	 * final and it has no shipment yet; from then on the shipment's webhooks
	 * keep it current, as for a metabox shipment. A shipment cancelled since
	 * the batch ran is never linked. A live shipment is linked whatever the
	 * order's batch result: one whose label failed must reach the metabox, or
	 * the merchant would create a second.
	 *
	 * A ready label is announced exactly as a metabox create announces it, so
	 * the customer gets the tracking email.
	 *
	 * An order whose result is final with nothing to link forgets its batch,
	 * so opening it later costs no request.
	 *
	 * @param array<string, mixed> $batch    Batch payload from ShipBG.
	 * @param int|null             $order_id Sync only this order, or every order of the batch.
	 *
	 * @return void
	 */
	public function sync_orders( array $batch, ?int $order_id = null ): void {
		$items  = isset( $batch['items'] ) && is_array( $batch['items'] ) ? $batch['items'] : array();
		$labels = null;

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ( null !== $order_id && (string) ( $item['external_order_id'] ?? '' ) !== (string) $order_id ) ) {
				continue;
			}

			// Only an order still waiting on this batch: once linked (or found
			// to have nothing to link) it forgets the batch, so a shipment the
			// merchant cancels later is never read back from it.
			$order = wc_get_order( absint( $item['external_order_id'] ?? 0 ) );
			if (
				! $order instanceof \WC_Order
				|| '' !== (string) $order->get_meta( ShipmentService::META_SHIPMENT_ID )
				|| (string) $order->get_meta( self::META_BATCH_ID ) !== (string) ( $batch['id'] ?? '' )
			) {
				continue;
			}

			// ShipBG says whether the order's shipment is final and still stands.
			if ( empty( $item['linkable'] ) ) {
				if ( in_array( $item['status'], array( 'needs_fix', 'failed' ), true ) ) {
					// Language-independent facts only; the metabox translates when it renders.
					$reason  = isset( $item['reason'] ) && is_array( $item['reason'] ) ? $item['reason'] : array();
					$message = isset( $reason['message'] ) && is_scalar( $reason['message'] ) ? (string) $reason['message'] : '';
					$code    = isset( $reason['code'] ) && is_string( $reason['code'] ) ? $reason['code'] : '';
					if ( '' !== $message ) {
						$facts = array( self::META_PROBLEM_MESSAGE => $message );
					} elseif ( '' !== $code ) {
						$facts = array(
							self::META_PROBLEM_CODE      => $code,
							self::META_PROBLEM_RETRYABLE => empty( $item['retryable'] ) ? '0' : '1',
						);
					} else {
						$facts = array();
					}

					// Poll after poll says the same thing: write only a change.
					$changed = false;
					foreach ( array( self::META_PROBLEM_MESSAGE, self::META_PROBLEM_CODE, self::META_PROBLEM_RETRYABLE ) as $key ) {
						$stored = (string) $order->get_meta( $key );
						if ( isset( $facts[ $key ] ) && $stored !== $facts[ $key ] ) {
							$order->update_meta_data( $key, $facts[ $key ] );
							$changed = true;
						} elseif ( ! isset( $facts[ $key ] ) && '' !== $stored ) {
							$order->delete_meta_data( $key );
							$changed = true;
						}
					}

					// Announce each distinct failure to extensions once, not on every poll.
					$failure_key    = md5( (string) ( $batch['id'] ?? '' ) . '|' . (string) $item['status'] . '|' . $code . '|' . $message );
					$is_new_failure = (string) $order->get_meta( self::META_FAILURE_ANNOUNCED ) !== $failure_key;
					if ( $is_new_failure ) {
						$order->update_meta_data( self::META_FAILURE_ANNOUNCED, $failure_key );
						$changed = true;
					}

					if ( $changed ) {
						$order->save();
					}

					if ( $is_new_failure ) {
						OrderShipmentHooks::announce_failed(
							$order->get_id(),
							new \RuntimeException( $message ),
							array(
								'source'      => 'batch',
								'batch_id'    => (string) ( $batch['id'] ?? '' ),
								'item_status' => (string) $item['status'],
								'reason_code' => $code,
							)
						);
					}
				} elseif ( empty( $item['in_progress'] ) ) {
					$order->delete_meta_data( self::META_BATCH_ID );
					self::clear_problem( $order );
					$order->delete_meta_data( self::META_FAILURE_ANNOUNCED );
					$order->save();
				}

				continue;
			}

			$shipment    = $item['shipment'];
			$shipment_id = (string) $shipment['id'];
			$tracking    = empty( $shipment['tracking_code'] ) ? '' : sanitize_text_field( (string) $shipment['tracking_code'] );

			$order->update_meta_data( ShipmentService::META_SHIPMENT_ID, $shipment_id );
			$order->delete_meta_data( self::META_BATCH_ID );
			self::clear_problem( $order );
			$order->delete_meta_data( self::META_FAILURE_ANNOUNCED );
			$order->update_meta_data( ShipmentService::META_CARRIER, sanitize_key( (string) $shipment['carrier'] ) );
			if ( '' !== $tracking ) {
				$order->update_meta_data( '_shipbg_tracking_code', $tracking );
			}
			if ( ! empty( $shipment['carrier_shipment_id'] ) ) {
				$order->update_meta_data( '_shipbg_carrier_shipment_id', sanitize_text_field( (string) $shipment['carrier_shipment_id'] ) );
			}
			ShipmentService::project_lifecycle_meta( $order, $shipment );

			// The same history line a metabox create leaves.
			$order->add_order_note(
				sprintf(
					/* translators: 1: batch number, 2: carrier slug, 3: carrier tracking code. */
					__( 'ShipBG: Shipment created in batch %1$s — %2$s, tracking %3$s.', 'shipbg-for-woocommerce' ),
					self::batch_number( isset( $batch['id'] ) ? (string) $batch['id'] : '' ),
					CarrierService::display_name( sanitize_key( (string) $shipment['carrier'] ) ),
					'' !== $tracking ? $tracking : '—'
				)
			);

			$order->save();

			// The batch item as ShipBG stored it (not the request body that was
			// sent) plus batch_id, so shipbg_shipment_created listeners can tell
			// batch items apart. The batch note above is the only created note for
			// batch orders: OrderIntegration skips items that carry batch_id.
			$this->shipments->announce_created( $shipment, array_merge( $item, array( 'batch_id' => (string) ( $batch['id'] ?? '' ) ) ), $order );

			if ( ! empty( $shipment['label_ready'] ) ) {
				$labels = $labels ?? new LabelService( $this->client );
				$labels->announce_generated( $shipment, $order, $shipment_id );
			}
		}
	}

	/**
	 * Forget the order's batch when ShipBG says it does not exist (for this
	 * store), so the order is never refused on a batch nobody can open.
	 *
	 * @param \WC_Order    $order     The order that names the batch.
	 * @param ApiException $exception What ShipBG answered.
	 *
	 * @return bool Whether the batch was forgotten.
	 */
	private function forget_missing_batch( \WC_Order $order, ApiException $exception ): bool {
		if ( 404 !== $exception->get_status_code() ) {
			return false;
		}

		$order->delete_meta_data( self::META_BATCH_ID );
		$order->save();

		return true;
	}

	/**
	 * The short number merchants tell batches apart by, as the batch screen
	 * shows it: the random tail of the UUIDv7 (its head is the creation time).
	 *
	 * @param string $batch_id Batch UUID.
	 *
	 * @return string
	 */
	public static function batch_number( string $batch_id ): string {
		return strtoupper( substr( $batch_id, -8 ) );
	}

	/**
	 * One order as ShipBG expects it in a batch: its shipment body, or the
	 * reason the body could not be built.
	 *
	 * @param \WC_Order   $order    Order to send.
	 * @param string|null $batch_id Batch being retried, null for a new batch.
	 *
	 * @return array<string, mixed>
	 */
	private function item( \WC_Order $order, ?string $batch_id ): array {
		$item = array(
			'external_order_id' => (string) $order->get_id(),
			'order_ref'         => (string) $order->get_order_number(),
		);
		if ( '' !== (string) $order->get_meta( ShipmentService::META_SHIPMENT_ID ) ) {
			$item['already_shipped'] = true;
			return $item;
		}

		try {
			$payload = $this->payload_for( $order, $batch_id );
		} catch ( \InvalidArgumentException $exception ) {
			$payload = $exception->getMessage();
		}

		if ( is_string( $payload ) ) {
			$item['preparation_error'] = array(
				'code'    => 'order_data_incomplete',
				'message' => $payload,
			);
		} else {
			$item['shipment'] = $payload;
		}

		return $item;
	}

	/**
	 * The body the metabox would send for this order, or why it would refuse.
	 *
	 * A ShipBG error while resolving the request is not the order's fault and
	 * is left to the caller, so it never turns into an order "needing a fix".
	 *
	 * @param \WC_Order   $order    Order to send.
	 * @param string|null $batch_id Batch being retried, null for a new batch.
	 *
	 * @return array<string, mixed>|string The body, or the refusal reason.
	 *
	 * @throws ApiException              When ShipBG cannot resolve the request; order data problems throw \InvalidArgumentException.
	 */
	private function payload_for( \WC_Order $order, ?string $batch_id ) {
		$context = array( 'source' => 'batch' );
		if ( null !== $batch_id ) {
			$context['batch_id'] = $batch_id;
		}

		$veto = OrderShipmentHooks::preflight( $order, $context );
		if ( null !== $veto ) {
			return $veto->get_error_message();
		}

		try {
			$prepared = $this->order_shipments->prepare_shipment( $order, array() );
		} catch ( ApiException $exception ) {
			// Carrier settings that could not be loaded refuse this order only and the batch goes on; any other
			// ShipBG failure still stops the batch.
			if ( CarrierService::MANIFEST_UNAVAILABLE === $exception->get_type() ) {
				return $exception->getMessage();
			}

			throw $exception;
		}
		if ( empty( $prepared['success'] ) ) {
			return isset( $prepared['error'] ) ? (string) $prepared['error'] : '';
		}

		try {
			return $this->shipments->build_order_payload( $order, array( 'creation_source' => 'bulk' ), $prepared['overrides'] );
		} catch ( ApiException $exception ) {
			// Raised before any request, for this order's carrier (not yet
			// available): the order's problem, not ShipBG's.
			return $exception->getMessage();
		}
	}

	/**
	 * Require the decoded body ShipBG returned (Client already unwrapped `data`).
	 *
	 * @param mixed $response Decoded response.
	 *
	 * @return array<mixed>
	 *
	 * @throws ApiException When the response carries no body.
	 */
	private function data( $response ): array {
		if ( ! is_array( $response ) ) {
			throw new ApiException( esc_html__( 'ShipBG returned an order batch response without data.', 'shipbg-for-woocommerce' ), 502 );
		}

		return $response;
	}

	/**
	 * Positive, de-duplicated order IDs in their original order.
	 *
	 * @param array<int, int|string> $order_ids Raw IDs.
	 *
	 * @return array<int, int>
	 */
	private function unique_ids( array $order_ids ): array {
		return array_values( array_unique( array_filter( array_map( 'absint', $order_ids ) ) ) );
	}
}
