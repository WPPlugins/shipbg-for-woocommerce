<?php
/**
 * "ShipBG batches" admin screen and its order-list bulk action.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Admin;

use ShipBG\WooCommerce\Core\Capabilities;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Services\IntegrationFeatures;
use ShipBG\WooCommerce\Services\OrderBatchService;
use ShipBG\WooCommerce\Internal\OrderBatchActivity;

defined( 'ABSPATH' ) || exit;

/**
 * Selected orders → preview → one persisted ShipBG batch → batch screen.
 *
 * The bulk action only opens a preview; nothing is sent to ShipBG until the
 * merchant confirms. The batch screen reads the stored batch from ShipBG, so
 * it shows the same result after a reload or a later visit, and keeps
 * refreshing while orders are still being processed. Everything is hidden
 * unless ShipBG enabled order batches for this store.
 *
 * @since 1.9.0
 */
class OrderBatchesPage {

	public const MENU_SLUG = 'shipbg-batches';

	public const BULK_ACTION = 'shipbg_process_batch';

	/**
	 * Order batch service, or null when the plugin is not connected.
	 *
	 * @var OrderBatchService|null
	 */
	private $batches;

	/**
	 * Admin page hook suffix once registered.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Constructor.
	 *
	 * @param OrderBatchService|null $batches Order batch service.
	 */
	public function __construct( ?OrderBatchService $batches ) {
		$this->batches = $batches;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'shipbg_before_metabox_render', array( $this, 'sync_opened_order' ) );
		add_action( 'woocommerce_order_list_table_extra_tablenav', array( $this, 'render_history_link' ), 20, 2 );
		add_action( 'manage_posts_extra_tablenav', array( $this, 'render_history_link_legacy' ) );

