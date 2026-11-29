<?php
/**
 * OrderMetaBox file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\Exceptions\ConnectionException;
use ShipBG\WooCommerce\API\Exceptions\RateLimitException;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierOptionDefaults;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\IntegrationFeatures;
use ShipBG\WooCommerce\Services\Money;
use ShipBG\WooCommerce\Services\OrderShipmentService;
use ShipBG\WooCommerce\Services\ParcelCalculator;
use ShipBG\WooCommerce\Services\RateSnapshot;
use ShipBG\WooCommerce\Shipping\CODHandler;
use ShipBG\WooCommerce\Shipping\ServiceSelectionContract;
use ShipBG\WooCommerce\Shipping\ShipBGMethodId;
use ShipBG\WooCommerce\Internal\TrackingDateFormatter;
use ShipBG\WooCommerce\Services\RateService;
use ShipBG\WooCommerce\Services\ShipmentService;
use ShipBG\WooCommerce\Services\TrackingService;
use ShipBG\WooCommerce\Services\ReturnService;

/**
 * Order Meta Box class.
 *
 * Renders a context-aware 'ShipBG Shipping' meta box on WooCommerce
 * order edit pages with four possible states:
 * - No shipment: create form with pre-filled order data.
 * - Draft shipment: shipment details and generate label button.
 * - Label generated: tracking code, label download, tracking display, cancel/return.
 * - Cancelled: cancelled notice with option to create new shipment.
 *
 * Hooks:
 * - Filter `shipbg_metabox_shipment_defaults`: Modify pre-filled form values.
 * - Action `shipbg_before_metabox_render`: Fires before meta box HTML.
 * - Action `shipbg_after_metabox_render`: Fires after meta box HTML.
 *
 * @since 1.0.0
 */
class OrderMetaBox {

	/**
	 * Meta box ID.
	 *
	 * @var string
	 */
	const META_BOX_ID = 'shipbg-shipping';

	/**
	 * Carrier service instance.
	 *
	 * @var CarrierService
	 */
	private $carrier_service;

	/**
	 * Carrier defaults loaded for this metabox instance.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private $carrier_defaults_cache = null;

	/**
	 * Shared carrier option resolver, built on first use.
	 *
	 * @since 1.8.5
	 * @var CarrierOptionDefaults|null
	 */
	private ?CarrierOptionDefaults $carrier_option_defaults = null;

	/**
	 * Backend answer for the editable COD amount feature, resolved once per request.
	 *
	 * @var bool|\WP_Error|null
	 */
	private $editable_cod_feature = null;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param SenderSettings $sender_settings Sender settings instance.
	 * @param CarrierService $carrier_service Carrier service instance.
	 */
	public function __construct( SenderSettings $sender_settings, CarrierService $carrier_service ) {
		unset( $sender_settings );
		$this->carrier_service = $carrier_service;
	}

	/**
	 * Initialize WordPress hooks.
	 *
	 * Registers the meta box and script enqueue hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_shipping_item_meta' ) );

		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_shipment_column' ), 20 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_shipment_column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_shipment_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_shipment_column_legacy' ), 10, 2 );

		add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( $this, 'render_shipment_filters' ), 10, 2 );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( $this, 'apply_shipment_filters' ) );
	}

	/**
	 * Hide non-prefixed ShipBG meta keys from the order admin UI.
	 *
	 * WooCommerce auto-saves rate meta_data on shipping items with non-prefixed
	 * keys (carrier, service_type, etc.). The same data is stored with _shipbg_
	 * prefix on both the item and the order. Hide the duplicates to reduce clutter.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<int, string> $hidden  Already-hidden meta keys.
	 * @return array<int, string>
	 */
	public function hide_shipping_item_meta( array $hidden ): array {
		return array_values(
			array_unique(
				array_merge(
					$hidden,
					array(
						'_shipbg_carrier',
						'_shipbg_carrier_account_id',
						'_shipbg_carrier_shipment_id',
						'_shipbg_credit_coupon',
						'_shipbg_delivery_type',
						'_shipbg_fallback_office_request',
						'_shipbg_label_url',
						'_shipbg_metabox_settings',
						'_shipbg_mode',
						'_shipbg_option_id',
						'_shipbg_own_label',
						'_shipbg_pickup_fallback',
						'_shipbg_pickup_point_id',
						'_shipbg_pickup_point_name',
						'_shipbg_hs_code',
						'_shipbg_origin_country',
						'_shipbg_rate_amount',
						'_shipbg_rate_currency',
						'_shipbg_rate_snapshot',
						'_shipbg_label_ready',
						'_shipbg_service_code',
						'_shipbg_service_type',
						'_shipbg_status',
						'_shipbg_tracking_code',
						'_shipbg_unit_weight_kg',
						'carrier',
						'carrier_account_id',
						'carrier_shipment_id',
						'currency',
						'estimated_days',
						'pickup_point_id',
						'pickup_point_name',
						'rate_amount',
						'rate_currency',
						'service_code',
						'service_type',
						'tracking_code',
						'label_url',
					)
				)
			)
		);
	}

	/**
	 * Add the Shipment column to the orders list table.
	 *
	 * Inserts after the order_status column so it appears right next to it.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function add_shipment_column( array $columns ): array {
		$new_columns = array();

		foreach ( $columns as $key => $label ) {
			$new_columns[ $key ] = $label;

			if ( 'order_status' === $key ) {
				$new_columns['shipbg_shipment'] = __( 'Shipment', 'shipbg-for-woocommerce' );
			}
		}

		return $new_columns;
	}

	/**
	 * Render the Shipment column content (HPOS).
	 *
	 * @param string    $column_name Column identifier.
	 * @param \WC_Order $order       The WooCommerce order.
	 */
	public function render_shipment_column( string $column_name, $order ): void {
		if ( 'shipbg_shipment' !== $column_name ) {
			return;
		}

		if ( ! $order instanceof \WC_Order ) {
			echo '—';
			return;
		}

		$this->output_shipment_column( $order );
	}

	/**
	 * Render the Shipment column content (legacy CPT).
	 *
	 * @param string $column_name Column identifier.
	 * @param int    $post_id     The post/order ID.
	 */
	public function render_shipment_column_legacy( string $column_name, $post_id ): void {
		if ( 'shipbg_shipment' !== $column_name ) {
			return;
		}

		$order = wc_get_order( $post_id );

		if ( ! $order instanceof \WC_Order ) {
			echo '—';
			return;
		}

		$this->output_shipment_column( $order );
	}

	/**
	 * Output the shipment status badge and tracking code for the orders list column.
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 */
	private function output_shipment_column( \WC_Order $order ): void {
		$shipment_id = $order->get_meta( ShipmentService::META_SHIPMENT_ID );
		$status      = $this->get_tracking_status( $order );
		$carrier     = $order->get_meta( ShipmentService::META_CARRIER );

		// Two cancellations, two different traces. A cancel through the order
		// endpoint clears `_shipbg_shipment_id`; a carrier webhook confirms one
		// through ShipmentStatusHandler, which records the status and keeps the
		// id. Reading only the id left a webhook-cancelled order with no action
		// at all — no Create, because an id was present, and no Cancel, because
		// `cancelled` is terminal.
		if ( empty( $shipment_id ) || $this->is_cancelled( $order ) ) {
			// An order that never picked a ShipBG carrier cannot be shipped
			// from the row, because the row has nowhere to pick one. It keeps
			// the placeholder it had before row actions existed; the metabox
			// is still the place to ship it. An order shipped with another
			// method is not a ShipBG order, whatever carrier meta it carries.
			if ( empty( $carrier ) || ! ShipBGMethodId::order_ships_with_shipbg( $order ) ) {
				echo '<span style="color:#999;">—</span>';
				return;
			}

			$this->render_row_action_create( $order );
			return;
		}

		$status_colors = array(
			'unknown'          => 'yellow',
			'registered'       => 'yellow',
			'accepted'         => 'yellow',
			'picked_up'        => 'blue',
			'in_transit'       => 'blue',
			'out_for_delivery' => 'blue',
			'delivered'        => 'green',
			'cancelled'        => 'red',
			'failed_delivery'  => 'red',
			'returned'         => 'red',
		);

		$status_labels = $this->get_tracking_status_labels();
		$color         = isset( $status_colors[ $status ] ) ? $status_colors[ $status ] : 'yellow';
		$events        = $this->get_tracking_events( $order );
		$description   = '';
		if ( '' !== $status && isset( $events[0]['status'], $events[0]['description'] )
			&& $status === $events[0]['status'] && is_string( $events[0]['description'] ) ) {
			$description = trim( $events[0]['description'] );
		}

		if ( '' === $status ) {
			$status_label = __( 'No updates', 'shipbg-for-woocommerce' );
			$status_title = __( 'No carrier update yet', 'shipbg-for-woocommerce' );
		} else {
			$status_label = $status_labels[ $status ] ?? ( '' !== $description ? $description : __( 'Unknown', 'shipbg-for-woocommerce' ) );
			$status_title = '' !== $description ? $description : $status_label;
		}

		$color_map = array(
			'yellow' => 'background:#fef3cd;color:#856404;',
			'green'  => 'background:#d1e7dd;color:#0f5132;',
			'blue'   => 'background:#cfe2ff;color:#084298;',
			'red'    => 'background:#f8d7da;color:#842029;',
		);

		$badge_style = isset( $color_map[ $color ] ) ? $color_map[ $color ] : $color_map['yellow'];

		echo '<div class="shipbg-shipment-cell">';

		if ( ! empty( $carrier ) ) {
			$this->render_carrier_logo( $carrier );
		}

		echo '<span class="shipbg-shipment-status" title="' . esc_attr( $status_title ) . '" style="display:inline-block;max-width:100%;min-width:0;box-sizing:border-box;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;padding:2px 6px;border-radius:3px;font-size:11px;font-weight:600;' . esc_attr( $badge_style ) . '">';
		echo esc_html( $status_label );
		echo '</span>';

		if ( $this->is_label_ready( $order ) && ! empty( $shipment_id ) ) {
			$label_url = wp_nonce_url(
				rest_url( 'shipbg/v1/shipments/' . $shipment_id . '/label?download=1&inline=1' ),
				'wp_rest'
			);

			printf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer" title="%2$s" aria-label="%2$s" style="color:#2271b1;text-decoration:none;display:inline-flex;align-items:center;"><span class="dashicons dashicons-printer" style="font-size:16px;width:16px;height:16px;line-height:16px;"></span></a>',
				esc_url( $label_url ),
				esc_attr__( 'Print Label', 'shipbg-for-woocommerce' )
			);
		}

