<?php
/**
 * Plugin file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use ShipBG\WooCommerce\Admin\BulkOperationsPage;
use ShipBG\WooCommerce\Admin\DeactivationPage;
use ShipBG\WooCommerce\Admin\OrderBatchesPage;
use ShipBG\WooCommerce\Admin\OrderBulkActions;
use ShipBG\WooCommerce\Admin\PricingRulesPage;
use ShipBG\WooCommerce\Admin\CarrierRoutingPage;
use ShipBG\WooCommerce\Admin\CheckoutFieldsNotice;
use ShipBG\WooCommerce\Admin\DismissibleNotices;
use ShipBG\WooCommerce\Admin\OrderMetaBox;
use ShipBG\WooCommerce\Admin\ProductCustomsFields;
use ShipBG\WooCommerce\Admin\OrderServiceOptions;
use ShipBG\WooCommerce\Admin\ShippingCalculationNotice;
use ShipBG\WooCommerce\Admin\ShippingZoneSetup;
use ShipBG\WooCommerce\Admin\SenderSettings;
use ShipBG\WooCommerce\Admin\Settings;
use ShipBG\WooCommerce\Admin\SetupWizard;
use ShipBG\WooCommerce\Admin\WebhookDeliveryNotice;
use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\Emails\TrackingEmail;
use ShipBG\WooCommerce\API\Endpoints\CarriersEndpoint;
use ShipBG\WooCommerce\API\Endpoints\OrderBatchesEndpoint;
use ShipBG\WooCommerce\API\Endpoints\ConciergeEndpoint;
use ShipBG\WooCommerce\API\Endpoints\OrderAddressEndpoint;
use ShipBG\WooCommerce\API\Endpoints\ShipmentFieldOptionsEndpoint;
use ShipBG\WooCommerce\API\Endpoints\ReturnEndpoint;
use ShipBG\WooCommerce\API\Endpoints\OrderShipmentsEndpoint;
use ShipBG\WooCommerce\API\Endpoints\ConnectCallbackEndpoint;
use ShipBG\WooCommerce\API\Endpoints\ConnectEndpoint;
use ShipBG\WooCommerce\API\Endpoints\ConnectStartEndpoint;
use ShipBG\WooCommerce\API\Endpoints\DisconnectEndpoint;
use ShipBG\WooCommerce\API\Endpoints\GeocodeEndpoint;
use ShipBG\WooCommerce\API\Endpoints\HealthEndpoint;
use ShipBG\WooCommerce\API\Endpoints\LabelEndpoint;
use ShipBG\WooCommerce\API\Endpoints\AddressNormalizeEndpoint;
use ShipBG\WooCommerce\API\Endpoints\PickupPointsEndpoint;
use ShipBG\WooCommerce\API\Endpoints\ProvisionEndpoint;
use ShipBG\WooCommerce\API\Endpoints\RatesEndpoint;
use ShipBG\WooCommerce\API\Endpoints\ShipmentsEndpoint;
use ShipBG\WooCommerce\API\Endpoints\CheckoutFieldsEndpoint;
use ShipBG\WooCommerce\API\Endpoints\ShippingZoneEndpoint;
use ShipBG\WooCommerce\API\Endpoints\TrackingEndpoint;
use ShipBG\WooCommerce\API\Endpoints\TrackingRefreshEndpoint;
use ShipBG\WooCommerce\API\Endpoints\WizardEndpoint;
use ShipBG\WooCommerce\API\Endpoints\OnboardingEndpoint;
use ShipBG\WooCommerce\Webhooks\WebhookEndpoint;
use ShipBG\WooCommerce\Blocks\ShipBGBlocksExtend;
use ShipBG\WooCommerce\Blocks\ShipBGBlocksIntegration;
use ShipBG\WooCommerce\Compatibility\Checkout\FunnelKitAdapter;
use ShipBG\WooCommerce\Frontend\AddressNormalizerEnqueue;
use ShipBG\WooCommerce\Frontend\TrackingDisplay;
use ShipBG\WooCommerce\Frontend\ShippingDetailsDisplay;
use ShipBG\WooCommerce\Privacy\PrivacyHandler;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierOptionDefaults;
use ShipBG\WooCommerce\Services\IntegrationFeatures;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\OrderAddressService;
use ShipBG\WooCommerce\Services\OrderBatchService;
use ShipBG\WooCommerce\Services\OrderShipmentService;
use ShipBG\WooCommerce\Services\ShipmentService;
use ShipBG\WooCommerce\Services\TrackingService;
use ShipBG\WooCommerce\Services\WebhookService;
use ShipBG\WooCommerce\Webhooks\WebhookProcessor;
use ShipBG\WooCommerce\Shipping\ClassicCheckoutHandler;
use ShipBG\WooCommerce\Shipping\CODHandler;
use ShipBG\WooCommerce\Shipping\FallbackRateCarriers;
use ShipBG\WooCommerce\Shipping\OptimizedAssetsLoader;
use ShipBG\WooCommerce\Shipping\OptimizedCheckoutPresentation;
use ShipBG\WooCommerce\Shipping\OptimizedFieldsMutator;
use ShipBG\WooCommerce\Shipping\OptimizedSubFormRenderer;
use ShipBG\WooCommerce\Shipping\OrderIntegration;
use ShipBG\WooCommerce\Shipping\PickupRateRows;
use ShipBG\WooCommerce\Shipping\RateRowRenderer;
use ShipBG\WooCommerce\Shipping\ShipBGShippingMethod;
/**
 * Plugin singleton class.
 */