		foreach ( array( 'woocommerce_page_wc-orders', 'edit-shop_order' ) as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( $this, 'register_bulk_action' ) );
			add_filter( 'handle_bulk_actions-' . $screen, array( $this, 'handle_bulk_action' ), 10, 3 );
		}
	}

	/**
	 * Show a batch shipment on an opened order instead of "Create shipment".
	 *
	 * @param \WC_Order $order The order whose metabox is rendering.
	 *
	 * @return void
	 */
	public function sync_opened_order( $order ): void {
		if ( null !== $this->batches && $order instanceof \WC_Order ) {
			$this->batches->sync_opened_order( $order );
			$reason = OrderBatchService::problem_text( $order );
			if ( '' !== $reason && '' === (string) $order->get_meta( '_shipbg_shipment_id' ) ) {
				echo '<p class="shipbg-batch-order-reason" role="status">' . esc_html( $reason ) . '</p>';
			}
		}
	}

	/**
	 * Whether this store may use order batches.
	 *
	 * @return bool
	 */
	private function is_available(): bool {
		return null !== $this->batches
			&& IntegrationFeatures::is_enabled_cached( IntegrationFeatures::ORDER_BATCHES );
	}

	/**
	 * Add the "ShipBG batches" screen under WooCommerce.
	 *
	 * @return void
	 */
	public function register_menu_page(): void {
		if ( ! $this->is_available() ) {
			return;
		}

		$hook = add_submenu_page(
			'',
			__( 'ShipBG batches', 'shipbg-for-woocommerce' ),
			__( 'ShipBG batches', 'shipbg-for-woocommerce' ),
			Capabilities::for( 'run_bulk' ),
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);

		$this->hook_suffix = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Add "ShipBG: Process shipments" to the orders list.
	 *
	 * @param array<string, string> $actions Existing bulk actions.
	 *
	 * @return array<string, string>
	 */
	public function register_bulk_action( array $actions ): array {
		if ( $this->is_available() && Capabilities::current_user_can( 'run_bulk' ) ) {
			$actions[ self::BULK_ACTION ] = __( 'ShipBG: Create shipments', 'shipbg-for-woocommerce' );
		}

		return $actions;
	}

	/**
	 * Keep shipment history reachable even after the activity corner is dismissed.
	 *
	 * @param string $order_type Order type.
	 * @param string $which      Top or bottom toolbar.
	 * @return void
	 */
	public function render_history_link( string $order_type, string $which ): void {
		if ( 'shop_order' !== $order_type || 'top' !== $which || ! Capabilities::current_user_can( 'run_bulk' ) || ! $this->is_available() ) {
			return;
		}
		printf(
			'<a class="shipbg-batch-history-link" href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ),
			esc_html__( 'Shipment history', 'shipbg-for-woocommerce' )
		);
	}

	/**
	 * Add batch history to the legacy orders toolbar, not to other post lists.
	 *
	 * @param string $which Top or bottom toolbar.
	 * @return void
	 */
	public function render_history_link_legacy( string $which ): void {
		$screen = get_current_screen();
		if ( $screen instanceof \WP_Screen && 'shop_order' === $screen->post_type ) {
			$this->render_history_link( 'shop_order', $which );
		}
	}

	/**
	 * Start the selected orders and stay on the orders list.
	 *
	 * @param string            $redirect_to Default redirect.
	 * @param string            $action      Chosen bulk action.
	 * @param array<int, mixed> $order_ids   Selected order IDs.
	 *
	 * @return string
	 */
	public function handle_bulk_action( string $redirect_to, string $action, array $order_ids ): string {
		if ( self::BULK_ACTION !== $action || ! Capabilities::current_user_can( 'run_bulk' ) || ! $this->is_available() ) {
			return $redirect_to;
		}

		try {
			$this->batches->start( $order_ids );
		} catch ( ApiException | \InvalidArgumentException $exception ) {
			wp_die( esc_html( $exception->getMessage() ), esc_html__( 'Shipments could not be started', 'shipbg-for-woocommerce' ), array( 'back_link' => true ) );
		}
		return $redirect_to;
	}

	/**
	 * Render the preview, one batch, or the list of recent batches.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! Capabilities::current_user_can( 'run_bulk' ) || null === $this->batches ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'shipbg-for-woocommerce' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only navigation; every change goes through the nonce-checked REST API.
		$batch_id = isset( $_GET['batch'] ) ? sanitize_text_field( wp_unslash( $_GET['batch'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$view       = '' !== $batch_id ? 'batch' : 'list';
		$batches    = array();
		$list_error = '';

		if ( 'list' === $view ) {
			try {
				$batches = $this->batches->recent( 25 );
			} catch ( ApiException $exception ) {
				$list_error = $exception->getMessage();
			}
		}

		wc_get_template(
			'admin/order-batches.php',
			array(
				'view'          => $view,
				'batches'       => $batches,
				'list_error'    => $list_error,
				'batch_id'      => $batch_id,
				'carriers'      => \ShipBG\WooCommerce\Services\CarrierService::get_supported_carriers(),
				'service_types' => \ShipBG\WooCommerce\Shipping\ServiceType::labels(),
				'list_url'      => admin_url( 'admin.php?page=' . self::MENU_SLUG ),
				'orders_url'    => self::orders_list_url(),
			),
			'',
			SHIPBG_PLUGIN_DIR . 'templates/'
		);
	}

	/**
	 * Whether orders live in the HPOS tables rather than as posts.
	 *
	 * @return bool
	 */
	private static function uses_hpos(): bool {
		return class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * The orders list the merchant came from: HPOS or the legacy post list.
	 *
	 * @return string
	 */
	public static function orders_list_url(): string {
		return self::uses_hpos() ? admin_url( 'admin.php?page=wc-orders' ) : admin_url( 'edit.php?post_type=shop_order' );
	}

	/**
	 * An order's edit screen with `%d` in place of its ID, for the batch
	 * screen to link every order without asking WordPress per order.
	 *
	 * @return string
	 */
	private function order_url_template(): string {
		return self::uses_hpos() ? admin_url( 'admin.php?page=wc-orders&action=edit&id=%d' ) : admin_url( 'post.php?post=%d&action=edit' );
	}

	/**
	 * Load the batch screen script and styles on that screen only.
	 *
	 * @param string $hook Current admin page hook.
	 *
	 * @return void
	 */
	public function enqueue_assets( string $hook ): void {
		if ( ! Capabilities::current_user_can( 'run_bulk' ) ) {
			return;
		}
		$activity   = OrderBatchActivity::pending();
		$is_history = '' !== $this->hook_suffix && $hook === $this->hook_suffix;
		if ( ! $is_history && empty( $activity ) ) {
			return;
		}

		wp_enqueue_style( 'shipbg-status', SHIPBG_PLUGIN_URL . 'assets/css/admin/status.css', array(), SHIPBG_VERSION );
		wp_enqueue_style( 'shipbg-order-batches', SHIPBG_PLUGIN_URL . 'assets/css/admin/order-batches.css', array( 'shipbg-status' ), SHIPBG_VERSION );
		wp_enqueue_style( 'shipbg-activity-corner', SHIPBG_PLUGIN_URL . 'assets/css/admin/activity-corner.css', array(), SHIPBG_VERSION );
		wp_enqueue_script( 'shipbg-activity-corner', SHIPBG_PLUGIN_URL . 'assets/js/admin/activity-corner.js', array( 'jquery' ), SHIPBG_VERSION, true );
		wp_enqueue_script( 'shipbg-order-batches', SHIPBG_PLUGIN_URL . 'assets/js/admin/order-batches.js', array( 'shipbg-activity-corner' ), SHIPBG_VERSION, true );

		wp_localize_script(
			'shipbg-order-batches',
			'shipbgOrderBatches',
			array(
				'restUrl'      => esc_url_raw( rest_url( 'shipbg/v1/order-batches' ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'pageUrl'      => admin_url( 'admin.php?page=' . self::MENU_SLUG ),
				'orderUrl'     => $this->order_url_template(),
				'pollInterval' => 4000,
				'activity'     => $activity,
				'locale'       => str_replace( '_', '-', get_user_locale() ),
				'logoUrl'      => SHIPBG_PLUGIN_URL . 'assets/images/shipbg.png',
				'carriers'     => \ShipBG\WooCommerce\Services\CarrierService::get_supported_carriers(),
				'i18n'         => array_merge(
					OrderBatchService::instructions(),
					array(
						'shipments'       => _x( 'Shipments', 'Order batch activity', 'shipbg-for-woocommerce' ),
						'cornerLabel'     => __( 'ShipBG: creating shipments', 'shipbg-for-woocommerce' ),
						'today'           => __( 'Today', 'shipbg-for-woocommerce' ),
						'checkCarrier'    => __( 'Check with the carrier', 'shipbg-for-woocommerce' ),
						/* translators: %d: number of orders. */
						'orderCount'      => __( '%d orders', 'shipbg-for-woocommerce' ),
						/* translators: 1: completed orders, 2: total orders. */
						'progress'        => __( '%1$d of %2$d', 'shipbg-for-woocommerce' ),
						/* translators: 1: ready orders, 2: total orders. */
						'readySummary'    => __( '%1$d of %2$d are ready', 'shipbg-for-woocommerce' ),
						/* translators: %d: number of orders needing attention. */
						'attention'       => __( 'Needs attention (%d)', 'shipbg-for-woocommerce' ),
						/* translators: %d: number of orders with existing shipments. */
						'skippedGroup'    => __( 'Already have a shipment (%d)', 'shipbg-for-woocommerce' ),
						'liveOrders'      => __( 'Orders', 'shipbg-for-woocommerce' ),
						/* translators: %d: number of ready orders. */
						'readyGroup'      => __( 'Ready (%d)', 'shipbg-for-woocommerce' ),
						'creating'        => __( 'Creating shipments', 'shipbg-for-woocommerce' ),
						'done'            => __( 'Done', 'shipbg-for-woocommerce' ),
						'close'           => __( 'Close', 'shipbg-for-woocommerce' ),
						'collapse'        => __( 'Collapse', 'shipbg-for-woocommerce' ),
						'dismiss'         => _x( 'Dismiss', 'Activity corner', 'shipbg-for-woocommerce' ),
						'dismissed'       => __( 'Hidden. You can find it in Shipment history.', 'shipbg-for-woocommerce' ),
						'undo'            => __( 'Undo', 'shipbg-for-woocommerce' ),
						'history'         => __( 'All history', 'shipbg-for-woocommerce' ),
						'already'         => __( 'Already have a shipment', 'shipbg-for-woocommerce' ),
						'loading'         => __( 'Checking shipments…', 'shipbg-for-woocommerce' ),
						'oneProblem'      => __( '1 order needs attention', 'shipbg-for-woocommerce' ),
						/* translators: %d: number of problems. */
						'problems'        => __( '%d orders need attention', 'shipbg-for-woocommerce' ),
						/* translators: 1: ready, 2: needing a fix, 3: failed. */
						'finishedSummary' => __( '✓ %1$d ready · ⚠ %2$d to fix · ✕ %3$d failed', 'shipbg-for-woocommerce' ),
						/* translators: %d: number of labels. */
						'print'           => __( 'Print %d labels', 'shipbg-for-woocommerce' ),
						/* translators: 1: number of labels, 2: paper size. */
						'printSize'       => __( 'Print %1$d · %2$s', 'shipbg-for-woocommerce' ),
						'statuses'        => array(
							'pending'    => __( 'Waiting', 'shipbg-for-woocommerce' ),
							'processing' => __( 'Processing', 'shipbg-for-woocommerce' ),
							'ready'      => __( 'Ready', 'shipbg-for-woocommerce' ),
							'needs_fix'  => __( 'Needs a fix', 'shipbg-for-woocommerce' ),
							'failed'     => __( 'Failed', 'shipbg-for-woocommerce' ),
							'skipped'    => __( 'Skipped', 'shipbg-for-woocommerce' ),
						),
						'batchStatuses'   => array(
							'running'   => __( 'Processing', 'shipbg-for-woocommerce' ),
							'completed' => __( 'Finished', 'shipbg-for-woocommerce' ),
							'failed'    => __( 'Finished without shipments', 'shipbg-for-woocommerce' ),
						),
						/* translators: 1: finished orders, 2: total orders, 3: ready, 4: needing a fix, 5: failed, 6: skipped. */
						'summary'         => __( '%1$d / %2$d · %3$d ready · %4$d to fix · %5$d failed · %6$d skipped', 'shipbg-for-woocommerce' ),
						/* translators: %s: batch number. */
						'batchTitle'      => __( 'Batch %s', 'shipbg-for-woocommerce' ),
						'order'           => __( 'Order', 'shipbg-for-woocommerce' ),
						'carrier'         => __( 'Carrier', 'shipbg-for-woocommerce' ),
						'result'          => __( 'Result', 'shipbg-for-woocommerce' ),
						'reason'          => __( 'Reason', 'shipbg-for-woocommerce' ),
						'action'          => __( 'Action', 'shipbg-for-woocommerce' ),
						'tracking'        => __( 'Tracking number', 'shipbg-for-woocommerce' ),
						'fix'             => __( 'Fix in the order →', 'shipbg-for-woocommerce' ),
						'open'            => __( 'Open →', 'shipbg-for-woocommerce' ),
						'retry'           => __( 'Try again', 'shipbg-for-woocommerce' ),
						'retryNone'       => __( 'Select the orders to send again.', 'shipbg-for-woocommerce' ),
						'documents'       => __( 'Documents', 'shipbg-for-woocommerce' ),
						'documentsWait'   => __( 'The documents are being prepared…', 'shipbg-for-woocommerce' ),
						'documentsNone'   => __( 'No labels to print in this batch.', 'shipbg-for-woocommerce' ),
						/* translators: 1: paper name, 2: number of label pages. */
						'labels'          => __( 'Labels %1$s (%2$d pages)', 'shipbg-for-woocommerce' ),
						'packingList'     => __( 'Packing list', 'shipbg-for-woocommerce' ),
						/* translators: 1: order number, 2: reason. */
						'problem'         => __( 'Order %1$s is missing from the labels: %2$s', 'shipbg-for-woocommerce' ),
						'starting'        => __( 'Starting the batch…', 'shipbg-for-woocommerce' ),
						'loadError'       => __( 'ShipBG could not return the batch:', 'shipbg-for-woocommerce' ),
					)
				),
			)
		);
	}
}