		if ( $this->is_cancellable( $order ) ) {
			$this->render_row_action_cancel( $order );
		}

		$tracking_code = (string) $order->get_meta( '_shipbg_tracking_code' );
		if ( '' !== $tracking_code ) {
			echo '<span class="shipbg-shipment-tracking">' . esc_html( $tracking_code ) . '</span>';
		}

		echo '</div>';
	}

	/**
	 * Whether this order's last shipment was cancelled.
	 *
	 * True for both cancellation paths: the order endpoint, which clears the
	 * shipment id, and a carrier webhook, which records the status and keeps
	 * it. The row treats either as "no live waybill" and offers a replacement.
	 *
	 * @since 1.8.5
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return bool
	 */
	private function is_cancelled( \WC_Order $order ): bool {
		// Deliberately not get_shipment_status(): that answers "what is the
		// newest thing we know", and tracking wins there. A cancellation
		// confirmed by the carrier is written to `_shipbg_status` alone, so an
		// order tracked as `registered` before it was cancelled would keep
		// offering Cancel on a waybill that no longer exists.
		$lifecycle = $order->get_meta( '_shipbg_status' );

		if ( is_string( $lifecycle ) && 'cancelled' === $lifecycle ) {
			return true;
		}

		return 'cancelled' === $this->get_shipment_status( $order );
	}

	/**
	 * Whether this order's shipment can still be cancelled.
	 *
	 * Uses the same terminal-state list as the order metabox so a shipment
	 * that is offered a Cancel link on one surface is offered it on the other.
	 *
	 * @since 1.8.5
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return bool
	 */
	private function is_cancellable( \WC_Order $order ): bool {
		return ! in_array(
			$this->get_shipment_status( $order ),
			ShipmentService::NON_CANCELLABLE_STATUSES,
			true
		);
	}

	/**
	 * Output the Create Shipment control for one orders-list row.
	 *
	 * The row carries the order id for the request and the order number for
	 * the failure dialog; the click handler posts to the same
	 * `orders/{id}/shipments` endpoint the metabox uses, so no shipment logic
	 * is duplicated here.
	 *
	 * @since 1.8.5
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 */
	private function render_row_action_create( \WC_Order $order ): void {
		printf(
			'<button type="button" class="button button-small shipbg-row-action" data-shipbg-action="create" data-order-id="%1$d" data-order-number="%4$s" data-order-url="%2$s">%3$s</button>',
			(int) $order->get_id(),
			esc_url( $order->get_edit_order_url() ),
			esc_html__( 'Create Shipment', 'shipbg-for-woocommerce' ),
			esc_attr( (string) $order->get_order_number() )
		);
	}

	/**
	 * Output the Cancel Shipment control for one orders-list row.
	 *
	 * @since 1.8.5
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 */
	private function render_row_action_cancel( \WC_Order $order ): void {
		printf(
			'<button type="button" class="shipbg-row-action shipbg-row-action--icon" data-shipbg-action="cancel" data-order-id="%1$d" data-order-number="%4$s" data-order-url="%2$s" title="%3$s" aria-label="%3$s"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span></button>',
			(int) $order->get_id(),
			esc_url( $order->get_edit_order_url() ),
			esc_attr__( 'Cancel Shipment', 'shipbg-for-woocommerce' ),
			esc_attr( (string) $order->get_order_number() )
		);
	}

	/**
	 * Render a carrier logo for the orders list column.
	 *
	 * @param string $carrier Carrier slug.
	 */
	private function render_carrier_logo( string $carrier ): void {
		$carrier_logos = array(
			'a1post'  => array(
				'size' => 48,
			),
			'bgpost'  => array(
				'size' => 20,
			),
			'boxnow'  => array(
				'size' => 20,
			),
			'direx'   => array(
				'size' => 56,
			),
			'econt'   => array(
				'size' => 20,
			),
			'pigeon'  => array(
				'size' => 20,
			),
			'postone' => array(
				'size' => 56,
			),
			'sameday' => array(
				'size' => 48,
			),
			'speedy'  => array(
				'size' => 20,
			),
		);

		if ( ! isset( $carrier_logos[ $carrier ] ) ) {
			echo '<span>' . esc_html( $carrier ) . '</span>';
			return;
		}

		$logo      = $carrier_logos[ $carrier ];
		$logo_size = absint( $logo['size'] );

		echo '<span style="display:inline-flex;width:40px;height:24px;align-items:center;justify-content:center;overflow:hidden;flex:none;">';
		printf(
			'<img src="%1$s" alt="%2$s" title="%2$s" width="%3$s" height="%3$s" style="display:block;width:%3$spx;height:%3$spx;max-width:none;object-fit:contain;" />',
			esc_url( SHIPBG_PLUGIN_URL . 'assets/images/carriers/' . $carrier . '.png' ),
			esc_attr( CarrierService::display_name( $carrier ) ),
			esc_attr( (string) $logo_size )
		);
		echo '</span>';
	}

	/**
	 * Render carrier and delivery status filter dropdowns on the orders list table.
	 *
	 * @param string $order_type The order type (shop_order).
	 * @param string $which      Top or bottom table nav.
	 */
	public function render_shipment_filters( string $order_type, string $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter display.
		$current_carrier = isset( $_GET['shipbg_carrier'] ) ? sanitize_text_field( wp_unslash( $_GET['shipbg_carrier'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_status = isset( $_GET['shipbg_status'] ) ? sanitize_text_field( wp_unslash( $_GET['shipbg_status'] ) ) : '';

		$carriers = array();
		foreach ( array( 'speedy', 'econt', 'postone', 'direx', 'bgpost', 'sameday', 'boxnow', 'a1post' ) as $carrier_slug ) {
			$carriers[ $carrier_slug ] = CarrierService::display_name( $carrier_slug );
		}

		$statuses = array_merge(
			array( 'unknown' => __( 'Unknown', 'shipbg-for-woocommerce' ) ),
			$this->get_tracking_status_labels(),
			array( 'no_tracking_update' => __( 'No carrier update yet', 'shipbg-for-woocommerce' ) )
		);

		echo '<select name="shipbg_carrier">';
		echo '<option value="">' . esc_html__( 'All carriers', 'shipbg-for-woocommerce' ) . '</option>';
		foreach ( $carriers as $slug => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $slug ),
				selected( $current_carrier, $slug, false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		echo '<select name="shipbg_status">';
		echo '<option value="">' . esc_html__( 'All delivery statuses', 'shipbg-for-woocommerce' ) . '</option>';
		foreach ( $statuses as $slug => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $slug ),
				selected( $current_status, $slug, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}

	/**
	 * Apply carrier and delivery status filters to the orders query.
	 *
	 * @param array<string, mixed> $query_args WC order query args.
	 * @return array<string, mixed>
	 */
	public function apply_shipment_filters( array $query_args ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$carrier = isset( $_GET['shipbg_carrier'] ) ? sanitize_text_field( wp_unslash( $_GET['shipbg_carrier'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['shipbg_status'] ) ? sanitize_text_field( wp_unslash( $_GET['shipbg_status'] ) ) : '';

		if ( ! empty( $carrier ) ) {
			$query_args['meta_query']   = isset( $query_args['meta_query'] ) ? $query_args['meta_query'] : array();
			$query_args['meta_query'][] = array(
				'key'   => '_shipbg_carrier',
				'value' => $carrier,
			);
		}

		if ( ! empty( $status ) ) {
			$query_args['meta_query'] = isset( $query_args['meta_query'] ) ? $query_args['meta_query'] : array();

			if ( 'no_tracking_update' === $status ) {
				$query_args['meta_query'][] = array(
					'key'     => ShipmentService::META_SHIPMENT_ID,
					'compare' => 'EXISTS',
				);
				$query_args['meta_query'][] = array(
					'relation' => 'OR',
					array(
						'key'     => TrackingService::META_TRACKING_STATUS,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => TrackingService::META_TRACKING_STATUS,
						'value'   => '',
						'compare' => '=',
					),
				);
			} else {
				$query_args['meta_query'][] = array(
					'key'   => TrackingService::META_TRACKING_STATUS,
					'value' => $status,
				);
			}
		}

		return $query_args;
	}

	/**
	 * The box of an order shipped with another shipping method.
	 *
	 * It says why the order has no ShipBG controls. When the backend enables
	 * `foreign_shipping_method_switch` and the order has a shipping line, it
	 * offers "Use ShipBG" instead, which makes that line a ShipBG line.
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 * @return void
	 */
	private function render_foreign_shipping_method( \WC_Order $order ): void {
		$names = array();
		foreach ( $order->get_shipping_methods() as $line ) {
			$names[] = $line->get_method_title();
		}

		if ( array() === $names || true !== IntegrationFeatures::status_cached( IntegrationFeatures::FOREIGN_SHIPPING_METHOD_SWITCH ) ) {
			echo '<p style="padding:10px 12px;color:#646970;font-size:12px;">' .
				esc_html__( 'Add a ShipBG shipping method to this order to manage shipments.', 'shipbg-for-woocommerce' ) .
				'</p>';
			return;
		}
		?>
		<div class="shipbg-foreign-method" style="padding:10px 12px;">
			<p>
				<?php
				/* translators: %s: name of the order's shipping method, e.g. Free shipping. */
				echo esc_html( sprintf( __( 'This order uses "%s", not a ShipBG shipping method.', 'shipbg-for-woocommerce' ), implode( ', ', $names ) ) );
				?>
			</p>
			<p class="description"><?php esc_html_e( '"Use ShipBG" turns the shipping line into a ShipBG line with the same name and price. It does not change the order status or email the customer. Then choose the carrier and press "Recalculate". A shipping line that costs 0 gets the ShipBG price, and the order total grows by it. If the line has a price and the ShipBG price differs, you choose what happens to the total.', 'shipbg-for-woocommerce' ); ?></p>
			<p>
				<button type="button" class="button button-primary" id="shipbg-use-shipbg" data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>"><?php esc_html_e( 'Use ShipBG', 'shipbg-for-woocommerce' ); ?></button>
			</p>
			<div id="shipbg-use-shipbg-error" class="notice notice-error inline" role="alert" style="display:none;"><p></p></div>
		</div>
		<?php
	}

	/**
	 * Register the meta box on order edit screens.
	 *
	 * Registers on both legacy (shop_order CPT) and HPOS
	 * (woocommerce_page_wc-orders) screens for full compatibility.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_meta_box() {
		$screens = array( 'shop_order' );

		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}

		foreach ( $screens as $screen ) {
			add_meta_box(
				self::META_BOX_ID,
				__( 'ShipBG Shipping', 'shipbg-for-woocommerce' ) . wc_help_tip( __( 'Create and manage shipments for this order.', 'shipbg-for-woocommerce' ) ),
				array( $this, 'render' ),
				$screen,
				'normal',
				'low'
			);
		}
	}

	/**
	 * Render the meta box content.
	 *
	 * Determines shipment state from order meta and renders the
	 * appropriate template (create form, draft details, or label info).
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post|\WC_Order $post_or_order Post object (legacy) or WC_Order (HPOS).
	 *
	 * @return void
	 */
	public function render( $post_or_order ) {
		$order = $this->get_order( $post_or_order );

		if ( ! $order ) {
			echo '<p>' . esc_html__( 'Order not found.', 'shipbg-for-woocommerce' ) . '</p>';
			return;
		}

		if ( ! ShipBGMethodId::order_ships_with_shipbg( $order ) ) {
			$this->render_foreign_shipping_method( $order );
			return;
		}

		/**
		 * Fires before the ShipBG meta box content is rendered.
		 *
		 * @since 1.0.0
		 *
		 * @param \WC_Order $order The WooCommerce order.
		 */
		do_action( 'shipbg_before_metabox_render', $order );

		// Determine shipment state from backend-projected meta. The backend
		// is the only authority on label readiness (issue #276); the plugin
		// renders its facts and computes nothing. A bare tracking code or a
		// stored label URL never implies a printable label.
		$shipment_id   = $order->get_meta( ShipmentService::META_SHIPMENT_ID );
		$tracking_code = $order->get_meta( '_shipbg_tracking_code' );
		$label_url     = $order->get_meta( '_shipbg_label_url' );
		$status        = $this->get_shipment_status( $order );

		$label_ready = $this->is_label_ready( $order );

		if ( 'cancelled' === $status ) {
			$state = 'cancelled';
		} elseif ( $label_ready && ! empty( $shipment_id ) ) {
			$state = 'label_generated';
		} elseif ( ! empty( $shipment_id ) ) {
			$state = 'draft';
		} else {
			$state = 'create';
		}

		if ( 'label_generated' === $state && empty( $label_url ) ) {
			$label_url = rest_url( 'shipbg/v1/shipments/' . $shipment_id . '/label' )
				. '?download=1&inline=1&_wpnonce=' . wp_create_nonce( 'wp_rest' );
		}

		$service_type = $order->get_meta( '_shipbg_service_type' );

		$editable_cod_feature   = $this->editable_cod_feature();
		$fiscal_receipt_feature = IntegrationFeatures::status_cached( IntegrationFeatures::SPEEDY_FISCAL_RECEIPT );
		$manifest               = $this->carrier_service->get_carrier_manifest();
		$carrier_entries        = array();
		foreach ( array( 'speedy', 'econt', 'pigeon', 'postone', 'sameday', 'direx', 'boxnow' ) as $manifest_slug ) {
			$carrier_entries[ $manifest_slug ] = isset( $manifest[ $manifest_slug ] ) && is_array( $manifest[ $manifest_slug ] )
				? $manifest[ $manifest_slug ]
				: array();
		}

		$defaults = $this->get_shipment_defaults( $order );
		$this->register_custom_field_partials( $defaults );

		$template_args = array(
			'order'                         => $order,
			'state'                         => $state,
			'defaults'                      => $defaults,
			// Contract 2026-10-28: the Service select starts with the
			// customer's service only (no quote on render); see OrderServiceOptions.
			'service_select'                => $this->lists_every_service(),
			'service_options'               => $this->lists_every_service() ? $this->chosen_service_option( $order, (string) $defaults['service_code'] ) : array(),
			'carrier_entries'               => $carrier_entries,
			'declared_value_applies'        => 'create' === $state ? $this->declared_value_applies( $manifest, $order ) : array(),
			'carriers'                      => $this->get_carriers(),
			'carrier_account_info'          => $this->get_carrier_account_info(),
			'editable_cod_enabled'          => true === $editable_cod_feature,
			'cod_preview_enabled'           => 'create' === $state && true === IntegrationFeatures::status_cached( IntegrationFeatures::COD_AMOUNT_PREVIEW ),
			// Nothing to collect on delivery: the backend bills the sender, so the
			// transport payer is locked once, server-side. A fully-paid COD order
			// whose merchant types a manual COD amount keeps the sender as well.
			'payer_locked'                  => ! CODHandler::has_amount_to_collect( $order ),
			// The backend creates a pricing-rule quote with the sender as transport
			// payer; the template locks only fields flagged `transport_payer`.
			'pricing_rule_rate'             => RateSnapshot::is_pricing_rule_rate( $order ),
			'editable_cod_error'            => is_wp_error( $editable_cod_feature ) ? $editable_cod_feature->get_error_message() : '',
			'speedy_fiscal_receipt_enabled' => true === $fiscal_receipt_feature,
			'speedy_fiscal_receipt_error'   => is_wp_error( $fiscal_receipt_feature ) ? $fiscal_receipt_feature->get_error_message() : '',
			'upgrade_notice'                => $this->get_upgrade_notice(),
			'shipment'                      => array(
				'id'            => $shipment_id,
				'tracking_code' => $tracking_code,
				'label_url'     => $label_url,
				'carrier'       => $order->get_meta( ShipmentService::META_CARRIER ),
				'service_type'  => ! empty( $service_type ) ? $service_type : '',
				'status'        => $status,
				'rate_amount'   => $order->get_meta( '_shipbg_rate_amount' ),
				'rate_currency' => $order->get_meta( '_shipbg_rate_currency' ),
				'cod_display'   => OrderShipmentService::cod_display(
					is_numeric( $order->get_meta( ShipmentService::META_COD_AMOUNT ) ) ? (int) $order->get_meta( ShipmentService::META_COD_AMOUNT ) : null,
					(string) $order->get_meta( ShipmentService::META_COD_CURRENCY )
				),
			),
			'tracking'                      => array(
				'events' => $this->get_tracking_events( $order ),
				'status' => $order->get_meta( TrackingService::META_TRACKING_STATUS ),
				'labels' => $this->get_tracking_status_labels(),
			),
			'return'                        => array(
				'id'            => (string) $order->get_meta( ReturnService::META_RETURN_ID ),
				'tracking_code' => (string) $order->get_meta( ReturnService::META_RETURN_TRACKING_CODE ),
				'label_url'     => (string) $order->get_meta( ReturnService::META_RETURN_LABEL_URL ),
			),
			'carrier_admin_url'             => $this->get_carrier_admin_url(
				$order->get_meta( ShipmentService::META_CARRIER ),
				(string) $order->get_meta( '_shipbg_carrier_shipment_id' )
			),
		);
		wc_get_template(
			'admin/order-metabox.php',
			$template_args,
			'',
			SHIPBG_PLUGIN_DIR . 'templates/'
		);

		/**
		 * Fires after the ShipBG meta box content is rendered.
		 *
		 * @since 1.0.0
		 *
		 * @param \WC_Order $order The WooCommerce order.
		 * @param string    $state Current shipment state (create, draft, label_generated, cancelled).
		 */
		do_action( 'shipbg_after_metabox_render', $order, $state );
	}

	/**
	 * Whether the backend last served a contract whose orders choose a carrier service.
	 *
	 * @return bool
	 */
	private function lists_every_service(): bool {
		return ServiceSelectionContract::lists_every_service(
			array( ServiceSelectionContract::VERSION_KEY => (string) get_option( 'shipbg_api_version', '' ) )
		);
	}

	/**
	 * The customer's chosen service as the only Service option.
	 *
	 * Labelled with the checkout name stored at checkout (`_shipbg_service_name`),
	 * else "Loading services…", which order-metabox.js replaces with the
	 * carrier's name once it lists the services. Never the bare service code,
	 * and never the shipping line's title, which names the delivery type, not
	 * the service.
	 *
	 * @param \WC_Order $order        Order.
	 * @param string    $service_code Stored service code.
	 * @return array<int, array{value: string, label: string, disabled: bool, reason: null}>
	 */
	private function chosen_service_option( \WC_Order $order, string $service_code ): array {
		if ( '' === $service_code ) {
			return array();
		}

		$service_name = trim( (string) $order->get_meta( '_shipbg_service_name' ) );

		return array(
			array(
				'value'    => $service_code,
				'label'    => '' !== $service_name ? $service_name : __( 'Loading services…', 'shipbg-for-woocommerce' ),
				'disabled' => false,
				'reason'   => null,
			),
		);
	}

	/**
	 * Whether ShipBG enabled the editable COD amount for this shop.
	 *
	 * Resolved before the order screen reads any cached carrier reference data
	 * (manifest, defaults, accounts): this /account response carries
	 * `ShipBG-API-Version`, so after a contract change API\Client clears those
	 * caches before the screen renders them (#557).
	 *
	 * @return bool|\WP_Error
	 */
	private function editable_cod_feature() {
		if ( null === $this->editable_cod_feature ) {
			$this->editable_cod_feature = IntegrationFeatures::resolve( IntegrationFeatures::EDITABLE_COD_AMOUNT );
		}

		return $this->editable_cod_feature;
	}

	/**
	 * Per carrier, whether the Declared Value field applies (#610).
	 *
	 * The backend says in the manifest (`declared_value`, rollout feature
	 * `declared_value_usage`) when each carrier's shipments carry the declared
	 * value. A carrier that sends it only while one of its options is on is
	 * answered by that option's metabox field when the carrier has one (a
	 * condition the visibility evaluator reads live), otherwise by the account
	 * default the shipment is created with. Only while the form can create a
	 * shipment: once one exists the field shows the value it was created with.
	 * Empty while the backend does not say it, and the field then shows as before.
	 *
	 * @param array<string, mixed> $manifest Carrier manifest keyed by slug.
	 * @param \WC_Order            $order    Order whose carrier accounts decide the defaults.
	 * @return array<string, bool|array<string, bool>> Carrier slug to shown, or to the field condition that shows it.
	 */
	private function declared_value_applies( array $manifest, \WC_Order $order ): array {
		$applies = array();
		foreach ( $manifest as $slug => $entry ) {
			$usage = is_array( $entry ) && isset( $entry['declared_value'] ) && is_array( $entry['declared_value'] ) ? $entry['declared_value'] : array();
			$sent  = $usage['sent'] ?? null;
			if ( 'always' === $sent || 'never' === $sent ) {
				$applies[ (string) $slug ] = 'always' === $sent;
				continue;
			}
			$option_key = $usage['option_key'] ?? null;
			if ( 'while_option_on' !== $sent || ! is_string( $option_key ) || '' === $option_key ) {
				continue;
			}
			$field_key = self::metabox_field_key( $entry, $option_key );
			if ( null !== $field_key ) {
				$applies[ (string) $slug ] = array( $field_key => true );
				continue;
			}
			$defaults                  = $this->get_all_carrier_defaults( $order );
			$applies[ (string) $slug ] = ! empty( $defaults[ (string) $slug ][ $option_key ] );
		}

		return $applies;
	}

	/**
	 * The form key of a carrier option the metabox renders, or null when the option is settings-only.
	 *
	 * @param array<string, mixed> $entry      One carrier's manifest entry.
	 * @param string               $option_key Option key from the manifest.
	 * @return string|null
	 */
	private static function metabox_field_key( array $entry, string $option_key ): ?string {
		$fields = isset( $entry['option_fields'] ) && is_array( $entry['option_fields'] ) ? $entry['option_fields'] : array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || ( $field['key'] ?? null ) !== $option_key ) {
				continue;
			}
			$surfaces = isset( $field['surfaces'] ) && is_array( $field['surfaces'] ) ? $field['surfaces'] : array();
			if ( in_array( 'metabox', $surfaces, true ) ) {
				return (string) ( $field['wire_key'] ?? $option_key );
			}
		}

		return null;
	}

	/**
	 * Resolve the metabox field that carries this order's label size.
	 *
	 * The backend manifest names the field per carrier (`label_format.setting_key`)
	 * so no carrier's field naming lives in the plugin. Returns an empty array
	 * when the carrier renders its label size at creation time instead of at
	 * print time, or offers no choice at all.
	 *
	 * @param \WC_Order|null $order Current order.
	 * @return array{carrier: string, key: string}|array{}
	 */
	private function get_label_size_binding( $order ): array {
		if ( ! $order instanceof \WC_Order ) {
			return array();
		}

		$carrier = sanitize_title( (string) $order->get_meta( ShipmentService::META_CARRIER ) );
		if ( '' === $carrier ) {
			return array();
		}

		$manifest = $this->carrier_service->get_carrier_manifest();
		$key      = $manifest[ $carrier ]['label_format']['setting_key'] ?? '';

		if ( ! is_string( $key ) || '' === $key ) {
			return array();
		}

		return array(
			'carrier' => $carrier,
			'key'     => $key,
		);
	}

	/**
	 * Register the PHP partials that fill manifest-driven 'custom' carrier
	 * fields (CarrierFieldRenderer fires
	 * `shipbg_render_carrier_field_<render_id>` inside each container).
	 *
	 * Registered just-in-time from render() so the closures can capture the
	 * per-order defaults the partials seed from.
	 *
	 * @since 1.8.0
	 *
	 * @param array<string, mixed> $defaults Pre-filled form default values.
	 *
	 * @return void
	 */
	private function register_custom_field_partials( array $defaults ): void {
		$pigeon_defaults = isset( $defaults['pigeon_defaults'] ) && is_array( $defaults['pigeon_defaults'] )
			? $defaults['pigeon_defaults']
			: array();
		$econt_defaults  = isset( $defaults['econt_defaults'] ) && is_array( $defaults['econt_defaults'] )
			? $defaults['econt_defaults']
			: array();
		$speedy_defaults = isset( $defaults['speedy_defaults'] ) && is_array( $defaults['speedy_defaults'] )
			? $defaults['speedy_defaults']
			: array();
		$speedy_parcels  = array();
		foreach ( $speedy_defaults as $key => $value ) {
			if ( is_string( $key ) && preg_match( '/^parcels\.(\d+)\.(weight|width|depth|height)$/', $key, $matches ) ) {
				$speedy_parcels[ (int) $matches[1] ][ $matches[2] ] = $value;
			}
		}
		ksort( $speedy_parcels );
		$econt_parcels = array();
		foreach ( $econt_defaults as $key => $value ) {
			if ( is_string( $key ) && preg_match( '/^parcels\.(\d+)\.(weight|width|length|height)$/', $key, $matches ) ) {
				$econt_parcels[ (int) $matches[1] ][ $matches[2] ] = $value;
			}
		}
		ksort( $econt_parcels );

		add_action(
			'shipbg_render_carrier_field_speedy_parcels',
			static function ( $field, $value, $is_create ) use ( $speedy_parcels ) {
				unset( $field, $value ); // Rows come from the saved parcels.N.* defaults; new rows are built by JS.
				$is_create = (bool) $is_create; // Consumed by the included partial.
				include SHIPBG_PLUGIN_DIR . 'templates/admin/partials/speedy-parcels.php';
			},
			10,
			3
		);

		add_action(
			'shipbg_render_carrier_field_econt_parcels',
			static function ( $field, $value, $is_create ) use ( $econt_parcels ) {
				unset( $field, $value );
				$is_create = (bool) $is_create;
				include SHIPBG_PLUGIN_DIR . 'templates/admin/partials/econt-parcels.php';
			},
			10,
			3
		);

		add_action(
			'shipbg_render_carrier_field_pigeon_service_codes',
			static function ( $field, $value, $is_create ) use ( $pigeon_defaults ) {
				unset( $field, $value ); // Seeds come from the flat defaults bag.
				$is_create = (bool) $is_create; // Consumed by the included partial.
				include SHIPBG_PLUGIN_DIR . 'templates/admin/partials/pigeon-service-codes.php';
			},
			10,
			3
		);
	}

	/**
	 * Enqueue scripts and styles on order edit pages only.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook Current admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue_scripts( $hook ) {
		$screen = \function_exists( 'get_current_screen' ) ? \call_user_func( 'get_current_screen' ) : null;

		if ( ! $screen ) {
			return;
		}

		$order_screens = array( 'shop_order', 'woocommerce_page_wc-orders' );

		if ( ! in_array( $screen->id, $order_screens, true ) ) {
			return;
		}

		// Only load on edit pages, not the list view.
		if ( 'shop_order' === $screen->id && 'post.php' !== $hook ) {
			return;
		}

		\call_user_func(
			'wp_enqueue_style',
			'shipbg-status',
			SHIPBG_PLUGIN_URL . 'assets/css/admin/status.css',
			array(),
			$this->asset_version( 'assets/css/admin/status.css' )
		);

		\call_user_func(
			'wp_enqueue_style',
			'shipbg-order-metabox',
			SHIPBG_PLUGIN_URL . 'assets/css/admin/order-metabox.css',
			array( 'shipbg-status' ),
			$this->asset_version( 'assets/css/admin/order-metabox.css' )
		);

		\call_user_func(
			'wp_enqueue_script',
			'shipbg-rest-client',
			SHIPBG_PLUGIN_URL . 'assets/js/utils/rest-client.js',
			array( 'jquery' ),
			$this->asset_version( 'assets/js/utils/rest-client.js' ),
			true
		);
		\call_user_func(
			'wp_localize_script',
			'shipbg-rest-client',
			'shipbg_rest',
			\ShipBG\WooCommerce\API\Client::rest_script_data()
		);

		\call_user_func(
			'wp_register_script',
			'shipbg-money',
			SHIPBG_PLUGIN_URL . 'assets/js/utils/money.js',
			array(),
			$this->asset_version( 'assets/js/utils/money.js' ),
			true
		);

		\call_user_func(
			'wp_enqueue_script',
			'shipbg-order-metabox',
			SHIPBG_PLUGIN_URL . 'assets/js/admin/order-metabox.js',
			array( 'jquery', 'wc-admin-meta-boxes', 'shipbg-rest-client', 'shipbg-money' ),
			$this->asset_version( 'assets/js/admin/order-metabox.js' ),
			true
		);

		// Derive the WC_Order for the current edit screen (HPOS or legacy CPT).
		$order_id = 'woocommerce_page_wc-orders' === $screen->id
			? absint( $_GET['id'] ?? 0 ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: ( isset( $GLOBALS['post']->ID ) ? absint( $GLOBALS['post']->ID ) : 0 );
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( $order instanceof \WC_Order && ShipBGMethodId::order_ships_with_shipbg( $order ) ) {
			$this->editable_cod_feature();
		}

		$account_ids        = $this->get_carrier_account_info()['account_ids'] ?? array();
		$econt_account_id   = $account_ids['econt'] ?? '';
		$speedy_account_id  = $account_ids['speedy'] ?? '';
		$postone_account_id = $account_ids['postone'] ?? '';
		$direx_account_id   = $account_ids['direx'] ?? '';

		// The handover lookup runs in the carrier's first active account, the one the backend's 409 check
		// compares against. When the store has several and it is not the backend's transactional one, the backend
		// refuses the lookup and the box shows why.
		// After the order, because the defaults are resolved against the
		// account it names.
		$all_defaults = $this->get_all_carrier_defaults( $order instanceof \WC_Order ? $order : null );

		// Warehouse ids are account-specific, so the dropdown has to load from
		// the same account that rates and ships the order — the one pinned on
		// the order once it has been rated, and the backend's own precedence
		// before that.
		$sameday_account_id = SamedayWarehouseAccount::resolve(
			$this->get_active_carrier_accounts(),
			$order instanceof \WC_Order ? (string) $order->get_meta( '_shipbg_carrier_account_id' ) : ''
		);

		$address_service = new \ShipBG\WooCommerce\Services\OrderAddressService();
		$delivery        = $order instanceof \WC_Order ? $address_service->read_delivery_address( $order ) : array();

		$localized = array(
			'restUrl'              => \call_user_func( 'esc_url_raw', \call_user_func( 'rest_url', 'shipbg/v1/' ) ),
			'nonce'                => \call_user_func( 'wp_create_nonce', 'wp_rest' ),
			'carrierNonce'         => \call_user_func( 'wp_create_nonce', 'wp_rest' ),
			'hsCodeNonce'          => \call_user_func( 'wp_create_nonce', 'wp_rest' ),
			'ajaxUrl'              => \call_user_func( 'admin_url', 'admin-ajax.php' ),
			'serviceOptionsNonce'  => \call_user_func( 'wp_create_nonce', OrderServiceOptions::AJAX_ACTION ),
			'i18n'                 => $this->get_i18n_strings(),
			'trackingStatusLabels' => $this->get_tracking_status_labels(),
			'timeZone'             => TrackingDateFormatter::site_timezone_string(),
			// Which carrier-options field holds this order's label size, as
			// declared by the backend manifest. Carriers that bake the size
			// into the shipment body (Econt) or offer no choice declare
			// none, and the metabox then sends nothing at print time.
			'labelSize'            => $this->get_label_size_binding( $order ),
			'econtDefaults'        => $all_defaults['econt'] ?? array(),
			'speedyDefaults'       => $all_defaults['speedy'] ?? array(),
			'postoneDefaults'      => $all_defaults['postone'] ?? array(),
			'direxDefaults'        => $all_defaults['direx'] ?? array(),
			'econtAccountId'       => $econt_account_id,
			'speedyAccountId'      => $speedy_account_id,
			'postoneAccountId'     => $postone_account_id,
			'direxAccountId'       => $direx_account_id,
			'samedayAccountId'     => $sameday_account_id,
			'hsJurisdiction'       => $this->get_hs_jurisdiction_for_order( $order ),
			// The pickup-point search sends it so the backend leaves out
			// points in another country, as checkout does.
			'recipientCountry'     => $order instanceof \WC_Order ? $delivery['country'] : null,
			'addressFix'           => $order instanceof \WC_Order ? array(
				'recipient' => array(
					'name'     => $order->get_formatted_shipping_full_name() ? $order->get_formatted_shipping_full_name() : $order->get_formatted_billing_full_name(),
					'phone'    => $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone(),
					'email'    => $order->get_billing_email(),
					'original' => trim( ( $delivery['address_1'] ?? '' ) . ' ' . ( $delivery['address_2'] ?? '' ) ),
				),
				'delivery'  => $delivery,
			) : array(),
		);

		// Only a box with a field the backend describes by lookup needs the account the lookup runs in.
		if ( $this->manifest_has_source_field() ) {
			$localized['carrierAccountIds'] = (object) $account_ids;
		}

		\call_user_func( 'wp_localize_script', 'shipbg-order-metabox', 'shipbgMetabox', $localized );
	}

	/**
	 * Whether any carrier's metabox field is described by a lookup `source`.
	 *
	 * @return bool
	 */
	private function manifest_has_source_field(): bool {
		foreach ( $this->carrier_service->get_carrier_manifest() as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			foreach ( CarrierFieldRegistry::for_surface( $entry, 'metabox' ) as $field ) {
				if ( isset( $field['source'] ) && is_array( $field['source'] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Select the relevant optional tariff catalog for an order destination.
	 *
	 * Empty means the UI searches every labeled catalog and still allows manual
	 * exact-code entry. It never blocks a route or classifies a product.
	 *
	 * @param \WC_Order|null $order Order being edited.
	 *
	 * @return string Catalog jurisdiction, or empty when no local catalog applies.
	 */
	private function get_hs_jurisdiction_for_order( $order ): string {
		if ( ! $order instanceof \WC_Order ) {
			return '';
		}

		$country = strtoupper( (string) ( $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country() ) );
		if ( 'US' === $country ) {
			return 'US';
		}

		if ( class_exists( 'WC_Countries' ) ) {
			$countries = new \WC_Countries();
			if ( in_array( $country, $countries->get_european_union_countries(), true ) ) {
				return 'EU';
			}
		}

		return '';
	}

	/**
	 * Cache-busting version for an admin asset. In dev (WP_DEBUG) returns the
	 * file's mtime so the browser re-downloads on every change (no manual hard
	 * refresh while iterating); in prod returns the stable plugin version.
	 *
	 * @param string $relative Asset path relative to the plugin dir.
	 */
	private function asset_version( string $relative ): string {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- @ guards a filemtime race on a known asset; the false-check below handles failure.
			$mtime = @filemtime( SHIPBG_PLUGIN_DIR . $relative );
			if ( false !== $mtime ) {
				return (string) $mtime;
			}
		}

		return SHIPBG_VERSION;
	}

	/**
	 * Get a WC_Order from either a post object or order object.
	 *
	 * Handles both legacy (WP_Post) and HPOS (WC_Order) screen contexts.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post|\WC_Order $post_or_order Post or order object.
	 *
	 * @return \WC_Order|null WooCommerce order, or null if not found.
	 */
	private function get_order( $post_or_order ) {
		if ( $post_or_order instanceof \WC_Order ) {
			return $post_or_order;
		}

		if ( is_object( $post_or_order ) && isset( $post_or_order->ID ) ) {
			$order = wc_get_order( $post_or_order->ID );
			return $order instanceof \WC_Order ? $order : null;
		}

		return null;
	}

	/**
	 * Get pre-filled shipment defaults from order data.
	 *
	 * Builds form default values from the order's shipping address,
	 * product weights, and payment method. Results are filterable
	 * via the `shipbg_metabox_shipment_defaults` hook.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order.
	 *
	 * @return array<string, mixed> Default values for the shipment form.
	 */
	private function get_shipment_defaults( \WC_Order $order ) {
		// Build recipient from order shipping address.
		$recipient = array(
			'name'         => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
			'phone'        => $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone(),
			'email'        => $order->get_billing_email(),
			'company'      => $order->get_shipping_company(),
			'city'         => $order->get_shipping_city(),
			'postal_code'  => $order->get_shipping_postcode(),
			'street'       => $order->get_shipping_address_1(),
			'street_2'     => $order->get_shipping_address_2(),
			'country_code' => $order->get_shipping_country(),
		);

		$product_descriptions = array();

		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();

			if ( ! $product ) {
				continue;
			}

			$quantity               = (int) $item->get_quantity();
			$product_descriptions[] = $item->get_name() . ' x' . $quantity;
		}

		// The parcel bulk/auto creation would send for this order.
		$measured = ( new ParcelCalculator() )->for_order( $order );

		// Get carrier and service type from order meta.
		$service_type      = $order->get_meta( '_shipbg_service_type' );
		$service_code      = $order->get_meta( '_shipbg_service_code' );
		$carrier           = $order->get_meta( '_shipbg_carrier' );
		$pickup_point_id   = $order->get_meta( '_shipbg_pickup_point_id' );
		$pickup_point_name = $order->get_meta( '_shipbg_pickup_point_name' );

		// Fall back to shipping method meta if not in order meta.
		if ( empty( $service_type ) || empty( $carrier ) || empty( $pickup_point_id ) ) {
			foreach ( $order->get_shipping_methods() as $method ) {
				if ( empty( $carrier ) ) {
					$method_carrier = $method->get_meta( 'carrier' );

					if ( ! empty( $method_carrier ) ) {
						$carrier = (string) $method_carrier;
					}
				}

				if ( empty( $service_type ) ) {
					$method_service_type = $method->get_meta( 'service_type' );

					if ( ! empty( $method_service_type ) ) {
						$service_type = (string) $method_service_type;
					}
				}

				if ( empty( $service_code ) ) {
					$method_service_code = $method->get_meta( '_shipbg_service_code' );

					if ( ! empty( $method_service_code ) ) {
						$service_code = (string) $method_service_code;
					}
				}

				if ( empty( $pickup_point_id ) ) {
					$method_pp_id = $method->get_meta( '_shipbg_pickup_point_id' );

					if ( ! empty( $method_pp_id ) ) {
						$pickup_point_id   = (string) $method_pp_id;
						$pickup_point_name = (string) $method->get_meta( '_shipbg_pickup_point_name' );
					}
				}
			}
		}

		$saved = $order->get_meta( '_shipbg_metabox_settings' );
		$saved = is_array( $saved ) ? $saved : array();

		if ( empty( $carrier ) && ! empty( $saved['courier'] ) ) {
			$carrier = sanitize_title( (string) $saved['courier'] );
		}

		if ( empty( $service_type ) && ! empty( $saved['service_type'] ) ) {
			$service_type = sanitize_text_field( (string) $saved['service_type'] );
		}

		$defaults = array(
			'carrier'           => ! empty( $carrier ) ? $carrier : '',
			'service_type'      => ! empty( $service_type ) ? $service_type : 'door_to_door',
			'service_code'      => ! empty( $service_code ) ? $service_code : '',
			'recipient'         => array_filter( $recipient ),
			// Store units: rounding happens once, after conversion to cm/kg, in UnitConverter.
			'weight'            => $measured['weight'],
			'length'            => $measured['length'],
			'width'             => $measured['width'],
			'height'            => $measured['height'],
			'count'             => 1,
			'description'       => implode( ', ', $product_descriptions ),
			'cod_amount'        => '',
			'declared_value'    => Money::to_decimal( Money::from_store_amount( $order->get_subtotal() ) ),
			'fragile'           => false,
			'note'              => '',
			'regulated_goods'   => ! empty( $saved['regulated_goods'] ),
			'notify_receiver'   => ! empty( $saved['notify_receiver'] ),
			'pickup_point_id'   => ! empty( $pickup_point_id ) ? $pickup_point_id : '',
			'pickup_point_name' => ! empty( $pickup_point_name ) ? $pickup_point_name : '',
		);

		$defaults = array_replace( $defaults, CarrierOptionDefaults::saved_shipment_fields( $order ) );

		$all_defaults     = $this->get_all_carrier_defaults( $order );
		$speedy_defaults  = isset( $all_defaults['speedy'] ) && is_array( $all_defaults['speedy'] ) ? $all_defaults['speedy'] : array();
		$econt_defaults   = isset( $all_defaults['econt'] ) && is_array( $all_defaults['econt'] ) ? $all_defaults['econt'] : array();
		$postone_defaults = isset( $all_defaults['postone'] ) && is_array( $all_defaults['postone'] ) ? $all_defaults['postone'] : array();
		$direx_defaults   = isset( $all_defaults['direx'] ) && is_array( $all_defaults['direx'] ) ? $all_defaults['direx'] : array();

		// PostOne and Direx require a customs goods description ('content')
		// and give the merchant no field to type it in. When no default is
		// configured it is derived from the order's line items, through
		// CarrierOptionDefaults so the orders-list row derives the same
		// string — a second copy here is how the two surfaces drifted before.
		if ( empty( $postone_defaults['default_content'] ) ) {
			$postone_defaults['default_content'] = $this->carrier_option_defaults()->content_from_items( $order );
		}
		if ( empty( $direx_defaults['default_content'] ) ) {
			$direx_defaults['default_content'] = $this->carrier_option_defaults()->content_from_items( $order );
		}

		/*
		 * Generic per-order override reseed (replaces the old per-carrier
		 * saved-key whitelists, which silently dropped any field they forgot —
		 * e.g. a mutated label_type reverting to the account default after a
		 * recalculate reload). The saved metabox settings only ever contain the
		 * ACTIVE carrier's fields (collectFormData skips disabled sections), so
		 * every scalar saved value wins over the account default for that
		 * carrier's bag. Structural/general keys are seeded explicitly above.
		 */
		$pigeon_defaults  = isset( $all_defaults['pigeon'] ) && is_array( $all_defaults['pigeon'] ) ? $all_defaults['pigeon'] : array();
		$sameday_defaults = isset( $all_defaults['sameday'] ) && is_array( $all_defaults['sameday'] ) ? $all_defaults['sameday'] : array();
		$boxnow_defaults  = isset( $all_defaults['boxnow'] ) && is_array( $all_defaults['boxnow'] ) ? $all_defaults['boxnow'] : array();
		// Which keys belong to a carrier bag, and which per-order values
		// outrank the account default, are decided once in
		// CarrierOptionDefaults so the orders-list row resolves them exactly
		// the way this form does.
		$carrier_bags  = array(
			'speedy'  => &$speedy_defaults,
			'econt'   => &$econt_defaults,
			'postone' => &$postone_defaults,
			'direx'   => &$direx_defaults,
			'pigeon'  => &$pigeon_defaults,
			'sameday' => &$sameday_defaults,
			'boxnow'  => &$boxnow_defaults,
		);
		$saved_carrier = sanitize_title( (string) ( $saved['courier'] ?? '' ) );

		$saved_overrides = $this->carrier_option_defaults()->saved_for_order( $order, $saved_carrier );
		if ( isset( $carrier_bags[ $saved_carrier ] ) ) {
			$carrier_bags[ $saved_carrier ] = array_replace(
				$carrier_bags[ $saved_carrier ],
				$saved_overrides
			);
		}

		// Sameday's bespoke order.* inputs post as dotted keys; the template
		// reads them flat ('observation', 'client_internal_reference', ...).
		foreach ( $sameday_defaults as $sd_key => $sd_val ) {
			if ( is_string( $sd_key ) && 0 === strpos( $sd_key, 'order.' ) ) {
				$sameday_defaults[ substr( $sd_key, 6 ) ] = $sd_val;
			}
		}

		// Pigeon's checkbox service codes post as dotted keys
		// (service_codes.<code>); project them onto the flat keys the template
		// reads.
		foreach ( array( 'cod_card_fee', 'return_receipt' ) as $sc ) {
			if ( array_key_exists( 'service_codes.' . $sc, $saved ) ) {
				$pigeon_defaults[ $sc ] = $saved[ 'service_codes.' . $sc ];
			}
		}

		$defaults['speedy_defaults']  = $speedy_defaults;
		$defaults['econt_defaults']   = $econt_defaults;
		$defaults['postone_defaults'] = $postone_defaults;
		$defaults['direx_defaults']   = $direx_defaults;
		$defaults['pigeon_defaults']  = $pigeon_defaults;
		$defaults['sameday_defaults'] = $sameday_defaults;
		$defaults['boxnow_defaults']  = $boxnow_defaults;
		$defaults['metabox_saved']    = array(
			'carrier' => $saved_carrier,
			'values'  => $saved_overrides,
		);

		if ( ! isset( $saved['fragile'] ) && ! empty( $speedy_defaults['fragile'] ) ) {
			$defaults['fragile'] = true;
		}

		/**
		 * Filters the pre-filled shipment defaults in the order meta box.
		 *
		 * Allows modification of form default values before rendering.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $defaults Default form values.
		 * @param \WC_Order            $order    The WooCommerce order.
		 *
		 * @return array<string, mixed> Modified defaults.
		 */
		return apply_filters( 'shipbg_metabox_shipment_defaults', $defaults, $order );
	}

	/**
	 * Build the external admin/tracking URL for a carrier shipment.
	 *
	 * Each carrier has its own portal URL pattern. New carriers can be
	 * registered via the {@see 'shipbg_carrier_admin_urls'} filter.
	 *
	 * @since 1.7.0
	 *
	 * @param string $carrier             Carrier slug (e.g. 'speedy').
	 * @param string $carrier_shipment_id Carrier-side shipment identifier (e.g. Speedy BOL).
	 *
	 * @return string Fully-qualified URL, or empty string when unavailable.
	 */
	private function get_carrier_admin_url( string $carrier, string $carrier_shipment_id ): string {
		if ( '' === $carrier || '' === $carrier_shipment_id ) {
			return '';
		}

		/**
		 * Carrier admin URL patterns.
		 *
		 * Each key is a carrier slug, each value is a URL template where
		 * `{id}` is replaced by the carrier-side shipment identifier.
		 *
		 * Example — adding Econt:
		 *
		 *     add_filter( 'shipbg_carrier_admin_urls', function ( array $urls ): array {
		 *         $urls['econt'] = 'https://ee.econt.com/shipments/{id}';
		 *         return $urls;
		 *     } );
		 *
		 * @since 1.7.0
		 *
		 * @param array<string, string> $urls Carrier slug => URL template map.
		 */
		$urls = apply_filters(
			'shipbg_carrier_admin_urls',
			array(
				'speedy' => 'https://myspeedy.speedy.bg/consignments/view?bol={id}',
			)
		);

		if ( ! isset( $urls[ $carrier ] ) || '' === $urls[ $carrier ] ) {
			return '';
		}

		return str_replace( '{id}', rawurlencode( $carrier_shipment_id ), $urls[ $carrier ] );
	}

	/**
	 * Get available carriers for the dropdown.
	 *
	 * Returns all supported carriers with display names.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Carrier slug to display name map.
	 */
	private function get_carriers() {
		return array_diff_key(
			CarrierService::get_supported_carriers(),
			array_flip( CarrierService::get_unavailable_carriers() )
		);
	}

	/**
	 * Get carrier account statuses.
	 *
	 * @return array{configured: list<string>, sandbox: list<string>, account_ids: array<string, string>}
	 */
	private function get_carrier_account_info(): array {
		$empty = array(
			'configured'  => array(),
			'sandbox'     => array(),
			'account_ids' => array(),
		);

		$active = $this->get_active_carrier_accounts();
		if ( array() === $active ) {
			return $empty;
		}

		$configured  = array();
		$sandbox     = array();
		$account_ids = array();
		foreach ( $active as $account ) {
			$slug = $account['carrier'] ?? '';
			if ( '' === $slug || CarrierService::is_carrier_unavailable( (string) $slug ) ) {
				continue;
			}
			$configured[] = $slug;
			if ( ! empty( $account['is_test'] ) ) {
				$sandbox[] = $slug;
			}
			if ( ! isset( $account_ids[ $slug ] ) && ! empty( $account['id'] ) ) {
				$account_ids[ $slug ] = (string) $account['id'];
			}
		}

		return array(
			'configured'  => array_values( array_unique( $configured ) ),
			'sandbox'     => array_values( array_unique( $sandbox ) ),
			'account_ids' => $account_ids,
		);
	}

	/**
	 * Active carrier accounts as the API returns them.
	 *
	 * Fetched once per request: the metabox needs the raw rows both for the
	 * configured/sandbox summary and for resolving which Sameday account the
	 * warehouse dropdown loads from.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_active_carrier_accounts(): array {
		static $cached = null;

		if ( null !== $cached ) {
			return $cached;
		}

		$token   = ( new \ShipBG\WooCommerce\Services\AuthService() )->get_token();
		$api_url = (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url();
		if ( empty( $token ) || empty( $api_url ) ) {
			$cached = array();

			return $cached;
		}

		try {
			$client  = new \ShipBG\WooCommerce\API\Client( $api_url, $token );
			$service = new CarrierService( $client );
			$cached  = $service->get_active_carriers();
		} catch ( \Throwable $e ) {
			$cached = array();
		}

		return $cached;
	}

	/**
	 * Get all active carrier defaults, resolved per courier account.
	 *
	 * Goes through CarrierOptionDefaults so this form and the orders-list row
	 * answer from one implementation.
	 *
	 * @since 1.7.0
	 *
	 * @param \WC_Order|null $order Order whose account decides its carrier's
	 *                              defaults; null on screens without one.
	 *
	 * @return array<string, array<string, mixed>> Map of carrier slug to defaults.
	 */
	private function get_all_carrier_defaults( ?\WC_Order $order = null ): array {
		if ( null !== $this->carrier_defaults_cache ) {
			return $this->carrier_defaults_cache;
		}

		try {
			// Through the shared resolver, so this form and the orders-list
			// row answer "what are this order's carrier options?" the same
			// way. Merging the live and the sandbox bag here was the same
			// defect the row had: the last bag won the slug, and a sandbox
			// account could decide the payer on a live order.
			$this->carrier_defaults_cache = $this->carrier_option_defaults()->defaults_by_carrier( $order );

			return $this->carrier_defaults_cache;
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( 'ShipBG: Failed to load carrier defaults: %s', $e->getMessage() ) );
		}

		$this->carrier_defaults_cache = array();

		return $this->carrier_defaults_cache;
	}

	/**
	 * The shared resolver for carrier option values.
	 *
	 * Built lazily from the same CarrierService this metabox already holds,
	 * so the form and the orders-list row answer "what are this order's
	 * carrier options?" from one implementation.
	 *
	 * @since 1.8.5
	 *
	 * @return CarrierOptionDefaults
	 */
	private function carrier_option_defaults(): CarrierOptionDefaults {
		if ( ! $this->carrier_option_defaults instanceof CarrierOptionDefaults ) {
			$this->carrier_option_defaults = new CarrierOptionDefaults( $this->carrier_service );
		}

		return $this->carrier_option_defaults;
	}

	/**
	 * Get the internal shipment state used by the metabox workflow.
	 *
	 * This compatibility state is not rendered as the delivery status.
	 *
	 * @param \WC_Order $order WooCommerce order.
	 * @return string Shipment lifecycle state, or an empty string.
	 */
	private function get_shipment_status( \WC_Order $order ): string {
		$tracking_status = $order->get_meta( TrackingService::META_TRACKING_STATUS );

		if ( ! empty( $tracking_status ) && is_string( $tracking_status ) ) {
			return $tracking_status;
		}

		$status = $order->get_meta( '_shipbg_status' );

		if ( ! empty( $status ) && is_string( $status ) ) {
			return $status;
		}

		$shipment_id = $order->get_meta( ShipmentService::META_SHIPMENT_ID );
		if ( ! empty( $shipment_id ) ) {
			return 'draft';
		}

		return '';
	}

	/**
	 * Get the backend-projected tracking status from order meta.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order.
	 *
	 * @return string Tracking status string, or empty string.
	 */
	private function get_tracking_status( \WC_Order $order ): string {
		$tracking_status = $order->get_meta( TrackingService::META_TRACKING_STATUS );

		if ( ! empty( $tracking_status ) && is_string( $tracking_status ) ) {
			return $tracking_status;
		}

		return '';
	}

	/**
	 * Whether the backend says this order's label can be downloaded.
	 *
	 * Readiness is a backend fact (issue #276), never inferred from a tracking
	 * code or a stored URL. It is read from the raw lifecycle meta so tracking
	 * progress cannot hide a printable label.
	 *
	 * `_shipbg_status = label_generated` is the pre-1.8.3 legacy readiness marker.
	 *
	 * @since 1.8.3
	 *
	 * @param \WC_Order $order WooCommerce order.
	 *
	 * @return bool
	 */
	private function is_label_ready( \WC_Order $order ): bool {
		if ( ! empty( $order->get_meta( '_shipbg_label_ready' ) ) ) {
			return true;
		}

		return 'label_generated' === (string) $order->get_meta( '_shipbg_status' );
	}

	/**
	 * Get cached tracking events from order meta.
	 *
	 * Returns stored tracking events without making API calls.
	 * Events are stored by TrackingService::update_order_from_tracking().
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order.
	 *
	 * @return array<int, array<string, mixed>> Stored tracking events.
	 */
	private function get_tracking_events( \WC_Order $order ): array {
		$events = $order->get_meta( TrackingService::META_TRACKING_EVENTS );

		return is_array( $events ) ? $events : array();
	}

	/**
	 * Get concise, localized labels for verified canonical tracking statuses.
	 *
	 * @return array<string, string> Status slug to display label.
	 */
	private function get_tracking_status_labels(): array {
		$locale = substr( get_locale(), 0, 2 );

		return 'bg' === $locale ? TrackingService::STATUS_LABELS_BG : TrackingService::STATUS_LABELS_EN;
	}

	/**
	 * Get internationalised strings for JavaScript.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Translation strings.
	 */
	private function get_i18n_strings(): array {
		return array(
			'creating'                   => __( 'Creating shipment...', 'shipbg-for-woocommerce' ),
			'created'                    => __( 'Shipment created successfully!', 'shipbg-for-woocommerce' ),
			'error'                      => __( 'Error creating shipment.', 'shipbg-for-woocommerce' ),
			'confirm'                    => __( 'Create shipment for this order?', 'shipbg-for-woocommerce' ),
			'generating'                 => __( 'Generating label...', 'shipbg-for-woocommerce' ),
			'generated'                  => __( 'Label generated successfully!', 'shipbg-for-woocommerce' ),
			'required'                   => __( 'Please fill in all required fields.', 'shipbg-for-woocommerce' ),
			'refreshing'                 => __( 'Refreshing tracking...', 'shipbg-for-woocommerce' ),
			'refreshed'                  => __( 'Tracking updated.', 'shipbg-for-woocommerce' ),
			'noTrackingEvents'           => __( 'No carrier update yet', 'shipbg-for-woocommerce' ),
			'cancelling'                 => __( 'Cancelling shipment...', 'shipbg-for-woocommerce' ),
			'cancelled'                  => __( 'Shipment cancelled.', 'shipbg-for-woocommerce' ),
			'confirmCancel'              => __( 'Are you sure you want to cancel this shipment? This action cannot be undone.', 'shipbg-for-woocommerce' ),
			'creatingReturn'             => __( 'Creating return...', 'shipbg-for-woocommerce' ),
			'returnCreated'              => __( 'Return shipment created successfully!', 'shipbg-for-woocommerce' ),
			'returnReasonReq'            => __( 'Please provide a return reason.', 'shipbg-for-woocommerce' ),
			'copied'                     => __( 'Copied!', 'shipbg-for-woocommerce' ),
			'labelError'                 => __( 'Error generating label.', 'shipbg-for-woocommerce' ),
			'cancelError'                => __( 'Error cancelling shipment.', 'shipbg-for-woocommerce' ),
			'returnError'                => __( 'Error creating return.', 'shipbg-for-woocommerce' ),
			/* translators: %s: carrier name. */
			'adjTitle'                   => __( '%s changed the delivery point', 'shipbg-for-woocommerce' ),
			'adjTypeApt'                 => __( 'locker', 'shipbg-for-woocommerce' ),
			'adjTypeOffice'              => __( 'office', 'shipbg-for-woocommerce' ),
			'adjTypeAddress'             => __( "the recipient's address", 'shipbg-for-woocommerce' ),
			/* translators: 1: requested point (type, id, name). 2: carrier name. */
			'adjIntroBefore'             => __( 'You requested %1$s, but %2$s saved the shipment to ', 'shipbg-for-woocommerce' ),
			/* translators: %s: carrier name. */
			'adjReasonApt'               => __( 'The locker is probably not accepting parcels right now and %s redirected the shipment to a nearby point.', 'shipbg-for-woocommerce' ),
			/* translators: %s: carrier name. */
			'adjReasonOffice'            => __( 'The office is probably not accepting parcels right now and %s redirected the shipment to a nearby point.', 'shipbg-for-woocommerce' ),
			/* translators: 1: actual delivery price. 2: requested delivery price. 3: price difference. */
			'adjCostCompare'             => __( 'Delivery costs %1$s instead of %2$s (%3$s).', 'shipbg-for-woocommerce' ),
			/* translators: %s: delivery price. */
			'adjCostSame'                => __( 'The delivery price does not change: %s.', 'shipbg-for-woocommerce' ),
			/* translators: %s: actual delivery price. */
			'adjCostActual'              => __( 'Delivery costs %s.', 'shipbg-for-woocommerce' ),
			'adjPayerRecipient'          => __( 'The difference is paid by the recipient.', 'shipbg-for-woocommerce' ),
			'adjPayerSender'             => __( 'The difference is paid by you.', 'shipbg-for-woocommerce' ),
			'adjCancel'                  => __( 'Cancel shipment', 'shipbg-for-woocommerce' ),
			'adjCancelling'              => __( 'Cancelling…', 'shipbg-for-woocommerce' ),
			'adjRetry'                   => __( 'Try again', 'shipbg-for-woocommerce' ),
			'adjKeep'                    => __( 'Keep', 'shipbg-for-woocommerce' ),
			/* translators: 1: carrier name. 2: tracking number. */
			'adjCancelFailedTracking'    => __( 'We could not confirm the cancellation of the shipment at %1$s (%2$s). Check at %1$s or try again.', 'shipbg-for-woocommerce' ),
			/* translators: 1: carrier name. */
			'adjCancelFailed'            => __( 'We could not confirm the cancellation of the shipment at %1$s. Check at %1$s or try again.', 'shipbg-for-woocommerce' ),
			/* translators: 1: carrier name. 2: requested point id. 3: actual point (id or type). 4: optional price difference, e.g. " (+1.05 €)". */
			'adjBanner'                  => __( '%1$s changed the delivery point: %2$s → %3$s%4$s.', 'shipbg-for-woocommerce' ),
			'adjDetails'                 => __( 'Details', 'shipbg-for-woocommerce' ),
			'trackingError'              => __( 'Error refreshing tracking.', 'shipbg-for-woocommerce' ),
			'speedyOfficePlaceholder'    => __( '— Use default sender office —', 'shipbg-for-woocommerce' ),
			'samedayWarehouseUnverified' => __( 'The selected sender warehouse could not be confirmed with Sameday. Recalculate to try again — creating a shipment now could ship from a different warehouse than the one this price was quoted for.', 'shipbg-for-woocommerce' ),
			'hsCodePlaceholder'          => __( '— Search HS tariff code… —', 'shipbg-for-woocommerce' ),
			'showAllEvents'              => __( 'Show all events', 'shipbg-for-woocommerce' ),
			'hideEvents'                 => __( 'Hide events', 'shipbg-for-woocommerce' ),
			'codPriceChange'             => __( 'COD order — the courier will collect the updated amount.', 'shipbg-for-woocommerce' ),
			'unpaidPriceChange'          => __( 'The order total will be updated.', 'shipbg-for-woocommerce' ),
			/* translators: %s: shipping price delta value with currency. */
			'refundTo'                   => __( 'Refund %s to customer', 'shipbg-for-woocommerce' ),
			/* translators: %s: shipping price delta value with currency. */
			'issueCredit'                => __( 'Issue %s store credit', 'shipbg-for-woocommerce' ),
			'applying'                   => __( 'Applying...', 'shipbg-for-woocommerce' ),
			'settingsChanged'            => __( 'Settings changed — recalculate before creating a shipment.', 'shipbg-for-woocommerce' ),
			/* translators: %s: carrier name. */
			'serviceRequired'            => __( 'Choose a service for %s, then recalculate.', 'shipbg-for-woocommerce' ),
			'servicesLoading'            => __( 'Loading services…', 'shipbg-for-woocommerce' ),
			'codPreviewLoading'          => __( 'Calculating…', 'shipbg-for-woocommerce' ),
			'codPreviewNone'             => __( 'Nothing to collect on delivery', 'shipbg-for-woocommerce' ),
			/* translators: %s: error message. */
			'codPreviewFailed'           => __( 'Could not calculate: %s', 'shipbg-for-woocommerce' ),
			'servicesFailed'             => __( 'Services could not be loaded.', 'shipbg-for-woocommerce' ),
			'serviceOfficeFirst'         => __( 'Choose the office first to see its services.', 'shipbg-for-woocommerce' ),
			'servicesNone'               => __( 'No services for this courier and delivery type.', 'shipbg-for-woocommerce' ),
			/* translators: %d: number of seconds to wait before retrying. */
			'rateLimited'                => __( 'Too many requests. Please try again in %d seconds.', 'shipbg-for-woocommerce' ),
			'rateLimitExpired'           => __( 'You can retry now.', 'shipbg-for-woocommerce' ),
			'addrFixTitle'               => __( 'Econt: address needs fixing', 'shipbg-for-woocommerce' ),
			'addrFixIntro'               => __( 'Econt could not resolve this delivery address.', 'shipbg-for-woocommerce' ),
			'addrFixRecipient'           => __( 'Recipient', 'shipbg-for-woocommerce' ),
			'addrFixTyped'               => __( 'Customer typed', 'shipbg-for-woocommerce' ),
			'addrFixCheck'               => __( 'Check address', 'shipbg-for-woocommerce' ),
			'addrFixSaveCreate'          => __( 'Save & create', 'shipbg-for-woocommerce' ),
			'addrFixClose'               => __( 'Close (fix later)', 'shipbg-for-woocommerce' ),
			'addrFixValid'               => __( 'Valid — Econt reads this as:', 'shipbg-for-woocommerce' ),
			'addrFixInvalid'             => __( 'Still unresolved.', 'shipbg-for-woocommerce' ),
			'addrFixStale'               => __( 'Address changed — press Check.', 'shipbg-for-woocommerce' ),
			'addrFixLine1'               => __( 'Address line 1', 'shipbg-for-woocommerce' ),
			'addrFixLine2'               => __( 'Address line 2', 'shipbg-for-woocommerce' ),
			'addrFixCity'                => __( 'City', 'shipbg-for-woocommerce' ),
			'addrFixPostcode'            => __( 'Post code', 'shipbg-for-woocommerce' ),
			'addrModeFreeText'           => __( 'Free text', 'shipbg-for-woocommerce' ),
			'addrModeAdvanced'           => __( 'Advanced — Econt directory', 'shipbg-for-woocommerce' ),
			'addrAdvCity'                => __( 'City', 'shipbg-for-woocommerce' ),
			'addrAdvCityPlaceholder'     => __( 'Search Econt cities…', 'shipbg-for-woocommerce' ),
			'addrAdvTypeStreet'          => __( 'Street + No.', 'shipbg-for-woocommerce' ),
			'addrAdvTypeQuarter'         => __( 'Quarter + details', 'shipbg-for-woocommerce' ),
			'addrAdvStreet'              => __( 'Street', 'shipbg-for-woocommerce' ),
			'addrAdvStreetPlaceholder'   => __( 'Search streets…', 'shipbg-for-woocommerce' ),
			'addrAdvNo'                  => __( 'No.', 'shipbg-for-woocommerce' ),
			'addrAdvOther'               => __( 'Other (floor / apt)', 'shipbg-for-woocommerce' ),
			'addrAdvQuarter'             => __( 'Quarter', 'shipbg-for-woocommerce' ),
			'addrAdvQuarterPlaceholder'  => __( 'Search quarters…', 'shipbg-for-woocommerce' ),
			'addrAdvOtherQuarter'        => __( 'Other (block / entrance)', 'shipbg-for-woocommerce' ),
			'addrAdvPickCityFirst'       => __( 'Pick a city first', 'shipbg-for-woocommerce' ),
		);
	}

	/**
	 * Get upgrade notice data for the metabox, if applicable.
	 *
	 * Uses a 15-minute transient to avoid hitting the /account API on every
	 * order page load. Returns null if the merchant is on a paid plan or
	 * hasn't reached the warning threshold yet.
	 *
	 * @since 1.6.0
	 *
	 * @return array{level: string, text: string, manage_url: string}|null Notice data or null.
	 */
	private function get_upgrade_notice() {
		$auth_service = new AuthService();
		$api_url      = \ShipBG\WooCommerce\Core\Plugin::get_api_url();
		$token        = $auth_service->get_token();

		if ( ! $api_url || ! $token ) {
			return null;
		}

		try {
			$client       = new Client( $api_url, $token );
			$account_data = $client->get( '/account' );
		} catch ( \Exception $e ) {
			return null;
		}

		if ( ! is_array( $account_data ) ) {
			return null;
		}

		$domain_block       = isset( $account_data['domain'] ) && is_array( $account_data['domain'] ) ? $account_data['domain'] : array();
		$subscription_block = isset( $account_data['subscription'] ) && is_array( $account_data['subscription'] ) ? $account_data['subscription'] : array();
		$usage_block        = isset( $account_data['usage'] ) && is_array( $account_data['usage'] ) ? $account_data['usage'] : array();

		$cached = array(
			'plan'              => isset( $domain_block['tier'] ) ? strtolower( (string) $domain_block['tier'] ) : '',
			'monthly_shipments' => isset( $usage_block['monthly_shipments'] ) ? (int) $usage_block['monthly_shipments'] : 0,
			'shipment_limit'    => isset( $usage_block['shipment_limit'] ) ? (int) $usage_block['shipment_limit'] : 0,
			'manage_url'        => isset( $subscription_block['manage_url'] ) ? (string) $subscription_block['manage_url'] : '',
		);

		$plan              = $cached['plan'] ?? '';
		$monthly_shipments = $cached['monthly_shipments'] ?? 0;
		$shipment_limit    = $cached['shipment_limit'] ?? 0;

		if ( 'free' !== $plan || $shipment_limit <= 0 ) {
			return null;
		}

		if ( $monthly_shipments >= $shipment_limit ) {
			return array(
				'level'      => 'info',
				'text'       => sprintf(
					/* translators: %d: monthly shipment limit number */
					__( "You\u{2019}ve used all %d shipments included in your plan this month. Upgrade to the Growth plan for unlimited shipments.", 'shipbg-for-woocommerce' ),
					$shipment_limit
				),
				'manage_url' => $cached['manage_url'] ?? '',
			);
		}

		if ( $monthly_shipments >= ( $shipment_limit * 0.8 ) ) {
			$remaining = $shipment_limit - $monthly_shipments;

			return array(
				'level'      => 'info',
				'text'       => sprintf(
					/* translators: %1$d: remaining shipments, %2$d: total limit */
					__( '%1$d of %2$d shipments remaining this month on your current plan. Growth plan includes unlimited shipments.', 'shipbg-for-woocommerce' ),
					$remaining,
					$shipment_limit
				),
				'manage_url' => $cached['manage_url'] ?? '',
			);
		}

		return null;
	}
}
