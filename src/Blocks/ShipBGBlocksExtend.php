<?php
/**
 * ShipBGBlocksExtend file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Blocks;

use ShipBG\WooCommerce\Shipping\OrderMetaWriter;
use ShipBG\WooCommerce\Shipping\PickupRatePoint;
use ShipBG\WooCommerce\Shipping\SelectionSyncService;
use ShipBG\WooCommerce\Shipping\ServiceType;
use ShipBG\WooCommerce\Shipping\ShipBGMethodId;
use ShipBG\WooCommerce\Shipping\UnavailableRate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * ExtendSchema integration for ShipBG checkout data.
 */
class ShipBGBlocksExtend {

	public const NAMESPACE = 'shipbg';

	public const DELIVERY_TYPE_KEY = 'shipbg_delivery_type';

	public const PICKUP_POINT_KEY = 'shipbg_selected_pickup_point';

	/**
	 * Register Store API schema/update/order hooks.
	 */
	public function register(): void {
		if ( \function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			$this->register_endpoint_data(
				array(
					'endpoint'        => $this->cart_endpoint_identifier(),
					'namespace'       => self::NAMESPACE,
					'schema_callback' => array( $this, 'get_cart_schema' ),
					'data_callback'   => array( $this, 'get_cart_data' ),
					'schema_type'     => 'ARRAY_A',
				)
			);
		}

		if ( \function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			$this->register_update_callback(
				array(
					'namespace' => self::NAMESPACE,
					'callback'  => array( $this, 'handle_checkout_update' ),
				)
			);
		}

		$this->add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'update_order_from_request' ), 10, 2 );
		$this->add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'add_pickup_point_to_packages' ) );

		// Flag block-checkout context once per page request, at template_redirect:
		// the main query has run so get_queried_object() reliably resolves to the
		// rendered page, and the flag then persists through the cart preload (where
		// get_post()/has_block() are unstable inside the inner REST dispatch). Fires
		// only for front-end page renders — never for the classic checkout shortcode
		// (no checkout block) nor for Store API XHRs (those skip template_redirect
		// and are covered by is_store_api_request()).
		$this->add_action( 'template_redirect', array( $this, 'maybe_mark_block_render' ) );
		$this->add_action( 'template_redirect', array( $this, 'forget_stale_pickup_point_on_load' ), 11 );

		// The selection belongs to the cart: the checkout ended when it is emptied.
		$this->add_action( 'woocommerce_cart_emptied', array( SelectionSyncService::class, 'forget_selection' ) );
	}

	/**
	 * Drop a session pickup point that was picked for another address, on every full checkout page load.
	 *
	 * Never on Store API requests, so editing the address in the page keeps a
	 * deliberate pick. See {@see self::drop_point_picked_for_another_address()}.
	 */
	public function forget_stale_pickup_point_on_load(): void {
		if ( ! BlockCheckoutContext::is_block_checkout_page_load() ) {
			return;
		}

		if ( ! $this->drop_point_picked_for_another_address() ) {
			return;
		}

		// WooCommerce may have calculated the totals at wp_loaded, with the point
		// still in the packages: recalculate so the hydrated rate and total agree.
		$wc = $this->get_wc();
		if ( null !== $wc && isset( $wc->cart ) && \is_object( $wc->cart ) && \method_exists( $wc->cart, 'calculate_totals' ) ) {
			$wc->cart->calculate_totals();
		}
	}

	/**
	 * Clear the session pickup point when it has no destination stamp (an older plugin
	 * version) or was stamped with another city/postcode than the customer ships to now.
	 *
	 * @return bool Whether a point was cleared.
	 */
	public function drop_point_picked_for_another_address(): bool {
		$point = $this->get_session_value( self::PICKUP_POINT_KEY, null );
		if ( ! \is_array( $point ) ) {
			return false;
		}

		$stamp = $point['destination'] ?? null;
		if ( null !== $stamp && $stamp === $this->current_destination() ) {
			return false;
		}

		$this->set_session_value( self::PICKUP_POINT_KEY, null );

		return true;
	}

	/**
	 * Mark the request as block-checkout context when the rendered page contains
	 * the checkout block.
	 */
	public function maybe_mark_block_render(): void {
		if ( ! \function_exists( 'has_block' ) || ! \function_exists( 'get_queried_object' ) ) {
			return;
		}

		$queried = \get_queried_object();
		if ( null !== $queried && \has_block( 'woocommerce/checkout', $queried ) ) {
			BlockCheckoutContext::mark_block_render();
		}
	}

	/**
	 * Provide cart extension schema.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_cart_schema(): array {
		return array(
			'delivery_type'         => array(
				'description' => __( 'Selected delivery type.', 'shipbg-for-woocommerce' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'selected_pickup_point' => array(
				'description' => __( 'Selected pickup point.', 'shipbg-for-woocommerce' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'is_fallback'           => array(
				'description' => __( 'Whether shipping rates are in fallback mode.', 'shipbg-for-woocommerce' ),
				'type'        => 'boolean',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'unavailable_rates'     => array(
				'description' => __( 'Shipping rates the carrier refused for the current address, keyed by rate id, with the reason to show the customer.', 'shipbg-for-woocommerce' ),
				'type'        => 'object',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'pickup_rates'          => array(
				'description' => __( 'Pickup point each pickup shipping rate was quoted to, keyed by "<package id>:<rate id>". Fields the carrier did not provide are null.', 'shipbg-for-woocommerce' ),
				'type'        => 'object',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * Provide cart extension payload.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cart_data(): array {
		$stored      = $this->get_session_value( 'shipbg_delivery_options', array() );
		$is_fallback = \is_array( $stored ) && ! empty( $stored['is_fallback'] );
		$delivery    = $this->normalize_delivery_type(
			$this->get_session_value( self::DELIVERY_TYPE_KEY, 'address' )
		);

		return array(
			'delivery_type'         => $delivery,
			'selected_pickup_point' => $this->get_session_value( self::PICKUP_POINT_KEY, null ),
			'is_fallback'           => $is_fallback,
			'unavailable_rates'     => $this->unavailable_rates(),
			'pickup_rates'          => $this->pickup_rates(),
		);
	}

	/**
	 * Points of the pickup rates currently on offer, keyed `<package id>:<rate id>`.
	 *
	 * An empty map is a `stdClass` so the Store API serializes `{}`, not `[]`.
	 *
	 * @return array<string, array<string, mixed>>|\stdClass
	 */
	private function pickup_rates() {
		$wc = $this->get_wc();
		if ( null === $wc || ! \method_exists( $wc, 'shipping' ) ) {
			return new \stdClass();
		}

		$shipping = $wc->shipping();
		$points   = \is_object( $shipping ) && \method_exists( $shipping, 'get_packages' )
			? PickupRatePoint::for_packages( (array) $shipping->get_packages() )
			: array();

		return array() === $points ? new \stdClass() : $points;
	}

	/**
	 * Rates kept on screen after the carrier refused the address, ready to display.
	 *
	 * Keyed by WC rate id (no instance suffix) with the full customer notice.
	 * An empty map is a `stdClass` so the Store API serializes `{}`, not `[]`.
	 * See {@see \ShipBG\WooCommerce\Shipping\ShipBGShippingMethod::keep_rejected_home_options()}.
	 *
	 * @return array<string, string>|\stdClass
	 */
	private function unavailable_rates() {
		$flagged = $this->get_session_value( UnavailableRate::SESSION_KEY, array() );
		$notices = array();
		foreach ( \is_array( $flagged ) ? $flagged : array() as $rate_id => $reason ) {
			if ( \is_string( $reason ) && '' !== $reason ) {
				$notices[ (string) $rate_id ] = UnavailableRate::customer_notice( $reason );
			}
		}

		return array() === $notices ? new \stdClass() : $notices;
	}

	/**
	 * Handle checkout extension cart updates.
	 *
	 * @param  mixed $data  Posted extension data.
	 */
	public function handle_checkout_update( $data ): void {
		if ( ! \is_array( $data ) ) {
			return;
		}

		if ( isset( $data['payment_method'] ) && \is_string( $data['payment_method'] ) ) {
			$this->set_session_value( 'chosen_payment_method', $this->sanitize_text( $data['payment_method'] ) );
		}

		$delivery_type_changed = false;

		if ( isset( $data['delivery_type'] ) ) {
			$delivery_type = $this->normalize_delivery_type( $data['delivery_type'] );

			$selected_pickup_point = isset( $data['selected_pickup_point'] ) ? $this->sanitize_pickup_point( $data['selected_pickup_point'] ) : null;

			$this->set_session_value( self::DELIVERY_TYPE_KEY, $delivery_type );
			$this->set_session_value( self::PICKUP_POINT_KEY, $selected_pickup_point );

			$delivery_type_changed = true;
		}

		// Only bust the shipping cache explicitly for delivery-type changes
		// (pickup point selection). Payment-method changes rely on the
		// add_payment_method_to_packages filter which alters the package hash,
		// so WooCommerce recalculates automatically without a full cache flush.
		if ( $delivery_type_changed ) {
			$chosen = $this->get_session_value( 'chosen_shipping_methods', array() );

			$this->clear_shipping_cache();

			if ( \is_array( $chosen ) && ! empty( $chosen ) ) {
				$this->set_session_value( 'chosen_shipping_methods', $chosen );
			}
		}
	}

	/**
	 * Clear WooCommerce shipping rate package cache.
	 *
	 * WooCommerce caches shipping rates in session under shipping_for_package_X.
	 * When the pickup point changes the package hash doesn't change (pickup point
	 * isn't part of the WC package), so we must invalidate manually.
	 */
	private function clear_shipping_cache(): void {
		$wc = $this->get_wc();

		if ( null === $wc ) {
			return;
		}

		// Bust the global shipping transient version so WooCommerce
		// recomputes package hashes and discards all cached rates.
		if ( \class_exists( '\WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
		}

		// Clear in-memory shipping cache on the WC_Shipping singleton
		// so WooCommerce recalculates rates instead of returning stale results.
		if ( \method_exists( $wc, 'shipping' ) ) {
			$shipping = $wc->shipping();

			if ( \is_object( $shipping ) && \method_exists( $shipping, 'reset_shipping' ) ) {
				$shipping->reset_shipping();
			}
		}

		// Also clear session-level package cache.
		$this->set_session_value( 'shipping_for_package_0', null );
	}

	/**
	 * Normalize legacy/session delivery values to the Blocks UI values.
	 *
	 * Classic checkout historically stores "pickup"; carrier rate metadata can
	 * carry "office" / "locker" / "postbox". The block RadioControl only knows
	 * "address" and "pickup_point", so never expose raw legacy values.
	 *
	 * @param mixed $value Raw delivery type value.
	 */
	private function normalize_delivery_type( $value ): string {
		$value = \is_scalar( $value ) ? (string) $value : '';

		if ( 'pickup_point' === $value || ServiceType::is_pickup( $value ) ) {
			return 'pickup_point';
		}

		return 'address';
	}

	/**
	 * Persist ShipBG data from session to order meta.
	 *
	 * @param  mixed $order  Order object.
	 * @param  mixed $request  Store API request.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When fallback pickup is selected but office name is empty.
	 */
	public function update_order_from_request( $order, $request ): void {
		unset( $request );

		if ( ! \is_object( $order ) || ! \method_exists( $order, 'update_meta_data' ) ) {
			return;
		}

		// An order shipped with another method is not a ShipBG order: the ShipBG
		// pick still in the session belongs to a card the customer left.
		if ( ! ShipBGMethodId::order_ships_with_shipbg( $order ) ) {
			OrderMetaWriter::forget_on_foreign_order( $order );
			return;
		}

		// Block checkout when the customer chose a fallback (free-text) pickup
		// rate but left the office name blank.  The session delivery_type is the
		// canonical signal for "user wants pickup" — it is set in
		// handle_checkout_update() and read again below to derive service_type.
		$stored      = $this->get_session_value( 'shipbg_delivery_options', array() );
		$is_fallback = \is_array( $stored ) && ! empty( $stored['is_fallback'] );

		// A home rate kept on screen after the carrier refused the address is
		// orientation only — the customer must fix the address or pick another rate.
		$chosen             = $this->get_session_value( 'chosen_shipping_methods', array() );
		$unavailable_reason = UnavailableRate::reason_for_rate(
			$this->get_session_value( UnavailableRate::SESSION_KEY, array() ),
			\is_array( $chosen ) && isset( $chosen[0] ) ? (string) $chosen[0] : ''
		);
		if ( '' !== $unavailable_reason ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'shipbg_rate_unavailable',
				\esc_html(
					\sprintf(
						/* translators: %s: the carrier's reason followed by what the customer can do. */
						\__( 'Home delivery is not possible: %s', 'shipbg-for-woocommerce' ),
						UnavailableRate::customer_notice( $unavailable_reason )
					)
				),
				400
			);
		}

		$this->assert_chosen_pickup_rate_has_matching_point();

		if ( $is_fallback && 'pickup_point' === $this->get_session_value( self::DELIVERY_TYPE_KEY, 'address' ) ) {
			$point = $this->get_session_value( self::PICKUP_POINT_KEY, null );
			$name  = \is_array( $point ) && isset( $point['name'] ) ? \trim( (string) $point['name'] ) : '';
			if ( '' === $name ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
					'shipbg_pickup_point_required',
					\esc_html__( 'Please enter your preferred pickup office to continue.', 'shipbg-for-woocommerce' ),
					400
				);
			}
		}

		$delivery_type   = $this->get_session_value( self::DELIVERY_TYPE_KEY, 'address' );
		$pickup_point    = $this->point_of_chosen_rate( $this->get_session_value( self::PICKUP_POINT_KEY, null ) );
		$pickup_point_id = '';
		$pickup_carrier  = '';

		if ( \is_array( $pickup_point ) ) {
			// Prefer the carrier's NATIVE office id (carrier_point_id): the backend
			// resolves it to each carrier's wire office field for EVERY carrier
			// (sameday lockerLastMile, pigeon delivery_office_id, boxnow destination,
			// econt id->code). The universal pickup_points UUID is only resolved
			// server-side for Econt, so persisting the bare UUID left non-Econt
			// door-to-office shipments with no office (carrier 400s). Classic
			// checkout likewise persists the native carrier id.
			$native_id       = isset( $pickup_point['carrier_point_id'] ) ? (string) $pickup_point['carrier_point_id'] : '';
			$universal_id    = isset( $pickup_point['id'] ) ? (string) $pickup_point['id'] : '';
			$pickup_point_id = '' !== $native_id ? $native_id : $universal_id;
			$pickup_carrier  = isset( $pickup_point['carrier'] ) ? (string) $pickup_point['carrier'] : '';
		}

		$pickup_name = \is_array( $pickup_point ) && ! empty( $pickup_point['name'] ) ? (string) $pickup_point['name'] : '';

		// Capture whether the id was originally empty BEFORE the stale-carrier
		// guard runs.  A genuinely free-text fallback point has no id from the
		// start ($original_id_empty === true).  A stale/mismatched point has a
		// non-empty id that the guard will zero ($original_id_empty === false),
		// which must never be treated as a free-text fallback.
		$original_id_empty = ( '' === $pickup_point_id );

		// Guard against a stale pickup point from a different carrier. This
		// applies ONLY to the legacy composite id format (`carrier:type:pointid`),
		// where the carrier is encoded as the id prefix. The universal format is
		// a bare pickup_points UUID that carries no carrier prefix — the carrier
		// travels in its own field — so the prefix check would wrongly zero every
		// real UUID office (the block checkout always sends UUIDs). Skip the guard
		// when id is empty (free-text fallback point has no id).
		$is_legacy_composite       = ( \is_array( $pickup_point ) && isset( $pickup_point['id'] ) && false !== \strpos( (string) $pickup_point['id'], ':' ) );
		$legacy_composite_mismatch = (
			$is_legacy_composite
			&& '' !== $pickup_carrier
			&& 0 !== \strpos( (string) $pickup_point['id'], $pickup_carrier . ':' )
		);
		if (
			'' !== $pickup_point_id
			&& '' !== $pickup_carrier
			&& $legacy_composite_mismatch
		) {
			$pickup_point_id = '';
		}

		if ( '' !== $pickup_point_id ) {
			// (a) Real office: a universal pickup_points UUID, or a legacy
			// composite id whose carrier prefix matched.
			$order->update_meta_data( '_shipbg_pickup_point_id', $pickup_point_id );

			$pp_name = $pickup_name;
			if ( '' !== $pp_name && \is_array( $pickup_point ) && ! empty( $pickup_point['address'] ) ) {
				$pp_name .= ', ' . (string) $pickup_point['address'];
			}
			if ( '' !== $pp_name ) {
				$order->update_meta_data( '_shipbg_pickup_point_name', $pp_name );
			}
		} elseif ( $original_id_empty && '' !== $pickup_name ) {
			// (b) Free-text fallback: id was originally empty and a name was typed.
			$order->update_meta_data( '_shipbg_pickup_point_id', '' );
			$order->update_meta_data( '_shipbg_pickup_point_name', $pickup_name );
			$order->update_meta_data( '_shipbg_pickup_fallback', 'yes' );
			$order->update_meta_data( '_shipbg_fallback_office_request', $pickup_name );
		} else {
			// (c) Stale/mismatched id (guard zeroed it, $original_id_empty is false),
			// or no pickup point at all: write empty id/name, no fallback marker.
			$order->update_meta_data( '_shipbg_pickup_point_id', '' );
			$order->update_meta_data( '_shipbg_pickup_point_name', '' );
		}

		$this->store_rate_meta_on_order( $order );

		// Override service_type based on the user's actual delivery selection.
		// store_rate_meta_on_order() writes _shipbg_service_type from the WC
		// chosen-rate session metadata (cheapest rate for the method). When the
		// user switches between address and pickup, the WC chosen method may
		// not reflect their choice, causing a stale recipient side.
		//
		// The sender side is owned by the backend (derived from the merchant's
		// per-carrier send_from config and carried in the stored composite);
		// only the recipient side is corrected to the customer's live choice.
		$service_type = ServiceType::with_recipient(
			(string) $order->get_meta( '_shipbg_service_type' ),
			'pickup_point' === $delivery_type
		);
		$order->update_meta_data( '_shipbg_service_type', $service_type );
	}

	/**
	 * Refuse an order whose chosen pickup rate has no pickup point, or whose point is not the point the rate was quoted to.
	 *
	 * Applies to the live (non-fallback) Blocks pickup rates only: the merchant's
	 * outage fallback takes a free-text office, checked separately. The point
	 * that would be stored is the picker's session point when it was picked for
	 * the chosen rate, else the rate's own nearest point
	 * ({@see self::point_of_chosen_rate()}).
	 *
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the point is missing or does not fit the rate.
	 */
	private function assert_chosen_pickup_rate_has_matching_point(): void {
		$meta = $this->chosen_rate_meta();

		if (
			null === $meta
			|| 'block' !== ( $meta['_shipbg_mode'] ?? '' )
			|| 'yes' === (string) ( $meta[ \ShipBG\WooCommerce\Shipping\ShipBGShippingMethod::FALLBACK_RATE_META_KEY ] ?? '' )
		) {
			return;
		}

		$rate_type = (string) ( $meta['_shipbg_delivery_type'] ?? '' );
		if ( ! ServiceType::is_pickup( $rate_type ) ) {
			return;
		}

		$point = $this->point_of_chosen_rate( $this->get_session_value( self::PICKUP_POINT_KEY, null ) );
		if ( ! \is_array( $point ) || ( '' === ( $point['carrier_point_id'] ?? '' ) && '' === ( $point['id'] ?? '' ) ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'shipbg_pickup_point_required',
				\esc_html__( 'Please select a pickup point to continue.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		// The rate is quoted to its own point (the picked one replaces the
		// nearest in the quote): the point that is stored must be that point.
		$point_carrier = (string) ( $point['carrier'] ?? '' );
		$point_type    = (string) ( $point['type'] ?? '' );
		$stored_id     = '' !== (string) ( $point['carrier_point_id'] ?? '' ) ? (string) $point['carrier_point_id'] : (string) ( $point['id'] ?? '' );
		$quoted_id     = (string) ( $meta['_shipbg_pickup_point_id'] ?? '' );
		if (
			( '' !== $point_carrier && (string) ( $meta['carrier'] ?? '' ) !== $point_carrier )
			|| ( '' !== $point_type && $rate_type !== $point_type )
			|| '' === $quoted_id
			|| $stored_id !== $quoted_id
		) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'shipbg_pickup_point_carrier_mismatch',
				\esc_html__( 'Please select a pickup point to continue.', 'shipbg-for-woocommerce' ),
				400
			);
		}
	}

	/**
	 * Copy the chosen rate's carrier/service metadata from session to order meta.
	 *
	 * The `woocommerce_checkout_create_order_shipping_item` hook writes this to
	 * the shipping *item*. This helper duplicates the values at order level so
	 * readers that check `$order->get_meta('_shipbg_carrier')` find the data
	 * without needing to iterate shipping items.
	 *
	 * @param  \WC_Order|object $order  WC_Order instance.
	 */
	private function store_rate_meta_on_order( object $order ): void {
		/**
		 * Ensure static analysis treats $order as WC_Order.
		 *
		 * @var \WC_Order $order
		 */
		$meta = $this->chosen_rate_meta();

		if ( null === $meta ) {
			return;
		}

		$is_fallback_rate = 'yes' === (string) ( $meta[ \ShipBG\WooCommerce\Shipping\ShipBGShippingMethod::FALLBACK_RATE_META_KEY ] ?? '' );
		$order->update_meta_data( '_shipbg_carrier', $is_fallback_rate ? 'fallback' : (string) $meta['carrier'] );
		$order->update_meta_data( '_shipbg_service_type', (string) $meta['service_type'] );
		$order->update_meta_data( '_shipbg_service_code', (string) $meta['service_code'] );
		$order->update_meta_data( '_shipbg_carrier_account_id', (string) $meta['carrier_account_id'] );
		if ( isset( $meta['_shipbg_rate_amount'] ) && '' !== $meta['_shipbg_rate_amount'] ) {
			$order->update_meta_data( '_shipbg_rate_amount', (string) $meta['_shipbg_rate_amount'] );
		}
		if ( isset( $meta['_shipbg_rate_currency'] ) && '' !== $meta['_shipbg_rate_currency'] ) {
			$order->update_meta_data( '_shipbg_rate_currency', (string) $meta['_shipbg_rate_currency'] );
		}
		if ( isset( $meta['_shipbg_rate_snapshot'] ) && '' !== $meta['_shipbg_rate_snapshot'] ) {
			$order->update_meta_data( '_shipbg_rate_snapshot', (string) $meta['_shipbg_rate_snapshot'] );
		}
	}

	/**
	 * Id of the shipping rate the customer chose, without the `:N` instance suffix.
	 *
	 * @return string Empty when no rate is chosen.
	 */
	private function chosen_rate_id(): string {
		$chosen = $this->get_session_value( 'chosen_shipping_methods', array() );
		$chosen = \is_array( $chosen ) ? $chosen : array();

		return isset( $chosen[0] ) ? (string) \preg_replace( '/:\d+$/', '', (string) $chosen[0] ) : '';
	}

	/**
	 * Meta of the shipping rate the customer chose, from the session rate map.
	 *
	 * @return array<string, mixed>|null
	 */
	private function chosen_rate_meta(): ?array {
		$rate_id = $this->chosen_rate_id();

		if ( '' === $rate_id ) {
			return null;
		}

		$all_meta = $this->get_session_value( 'shipbg_shipping_rate_meta', array() );

		foreach ( \is_array( $all_meta ) ? $all_meta : array() as $package_meta ) {
			if ( isset( $package_meta[ $rate_id ] ) && \is_array( $package_meta[ $rate_id ] ) ) {
				return $package_meta[ $rate_id ];
			}
		}

		return null;
	}

	/**
	 * The pickup point to store on a Blocks order: the one that belongs to the chosen rate.
	 *
	 * The picker's session point wins when it was picked for the chosen rate
	 * itself: the rate id names the carrier, the delivery type and the service,
	 * so a point picked for another service of the same carrier does not count.
	 * Otherwise (a native radio click sends no point) the rate's own point is
	 * used, and an address rate has none.
	 *
	 * @param  mixed $session_point  Session point set by the picker, or null.
	 * @return array<string, string>|null
	 */
	private function point_of_chosen_rate( $session_point ): ?array {
		$meta = $this->chosen_rate_meta();

		if (
			null === $meta
			|| 'block' !== ( $meta['_shipbg_mode'] ?? '' )
			|| 'yes' === (string) ( $meta[ \ShipBG\WooCommerce\Shipping\ShipBGShippingMethod::FALLBACK_RATE_META_KEY ] ?? '' )
		) {
			return \is_array( $session_point ) ? $session_point : null;
		}

		$rate_carrier = (string) ( $meta['carrier'] ?? '' );
		if ( ! ServiceType::is_pickup( (string) ( $meta['_shipbg_delivery_type'] ?? '' ) ) ) {
			return null;
		}

		if ( \is_array( $session_point ) && '' !== ( $session_point['rate_id'] ?? '' ) && $session_point['rate_id'] === $this->chosen_rate_id() ) {
			return $session_point;
		}

		$rate_point_id = (string) ( $meta['_shipbg_pickup_point_id'] ?? '' );
		if ( '' === $rate_point_id ) {
			return null;
		}

		return array(
			'id'               => '',
			'carrier_point_id' => $rate_point_id,
			'name'             => (string) ( $meta['_shipbg_pickup_point_name'] ?? '' ),
			'carrier'          => $rate_carrier,
		);
	}

	/**
	 * Sanitize selected pickup point payload.
	 *
	 * @param  mixed $pickup_point  Pickup point payload.
	 * @return array<string, string>|null
	 */
	private function sanitize_pickup_point( $pickup_point ): ?array {
		if ( ! \is_array( $pickup_point ) ) {
			return null;
		}

		$id   = isset( $pickup_point['id'] ) ? $this->sanitize_text( (string) $pickup_point['id'] ) : '';
		$name = isset( $pickup_point['name'] ) ? $this->sanitize_text( (string) $pickup_point['name'] ) : '';

		if ( '' === $id && '' === $name ) {
			return null;
		}

		return array(
			'id'               => $id,
			'carrier_point_id' => isset( $pickup_point['carrier_point_id'] ) ? $this->sanitize_text( (string) $pickup_point['carrier_point_id'] ) : '',
			'name'             => $name,
			'carrier'          => isset( $pickup_point['carrier'] ) ? $this->sanitize_text( (string) $pickup_point['carrier'] ) : '',
			'type'             => isset( $pickup_point['type'] ) ? $this->sanitize_text( (string) $pickup_point['type'] ) : '',
			'rate_id'          => isset( $pickup_point['rate_id'] ) ? $this->sanitize_text( (string) $pickup_point['rate_id'] ) : '',
			'destination'      => $this->current_destination(),
		);
	}

	/**
	 * `city|postcode` the customer ships to now (trimmed, lower case); empty without a city.
	 *
	 * Stamped on a picked point so a later checkout load can tell the point was picked for another address.
	 */
	private function current_destination(): string {
		$wc       = $this->get_wc();
		$customer = null !== $wc && isset( $wc->customer ) ? $wc->customer : null;
		if ( ! \is_object( $customer ) || ! \method_exists( $customer, 'get_shipping_city' ) || ! \method_exists( $customer, 'get_shipping_postcode' ) ) {
			return '';
		}

		$normalize = static function ( $value ): string {
			return \mb_strtolower( \trim( (string) \preg_replace( '/[\s\x{00A0}]+/u', ' ', \wp_strip_all_tags( (string) $value ) ) ) );
		};
		$city      = $normalize( $customer->get_shipping_city() );

		return '' === $city ? '' : $city . '|' . $normalize( $customer->get_shipping_postcode() );
	}

	/**
	 * Resolve cart endpoint identifier.
	 */
	private function cart_endpoint_identifier(): string {
		$cart_schema_class = '\\Automattic\\WooCommerce\\StoreApi\\Schemas\\V1\\CartSchema';

		if ( \class_exists( $cart_schema_class ) && \defined( $cart_schema_class . '::IDENTIFIER' ) ) {
			return (string) \constant( $cart_schema_class . '::IDENTIFIER' );
		}

		return 'cart';
	}

	/**
	 * Proxy register endpoint data helper.
	 *
	 * @param  array<string, mixed> $args  Registration payload.
	 */
	private function register_endpoint_data( array $args ): void {
		if ( \function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			\woocommerce_store_api_register_endpoint_data( $args );
		}
	}

	/**
	 * Proxy register update callback helper.
	 *
	 * @param  array<string, mixed> $args  Registration payload.
	 */
	private function register_update_callback( array $args ): void {
		if ( \function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			\woocommerce_store_api_register_update_callback( $args );
		}
	}

	/**
	 * Proxy add_action helper.
	 *
	 * @param  string   $hook  Hook name.
	 * @param  callable $callback  Hook callback.
	 * @param  int      $priority  Hook priority.
	 * @param  int      $accepted_args  Accepted argument count.
	 */
	private function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		if ( \function_exists( 'add_action' ) ) {
			\call_user_func( 'add_action', $hook, $callback, $priority, $accepted_args );
		}
	}

	/**
	 * Proxy add_filter helper.
	 *
	 * @param  string   $hook  Hook name.
	 * @param  callable $callback  Hook callback.
	 * @param  int      $priority  Hook priority.
	 * @param  int      $accepted_args  Accepted argument count.
	 */
	private function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		if ( \function_exists( 'add_filter' ) ) {
			\call_user_func( 'add_filter', $hook, $callback, $priority, $accepted_args );
		}
	}

	/**
	 * Include selected pickup point in shipping packages.
	 *
	 * This makes the WC package hash change when the pickup point changes,
	 * so cached shipping rates are automatically invalidated.
	 *
	 * @param  array<int, array<string, mixed>> $packages  Shipping packages.
	 * @return array<int, array<string, mixed>>
	 */
	public function add_pickup_point_to_packages( array $packages ): array {
		$pickup_point = $this->get_session_value( self::PICKUP_POINT_KEY, null );
		$pickup_id    = '';

		if ( \is_array( $pickup_point ) && isset( $pickup_point['id'] ) ) {
			$pickup_id = (string) $pickup_point['id'];
		}

		// Surface discriminator: WooCommerce caches shipping rates by a hash of
		// the package, and classic + block checkout otherwise produce an
		// identical hash (same cart, same destination). Whichever surface
		// computes rates first then leaks its shape to the other from the shared
		// cache — block checkout would show the classic binary
		// to_address/pickup_point rates instead of the per-carrier set (until a
		// refresh recomputed in block context). Tagging the package with the
		// surface keeps block-context rates in their own cache entry.
		$surface = BlockCheckoutContext::is_block_request() ? 'block' : 'classic';

		foreach ( $packages as &$package ) {
			$package['shipbg_pickup_point'] = $pickup_id;
			$package['shipbg_surface']      = $surface;
		}

		return $packages;
	}

	/**
	 * Sanitize plain text value.
	 *
	 * @param  string $value  Raw value.
	 */
	private function sanitize_text( string $value ): string {
		if ( \function_exists( 'sanitize_text_field' ) ) {
			return (string) \call_user_func( 'sanitize_text_field', $value );
		}

		return $value;
	}

	/**
	 * Save data in WooCommerce session.
	 *
	 * @param  string $key  Session key.
	 * @param  mixed  $value  Session value.
	 */
	private function set_session_value( string $key, $value ): void {
		$wc = $this->get_wc();

		if ( null === $wc || ! isset( $wc->session ) ) {
			return;
		}

		$wc->session->set( $key, $value );
	}

	/**
	 * Read value from WooCommerce session.
	 *
	 * @param  string $key  Session key.
	 * @param  mixed  $default_value  Fallback value.
	 * @return mixed
	 */
	private function get_session_value( string $key, $default_value ) {
		$wc = $this->get_wc();

		if ( null === $wc || ! isset( $wc->session ) ) {
			return $default_value;
		}

		return $wc->session->get( $key, $default_value );
	}

	/**
	 * Get WooCommerce singleton safely.
	 *
	 * @return object|null
	 */
	private function get_wc() {
		if ( \function_exists( 'WC' ) ) {
			$wc = \WC();

			return \is_object( $wc ) ? $wc : null;
		}

		return null;
	}
}