class Plugin {

	/**
	 * Maximum age (seconds) of a session-cached shipping rate before WooCommerce
	 * is forced to re-quote. Bounds how long an externally-changed price (a
	 * backend pricing rule, a carrier reprice) can stay stale for a customer who
	 * sits on checkout without changing anything. Any cart/address/payment/pickup
	 * change re-quotes immediately regardless.
	 *
	 * @var int
	 */
	private const RATE_CACHE_TTL_SECONDS = 30;

	/**
	 * Per-request token that, when set, forces the next shipping calculation to
	 * bypass the rate cache. Set at order placement so the charged price is a
	 * live quote. Stable within the request so a single placement re-quotes once.
	 *
	 * @var string
	 */
	private static $force_fresh_token = '';

	/**
	 * Instance
	 *
	 * @var Plugin
	 */
	private static $instance = null;

	/**
	 * The order batch service, built on first use; null when not connected.
	 *
	 * @var OrderBatchService|null|false False until built.
	 */
	private $order_batches = false;

	/**
	 * Get instance
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		$this->check_dependencies();
		$this->init_hooks();
	}

	/**
	 * Check WooCommerce dependency
	 *
	 * @return void
	 */
	private function check_dependencies() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'missing_woocommerce_notice' ) );
			add_action( 'admin_init', array( $this, 'deactivate_plugin' ) );

			return;
		}
	}

	/**
	 * Display missing WooCommerce notice
	 *
	 * @return void
	 */
	public function missing_woocommerce_notice() {
		?>
		<div class="notice notice-error is-dismissible">
			<p>
				<?php
				esc_html_e(
					'ShipBG for WooCommerce requires WooCommerce to be installed and activated.',
					'shipbg-for-woocommerce'
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Deactivate plugin if WooCommerce is missing
	 *
	 * @return void
	 */
	public function deactivate_plugin() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			deactivate_plugins( SHIPBG_PLUGIN_BASENAME );
		}
	}

	/**
	 * Initialize hooks
	 *
	 * @return void
	 */
	private function init_hooks() {
		( new DeactivationPage() )->register_hooks();

		// Register shipping method early so WooCommerce discovers it in zones.
		add_filter( 'woocommerce_shipping_methods', array( ShipBGShippingMethod::class, 'register_shipping_method' ) );
		// The authoritative shipping-item meta writer lives in ClassicCheckoutHandler
		// (priority 20, uses update_meta_data). A second callback here would create
		// duplicate meta rows, so it was intentionally removed.

		// Register tracking email class with WooCommerce.
		add_filter( 'woocommerce_email_classes', array( $this, 'register_tracking_email' ) );
		add_filter( 'woocommerce_prepare_email_for_preview', array( TrackingEmail::class, 'prepare_preview' ) );

		// Trigger tracking email when a label is generated.
		add_action( 'shipbg_label_generated', array( $this, 'trigger_tracking_email' ), 20, 3 );

		// Include the selected payment method in the shipping package hash.
		// When the customer switches to/from COD, the hash changes, forcing
		// WooCommerce to recalculate shipping rates with the correct COD context.
		// Without this, cached rates persist and carriers that forbid COD still appear.
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'add_payment_method_to_packages' ) );

		// Hard freshness guarantee at order placement: the shipping cost the
		// customer is actually CHARGED must be a live quote, never a cached one.
		// These hooks fire at the start of order processing (classic + Blocks /
		// Store API) BEFORE the final totals are recalculated, so flagging a
		// forced re-quote here makes that placement-time calculation bypass the
		// TTL cache. Covers an admin pricing-rule change or a carrier reprice
		// landing in the seconds between the last quote and checkout submit.
		add_action( 'woocommerce_checkout_process', array( $this, 'force_fresh_rates_for_checkout' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'force_fresh_rates_for_checkout' ) );

		// REST API routes are registered regardless of WooCommerce availability
		// because rest_api_init fires after plugins_loaded when WC is already loaded.
		add_filter( 'woocommerce_get_settings_pages', array( $this, 'register_settings_page' ) );
		add_filter( 'application_password_is_api_request', array( $this, 'handle_application_password_is_api_request' ), PHP_INT_MAX );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// On disconnect, the AuthService clears auth tokens. We also wipe the
		// account-tied wizard + carrier state so reconnecting starts from a clean
		// slate instead of inheriting the previous merchant's onboarding flags.
		add_action( 'shipbg_disconnected', array( $this, 'on_disconnected' ) );

		// Hourly cron runs a backend health probe and caches the result in the
		// shipbg_api_health transient. Admin notices read that transient to show
		// an API-down banner when the backend is unreachable. The schedule is
		// registered in Activator; this is just the listener that does the work.
		// A failed probe schedules shipbg_health_retry every five minutes until
		// a probe succeeds, so a recovered API clears the banner without
		// waiting for the next hourly run (#351).
		add_action( 'shipbg_hourly_health_check', array( $this, 'run_health_check' ) );
		add_action( 'shipbg_health_retry', array( $this, 'run_health_check' ) );

		// Admin-side surfacing: warn merchants when the backend is down.
		add_action( 'admin_notices', array( $this, 'maybe_show_health_notice' ) );

		// WooCommerce may not be loaded yet at this point (alphabetical plugin loading).
		// Register hooks unconditionally; callbacks check for WC availability themselves.
		// Text domain loading is handled automatically by WordPress since 4.6 for plugins hosted on WordPress.org.
		add_action( 'init', array( $this, 'init' ) );

		// Stores saved fallback rates for delivery types a carrier does not
		// offer (BoxNow address, PostOne/Direx pickup) before #435; delete them once.
		add_action( 'init', array( FallbackRateCarriers::class, 'delete_unsupported_saved_rates' ) );
		add_action( 'before_woocommerce_init', array( $this, 'declare_wc_compatibility' ) );

		// Register Store API extension (update callback + endpoint data) on every request.
		// This must happen on woocommerce_blocks_loaded (not only during checkout block rendering)
		// so the 'shipbg' namespace exists when extensionCartUpdate POSTs to /wc/store/v1/cart/extensions.
		//
		// WooCommerce fires `woocommerce_blocks_loaded` from its Blocks package on
		// `plugins_loaded` priority 10 (Packages::on_init), but this plugin boots on
		// `plugins_loaded` priority 20 — so by the time we get here the action has
		// ALREADY fired and a plain add_action() would never run. Register inline when
		// it has already fired; otherwise hook it for the (CLI/edge) case where it hasn't.
		$register_store_api_extension = static function () {
			( new ShipBGBlocksExtend() )->register();
		};

		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$register_store_api_extension();
		} else {
			add_action( 'woocommerce_blocks_loaded', $register_store_api_extension );
		}

		// Register the blocks checkout integration only after WooCommerce Blocks has loaded.
		// Using add_action defers autoloading until the hook fires, avoiding a fatal error
		// when IntegrationInterface is not yet available at plugin boot time.
		add_action(
			'woocommerce_blocks_checkout_block_registration',
			static function ( $registry ) {
				if ( interface_exists( 'Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface' ) ) {
					$registry->register( new ShipBGBlocksIntegration() );
				}
			},
			10,
			1
		);
	}

	/**
	 * Prevent HTTP Basic Auth credentials from being interpreted as WordPress
	 * Application Passwords on ShipBG REST requests.
	 *
	 * Password-protected staging environments send their HTTP Basic Auth header
	 * to WordPress after the web server has accepted it. WordPress otherwise
	 * treats those credentials as an Application Password and can reject the
	 * request before ShipBG's own REST permission callback runs.
	 *
	 * @internal
	 *
	 * @param bool $is_api_request Whether the current request should use Application Password authentication.
	 * @return bool
	 */
	public function handle_application_password_is_api_request( $is_api_request ): bool {
		if ( ! $is_api_request ) {
			return false;
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? wp_unslash( $_SERVER['REQUEST_URI'] )
			: '';

		if ( '' === $request_uri ) {
			return true;
		}

		$rest_prefix = '/' . trim( rest_get_url_prefix(), '/' ) . '/shipbg/v1';
		$path        = wp_parse_url( $request_uri, PHP_URL_PATH );
		$is_shipbg   = is_string( $path ) && 1 === preg_match(
			'#' . preg_quote( $rest_prefix, '#' ) . '(?:/|$)#',
			$path
		);

		if ( ! $is_shipbg ) {
			$query = wp_parse_url( $request_uri, PHP_URL_QUERY );
			if ( is_string( $query ) ) {
				$query_args = array();
				wp_parse_str( $query, $query_args );
				$rest_route = isset( $query_args['rest_route'] ) && is_string( $query_args['rest_route'] )
					? untrailingslashit( $query_args['rest_route'] )
					: '';
				$is_shipbg  = '/shipbg/v1' === $rest_route || 0 === strpos( $rest_route, '/shipbg/v1/' );
			}
		}

		if ( ! $is_shipbg ) {
			return true;
		}

		$remote_user = isset( $_SERVER['REMOTE_USER'] ) && is_string( $_SERVER['REMOTE_USER'] )
			? wp_unslash( $_SERVER['REMOTE_USER'] )
			: '';
		$auth_type   = isset( $_SERVER['AUTH_TYPE'] ) && is_string( $_SERVER['AUTH_TYPE'] )
			? wp_unslash( $_SERVER['AUTH_TYPE'] )
			: '';

		return ! ( '' !== $remote_user && 0 === strcasecmp( 'Basic', $auth_type ) );
	}

	/**
	 * Initialize plugin
	 *
	 * @return void
	 */
	public function init() {
		// WooCommerce must be available for plugin functionality.
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// Plugin initialization logic.
		$classic_checkout = new ClassicCheckoutHandler();
		$cod_handler      = new CODHandler();
		new PrivacyHandler();

		// Sender settings (needed for admin + REST context).
		$sender_settings = new SenderSettings();

		// Bulk operations: REST routes (kept) + WC orders list integration (new).
		$client       = $this->get_api_client();
		$shipment_svc = $client ? new ShipmentService( $client, $sender_settings ) : null;
		$bulk_ops     = new BulkOperationsPage( $client, $shipment_svc );
		$bulk_ops->register_rest_routes_hook();

		$order_bulk_actions = new OrderBulkActions();
		$order_bulk_actions->init_hooks();

		// Order batches: bulk action, preview and the "ShipBG batches" screen (#379).
		( new OrderBatchesPage( $this->order_batches() ) )->init_hooks();

		// Pricing rules admin page + REST routes.
		$pricing_rules = new PricingRulesPage( $client );
		$pricing_rules->init_hooks();

		// Carrier routing admin page + REST routes.
		$carrier_routing = new CarrierRoutingPage( $client );
		$carrier_routing->init_hooks();

		// Frontend tracking display.
		if ( $client ) {
			$tracking_service = new TrackingService( $client );
			$tracking_display = new TrackingDisplay( $tracking_service );
			$tracking_display->init();
		}

		// Inbound webhook receiver: attach the event handlers so backend pushes
		// (tracking.updated, shipment.status_changed, label.ready, …) actually
		// mutate the matching WooCommerce order. Wired on every request because
		// the receiver route is a public POST, not an admin screen. The tracking
		// handler needs an API client to pull fresh events; the others don't.
		$webhook_tracking_service = $client ? new TrackingService( $client ) : null;
		( new WebhookProcessor( $webhook_tracking_service ) )->init();

		// Auto-provision the backend→store webhook subscription the moment the
		// merchant connects (no manual step), and tear it down on disconnect.
		add_action( 'shipbg_connected', array( $this, 'register_webhook_subscription' ) );

		// Frontend shipping details display (carrier, pickup point, tracking code).
		$shipping_details_display = new ShippingDetailsDisplay();
		$shipping_details_display->init();

		// Classic-checkout AI address normalization — gated by the merchant's
		// shipbg_ai_checkout_enabled toggle and the AddressNormalizationService::is_checkout_enabled() check.
		$address_normalizer_enqueue = new AddressNormalizerEnqueue();
		$address_normalizer_enqueue->init();

		// Order integration (shipment lifecycle events).
		$order_integration = new OrderIntegration();
		$order_integration->init_hooks();

		$carrier_service = $client ? new CarrierService( $client ) : null;

		// Order admin meta box (admin only).
		if ( is_admin() && $carrier_service ) {
			$order_meta_box = new OrderMetaBox( $sender_settings, $carrier_service );
			$order_meta_box->init_hooks();
			( new OrderServiceOptions() )->init_hooks();
		}

		// Checkout fields notice — detects disabled/hidden required fields and warns admin.
		$checkout_fields_notice = new CheckoutFieldsNotice( $carrier_service );
		$checkout_fields_notice->init_hooks();

		// Merchant-owned customs metadata is stored on products and snapshotted
		// onto order items so later shipment creation does not depend on mutable products.
		( new ProductCustomsFields() )->init_hooks();

		/**
		 * Filters whether ShipBG renders its own checkout UI (field mutation,
		 * sub-form, rate-row restyle, assets). A theme that supplies its own
		 * checkout markup can return false to consume the data layer (rates,
		 * pickup points, session sync, order meta) without the plugin's UI.
		 *
		 * @param bool $render Default true.
		 */
		if ( \apply_filters( 'shipbg_render_checkout_ui', true ) ) {
			$checkout_features = new IntegrationFeatures( $client );
			( new FunnelKitAdapter() )->init_hooks();
			( new OptimizedFieldsMutator( $checkout_features ) )->init_hooks();
			( new OptimizedCheckoutPresentation() )->init_hooks();
			( new OptimizedSubFormRenderer( $checkout_features ) )->init_hooks();
			( new RateRowRenderer() )->init_hooks();
			( new OptimizedAssetsLoader() )->init_hooks();
		}
		( new PickupRateRows() )->init_hooks();
		$shipping_zone_setup = new ShippingZoneSetup();
		$shipping_zone_setup->init_hooks();

		// Requires a deterministic WC default customer location for initial checkout rates.
		$shipping_calculation_notice = new ShippingCalculationNotice();
		$shipping_calculation_notice->init_hooks();

		// Warns when ShipBG cannot deliver webhooks to this store (local/HTTP-only
		// site URL), which silently stops tracking and status updates.
		( new WebhookDeliveryNotice() )->init_hooks();

		// Shared persistent-dismiss handler for advisory admin notices.
		DismissibleNotices::register_ajax();

		// Setup wizard — runs in admin only.
		if ( is_admin() ) {
			$setup_wizard = new SetupWizard();
			$setup_wizard->init_hooks();
		}
	}

	/**
	 * Register ShipBG settings page with WooCommerce.
	 *
	 * Adds the ShipBG WC_Settings_Page so the Carriers section appears
	 * under WooCommerce → Settings → ShipBG.
	 *
	 * @param  array<int, \WC_Settings_Page> $pages  Registered settings pages.
	 * @return array<int, \WC_Settings_Page>
	 */
	public function register_settings_page( array $pages ): array {
		$pages[] = new Settings();

		return $pages;
	}

	/**
	 * Register REST API routes.
	 *
	 * Registers all ShipBG REST API endpoints under the shipbg/v1 namespace.
	 *
	 * @return void
	 */
	public function register_rest_routes() {
		$endpoints = array(
			new ConnectEndpoint(),
			new DisconnectEndpoint(),
			new ConnectStartEndpoint(),
			new ConnectCallbackEndpoint(),
			new GeocodeEndpoint(),
			new HealthEndpoint(),
			new PickupPointsEndpoint(),
			new AddressNormalizeEndpoint(),
			new ProvisionEndpoint(),
			new RatesEndpoint(),
			new ShipmentsEndpoint(),
			new ReturnEndpoint(),
			new LabelEndpoint(),
			new TrackingEndpoint(),
			new TrackingRefreshEndpoint(),
			new ShippingZoneEndpoint(),
			new CheckoutFieldsEndpoint(),
			new WebhookEndpoint(),
			new WizardEndpoint(),
			new OnboardingEndpoint(),
			new ConciergeEndpoint(),
		);

		$client                  = $this->get_api_client();
		$carrier_option_defaults = null;
		if ( $client ) {
			$carrier_service         = new CarrierService( $client );
			$endpoints[]             = new CarriersEndpoint( $carrier_service );
			$carrier_option_defaults = new CarrierOptionDefaults( $carrier_service );
		}

		$sender_settings        = new SenderSettings();
		$order_address_service  = new OrderAddressService();
		$order_shipment_service = new OrderShipmentService( $sender_settings, $order_address_service, $carrier_option_defaults );
		// The metabox asks the batches before creating for an order a batch owns.
		$order_batches = $this->order_batches();
		$endpoints[]   = new OrderShipmentsEndpoint( $order_shipment_service, $order_batches );

		if ( null !== $order_batches ) {
			$endpoints[] = new OrderBatchesEndpoint( $order_batches );
		}

		$endpoints[] = new OrderAddressEndpoint( $order_address_service );
		$endpoints[] = new ShipmentFieldOptionsEndpoint();

		foreach ( $endpoints as $endpoint ) {
			$endpoint->register_routes();
		}
	}

	/**
	 * Declare WooCommerce feature compatibility
	 *
	 * Declares compatibility with:
	 * - High-Performance Order Storage (HPOS / Custom Order Tables)
	 * - Cart & Checkout Blocks
	 *
	 * WooCommerce CRUD Patterns (for all future tasks):
	 * - Get order meta: $order->get_meta('key')
	 * - Update order meta: $order->update_meta_data('key', 'value')
	 * - Save changes: $order->save()
	 * - Delete order meta: $order->delete_meta_data('key')
	 *
	 * FORBIDDEN patterns (legacy, incompatible with HPOS):
	 * - get_post_meta($order_id, 'key')
	 * - update_post_meta($order_id, 'key', 'value')
	 * - delete_post_meta($order_id, 'key')
	 * - Direct $wpdb queries on wp_posts/wp_postmeta for orders
	 *
	 * @return void
	 */
	public function declare_wc_compatibility() {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return;
		}

		// Declare HPOS (Custom Order Tables) compatibility.
		FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			SHIPBG_PLUGIN_FILE,
			true
		);

		// Declare Cart & Checkout Blocks compatibility.
		FeaturesUtil::declare_compatibility(
			'cart_checkout_blocks',
			SHIPBG_PLUGIN_FILE,
			true
		);
	}

	/**
	 * Fold ShipBG's checkout-selection state into each shipping package.
	 *
	 * WooCommerce caches shipping rates keyed by a hash of the package, and
	 * re-runs `calculate_shipping()` only when that hash changes. The package
	 * does NOT include the things that must trigger a fresh ShipBG quote — the
	 * chosen payment method (COD vs not) and the customer's pickup-point /
	 * delivery-type selection — all of which live in the WC session.
	 *
	 * We previously stamped `microtime()` to defeat the cache entirely. That
	 * forced a backend quote on EVERY package build (twice per checkout update,
	 * plus on every render/fragment-refresh context), which both hammered the
	 * carrier APIs and, because those extra contexts carry the default/stale
	 * payment method, occasionally produced a noCOD quote that flickered Econt
	 * back in while COD was selected.
	 *
	 * Instead we derive a DETERMINISTIC state token from exactly the session
	 * values that should bust the cache. The hash changes only when the customer
	 * genuinely changes payment or pickup selection, so WC re-quotes once per
	 * real change and serves cached rates for redundant builds (cart contents +
	 * destination are already in the package hash, so address/quantity/COD-amount
	 * changes still bust it natively).
	 *
	 * @param  array<int, array<string, mixed>> $packages  Shipping packages.
	 * @return array<int, array<string, mixed>>
	 */
	public function add_payment_method_to_packages( array $packages ): array {
		$payment_method  = '';
		$selection_state = '';

		if ( function_exists( 'WC' ) ) {
			$wc = WC();
			if ( isset( $wc->session ) ) {
				$payment_method  = (string) $wc->session->get( 'chosen_payment_method', '' );
				$selection_state = self::checkout_selection_state( $wc->session );
			}
		}

		// Freshness bound. The selection state alone would let a session-cached
		// rate go stale if pricing changes OUTSIDE WooCommerce's knowledge — an
		// admin adds a ShipBG pricing rule, or the carrier reprices — because WC
		// only re-quotes when the package hash changes. A coarse time bucket
		// forces a re-quote at most RATE_CACHE_TTL_SECONDS after the last one, so
		// an external price change surfaces within that bound (immediately for a
		// fresh session, and instantly whenever the customer changes cart /
		// address / payment / pickup, which bust the hash natively). Unlike the
		// old microtime() stamp this is STABLE within the window, so a single
		// checkout update still triggers exactly one quote, not one per build.
		// At order placement we force a live quote (see force_fresh_rates_for_checkout);
		// otherwise the rate is cached up to RATE_CACHE_TTL_SECONDS.
		$rate_bucket = '' !== self::$force_fresh_token
			? self::$force_fresh_token
			: (string) (int) floor( time() / self::RATE_CACHE_TTL_SECONDS );

		foreach ( $packages as &$package ) {
			$package['shipbg_payment_method']  = $payment_method;
			$package['shipbg_selection_state'] = $selection_state;
			$package['shipbg_rate_bucket']     = $rate_bucket;
		}

		return $packages;
	}

	/**
	 * Flag the current request so the next shipping calculation bypasses the
	 * rate cache and re-quotes live. Hooked at order placement (classic + Store
	 * API) so the charged shipping cost is never a stale cached value. The token
	 * is generated once per request and stays stable, so the placement's totals
	 * recalculation triggers exactly one fresh quote.
	 *
	 * @return void
	 */
	public function force_fresh_rates_for_checkout(): void {
		if ( '' === self::$force_fresh_token ) {
			self::$force_fresh_token = uniqid( 'shipbg_fresh_', true );
		}
	}

	/**
	 * Build a deterministic token from the session selection state that should
	 * trigger a fresh shipping quote (chosen payment method, the picked
	 * pickup-point id for both classic + blocks checkout, and the delivery
	 * type). Same selection => same token => WC serves cached rates instead of
	 * re-quoting the carrier APIs on every package build.
	 *
	 * @param  object $session  WooCommerce session (anything exposing get()).
	 * @return string
	 */
	private static function checkout_selection_state( $session ): string {
		$parts = array();

		foreach ( array( 'chosen_payment_method', 'shipbg_selected_option_id', 'shipbg_carrier_point_id', 'shipbg_delivery_type' ) as $key ) {
			$value   = $session->get( $key, '' );
			$parts[] = $key . '=' . ( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) );
		}

		// Blocks checkout stores the picked point as an array under a different key.
		$blocks_point = $session->get( 'shipbg_selected_pickup_point', null );
		if ( is_array( $blocks_point ) ) {
			$parts[] = 'blocks_point=' . ( isset( $blocks_point['carrier_point_id'] ) ? (string) $blocks_point['carrier_point_id'] : '' );
		}

		return md5( implode( '|', $parts ) );
	}

	/**
	 * Register the ShipBG tracking email with WooCommerce.
	 *
	 * @param array<string, \WC_Email> $email_classes Registered email classes.
	 *
	 * @return array<string, \WC_Email>
	 */
	public function register_tracking_email( array $email_classes ): array {
		$email_classes['ShipBG_Tracking_Email'] = new TrackingEmail();

		return $email_classes;
	}

	/**
	 * Trigger tracking email on label generation.
	 *
	 * @param array<string, mixed> $shipment    Shipment data from ShipBG API.
	 * @param \WC_Order            $order       The WooCommerce order.
	 * @param string               $shipment_id The ShipBG shipment UUID.
	 *
	 * @return void
	 */
	public function trigger_tracking_email( $shipment, $order, $shipment_id = '' ) {

		if ( ! function_exists( 'WC' ) || ! is_object( WC() ) || ! method_exists( WC(), 'mailer' ) ) {
			return;
		}

		$mailer = WC()->mailer();
		$emails = $mailer->get_emails();

		if ( isset( $emails['ShipBG_Tracking_Email'] ) ) {
			$emails['ShipBG_Tracking_Email']->trigger( $shipment, $order, $shipment_id );
		}
	}

	/**
	 * The one order batch service the admin screen and the REST routes share.
	 *
	 * Batches build each order's request with the metabox's service, so the
	 * same order reaches the carrier the same way from either surface.
	 *
	 * @return OrderBatchService|null Null when the plugin is not connected.
	 */
	private function order_batches(): ?OrderBatchService {
		if ( false === $this->order_batches ) {
			$client = $this->get_api_client();
			if ( null === $client ) {
				$this->order_batches = null;
			} else {
				$sender_settings     = new SenderSettings();
				$this->order_batches = new OrderBatchService(
					$client,
					new ShipmentService( $client, $sender_settings ),
					new OrderShipmentService( $sender_settings, new OrderAddressService(), new CarrierOptionDefaults( new CarrierService( $client ) ) )
				);
			}
		}

		return $this->order_batches;
	}

	/**
	 * Get a configured API client instance.
	 *
	 * Returns null if no API token is configured (plugin not connected).
	 *
	 * @since 1.0.0
	 *
	 * @return Client|null
	 */
	private function get_api_client() {
		$auth    = new AuthService();
		$token   = $auth->get_token();
		$api_url = self::get_api_url();

		if ( empty( $token ) || '' === $api_url ) {
			return null;
		}

		return new Client( $api_url, $token );
	}

	/**
	 * Get the configured ShipBG API URL.
	 *
	 * Resolution cascade:
	 *   1. `SHIPBG_API_URL` constant (set in wp-config.php for per-environment overrides).
	 *   2. Default `https://shipbg.com/api/v1`.
	 *   3. `shipbg_api_url` filter applies last as a developer escape hatch.
	 *
	 * @return string API base URL without trailing slash.
	 */
	public static function get_api_url(): string {
		$url = 'https://shipbg.com/api/v1';

		if ( defined( 'SHIPBG_API_URL' ) && is_string( SHIPBG_API_URL ) && '' !== SHIPBG_API_URL ) {
			$url = (string) SHIPBG_API_URL;
		}

		/**
		 * Filters the resolved ShipBG API base URL.
		 *
		 * Applies after the constant/default resolution so developers can
		 * override either source. Use this in tests or environment-specific
		 * mu-plugins.
		 *
		 * @since 1.0.0
		 *
		 * @param  string  $url  Resolved API base URL.
		 */
		$url = (string) apply_filters( 'shipbg_api_url', $url );

		return '' === $url ? '' : rtrim( $url, '/' );
	}

	/**
	 * Describe where the active API URL came from.
	 *
	 * Used by the admin Connection screen so developers can confirm at a
	 * glance whether the endpoint is constant-, filter-, or default-sourced.
	 *
	 * @return string One of `constant`, `filter`, or `default`.
	 */
	public static function get_api_url_source(): string {
		if ( defined( 'SHIPBG_API_URL' ) && is_string( SHIPBG_API_URL ) && '' !== SHIPBG_API_URL ) {
			return 'constant';
		}

		$default  = 'https://shipbg.com/api/v1';
		$filtered = (string) apply_filters( 'shipbg_api_url', $default );

		if ( rtrim( $filtered, '/' ) !== rtrim( $default, '/' ) ) {
			return 'filter';
		}

		return 'default';
	}

	/**
	 * Wipe account-tied state on disconnect.
	 *
	 * Auth tokens are cleared by AuthService::disconnect() itself. This handler
	 * removes everything else that belongs to the specific ShipBG merchant
	 * account just disconnected — wizard progress, webhook secret, and Econt
	 * account settings. Plugin-level preferences not tied to a specific account
	 * (package defaults, map provider, API URL) are intentionally preserved so
	 * the merchant can reconnect without redoing global configuration.
	 *
	 * @since 1.0.0
	 */
	public function on_disconnected(): void {
		$account_tied_options = array(
			'shipbg_setup_wizard_completed',
			'shipbg_wizard_step',
			'shipbg_wizard_selected_carriers',
			// Setting removed from General settings; clear what older installs saved.
			'shipbg_pickup_point_countries',
			'shipbg_shipping_zone_setup_done',
			'shipbg_econt_settings',
			'shipbg_webhook_secret',
			'shipbg_webhook_id',
			'shipbg_webhook_site_url',
			// Describes a connection that no longer exists; leaving it would keep
			// warning about undelivered tracking updates for a disconnected
			// store, and only a successful re-registration clears it (#213).
			WebhookService::OPTION_REGISTRATION_FAILURE,
		);

		foreach ( $account_tied_options as $option ) {
			delete_option( $option );
		}

		// Health probe is account-scoped (it uses the merchant's token).
		delete_transient( 'shipbg_api_health' );
		wp_clear_scheduled_hook( 'shipbg_health_retry' );
	}

	/**
	 * Auto-provision the inbound webhook subscription on connect.
	 *
	 * Fires on the `shipbg_connected` action. AuthService stores the token
	 * before firing it, so by now a fresh API client authenticates — this is
	 * what makes registration land on the *first* connect without a second
	 * page load. WebhookService::on_connected() handles the "already
	 * registered" and "site URL changed" cases and swallows API failures, so a
	 * connect never breaks if the backend webhook call hiccups.
	 *
	 * Disconnect teardown is handled by on_disconnected() (which clears the
	 * local webhook options): the auth token is already revoked by the time
	 * `shipbg_disconnected` fires, so a remote delete can't authenticate — the
	 * next connect reconciles any orphaned backend subscription by URL.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $result Connection result payload from AuthService.
	 * @return void
	 */
	public function register_webhook_subscription( $result = null ): void {
		$client = $this->get_api_client();

		if ( ! $client ) {
			return;
		}

		( new WebhookService( $client ) )->on_connected( $result );
	}

	/**
	 * Cron handler: probe the backend /health endpoint.
	 *
	 * Runs hourly, and every five minutes after a failed probe until one
	 * succeeds. Stores the result in the `shipbg_api_health` transient with a
	 * TTL slightly longer than the hourly interval so a single missed run does
	 * not flip the banner. The notice renderer treats a missing transient as
	 * "unknown" and stays quiet — we only surface a confirmed failure.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_health_check(): void {
		// Skip if not connected — the banner is only meaningful for merchants
		// who expect the backend to be reachable.
		$auth = new AuthService();
		if ( ! $auth->is_connected() ) {
			delete_transient( 'shipbg_api_health' );
			return;
		}

		try {
			$api_url = self::get_api_url();
		} catch ( \RuntimeException $e ) {
			delete_transient( 'shipbg_api_health' );
			return;
		}

		$response = wp_remote_get(
			$api_url . '/health',
			array(
				'timeout' => 10,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			$payload = array(
				'status'     => 'down',
				'message'    => $response->get_error_message(),
				'checked_at' => time(),
			);
		} else {
			$code    = (int) wp_remote_retrieve_response_code( $response );
			$payload = array(
				'status'     => $code >= 200 && $code < 300 ? 'ok' : 'down',
				'http_code'  => $code,
				'checked_at' => time(),
			);
		}

		// 90 minutes — slightly longer than the hourly schedule, so a single
		// missed cron run does not blank the cached status.
		set_transient( 'shipbg_api_health', $payload, 90 * MINUTE_IN_SECONDS );

		if ( 'ok' === $payload['status'] ) {
			wp_clear_scheduled_hook( 'shipbg_health_retry' );
		} elseif ( ! wp_next_scheduled( 'shipbg_health_retry' ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'shipbg_health_retry' );
		}
	}

	/**
	 * Show admin notice when the hourly health probe reports the API is down.
	 *
	 * Reads the `shipbg_api_health` transient written by `run_health_check()`.
	 * Stays quiet when the transient is missing or reports `ok` so we never
	 * cry wolf on plugins that haven't completed their first cron cycle yet.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function maybe_show_health_notice(): void {
		if ( ! is_admin() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$health = get_transient( 'shipbg_api_health' );
		if ( ! is_array( $health ) || 'down' !== ( $health['status'] ?? '' ) ) {
			return;
		}

		$checked_at = isset( $health['checked_at'] ) ? (int) $health['checked_at'] : 0;
		$detail     = isset( $health['http_code'] )
			? sprintf( 'HTTP %d', (int) $health['http_code'] )
			: ( isset( $health['message'] ) ? (string) $health['message'] : '' );
		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e( 'ShipBG:', 'shipbg-for-woocommerce' ); ?></strong>
				<?php esc_html_e( 'The ShipBG API is unreachable.', 'shipbg-for-woocommerce' ); ?>
				<?php if ( '' !== $detail ) : ?>
					<code><?php echo esc_html( $detail ); ?></code>
				<?php endif; ?>
				<?php if ( $checked_at > 0 ) : ?>
					<em>(<?php echo esc_html( sprintf( /* translators: %s: human-readable time elapsed since the last health probe (e.g. "5 minutes"). */ __( 'last checked %s ago', 'shipbg-for-woocommerce' ), human_time_diff( $checked_at ) ) ); ?>)</em>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}
}
