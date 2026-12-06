<?php
/**
 * PricingRulesPage file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\Core\Capabilities;
use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\Exceptions\ValidationException;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\PricingRuleOrderTotal;
use ShipBG\WooCommerce\Internal\TrackingDateFormatter;
use ShipBG\WooCommerce\Shipping\ServiceSelectionContract;

/**
 * Pricing Rules Page class.
 *
 * Renders the Pricing Rules section under WooCommerce → Settings → ShipBG.
 * Registers REST API endpoints that proxy to the ShipBG backend:
 * - GET    pricing-rules           — list all rules for the domain.
 * - POST   pricing-rules           — create a new rule.
 * - PUT    pricing-rules/reorder   — bulk-update rule priorities.
 * - PUT    pricing-rules/{id}      — update a single rule.
 * - DELETE pricing-rules/{id}      — delete a rule.
 *
 * @since 1.0.0
 */
class PricingRulesPage {

	/**
	 * Menu slug for the admin page.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'shipbg-pricing-rules';

	/**
	 * API client instance.
	 *
	 * @var Client|null
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Client|null $client API client instance (null if not connected).
	 */
	public function __construct( $client ) {
		$this->client = $client;
	}

	/**
	 * Initialize WordPress hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Render the admin page content.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! Capabilities::current_user_can( 'manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'shipbg-for-woocommerce' ) );
		}

		wc_get_template(
			'admin/pricing-rules.php',
			array(
				'order_total_hint' => $this->order_total_hint(),
				'i18n'             => $this->get_i18n_strings(),
			),
			'',
			SHIPBG_PLUGIN_DIR . 'templates/'
		);
	}

	/**
	 * Name of the "Order total" condition: it says whether the amount is with
	 * or without VAT in this shop.
	 *
	 * @since 1.10.4
	 *
	 * @return string
	 */
	private function order_total_label(): string {
		$labels = array(
			'none' => __( 'Order total', 'shipbg-for-woocommerce' ),
			'incl' => __( 'Order total (incl. VAT)', 'shipbg-for-woocommerce' ),
			'excl' => __( 'Order total (excl. VAT)', 'shipbg-for-woocommerce' ),
		);

		return $labels[ $this->order_total_vat_mode() ];
	}

	/**
	 * Whether the "Order total" condition compares an amount with VAT, without
	 * VAT, or in a shop without taxes.
	 *
	 * @since 1.10.7
	 *
	 * @return string 'none', 'incl' or 'excl'.
	 */
	private function order_total_vat_mode(): string {
		if ( ! wc_tax_enabled() ) {
			return 'none';
		}

		return PricingRuleOrderTotal::includes_tax() ? 'incl' : 'excl';
	}

	/**
	 * What the "Order total" condition is compared with, for the rule editor.
	 *
	 * @since 1.10.4
	 *
	 * @return string
	 */
	private function order_total_hint(): string {
		$hints = array(
			'none' => __( 'Order total is the goods in the cart after discounts, without shipping.', 'shipbg-for-woocommerce' ),
			'incl' => __( 'Order total is the goods in the cart after discounts, without shipping. It includes VAT, the way the customer sees the cart.', 'shipbg-for-woocommerce' ),
			'excl' => __( 'Order total is the goods in the cart after discounts, without shipping. It excludes VAT, because the shop shows cart prices without VAT.', 'shipbg-for-woocommerce' ),
		);

		return $hints[ $this->order_total_vat_mode() ];
	}

	/**
	 * Enqueue scripts and styles on the pricing rules page only.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook Current admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue_scripts( string $hook ): void {
		if ( 'woocommerce_page_wc-settings' !== $hook ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';

		if ( 'shipbg' !== $tab || 'pricing_rules' !== $section ) {
			return;
		}

		wp_enqueue_script( 'jquery-ui-sortable' );

		wp_register_script( 'shipbg-money', SHIPBG_PLUGIN_URL . 'assets/js/utils/money.js', array(), SHIPBG_VERSION, true );

		wp_enqueue_script(
			'shipbg-pricing-rules',
			SHIPBG_PLUGIN_URL . 'assets/js/admin/pricing-rules.js',
			array( 'jquery', 'jquery-ui-sortable', 'wp-api-fetch', 'shipbg-money' ),
			SHIPBG_VERSION,
			true
		);

		$accounts = $this->get_carrier_accounts();
		$carriers = $this->get_carriers_for_js( $accounts );

		$config = array(
			'restUrl'          => esc_url_raw( rest_url( 'shipbg/v1/pricing-rules' ) ),
			'nonce'            => wp_create_nonce( 'wp_rest' ),
			'i18n'             => $this->get_i18n_strings(),
			'carriers'         => $carriers,
			'shippingClasses'  => $this->get_shipping_classes_for_js(),
			'currency'         => get_woocommerce_currency(),
			'currencySymbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			'decimalSeparator' => wc_get_price_decimal_separator(),
			'orderTotalLabel'  => $this->order_total_label(),
		);

		// The Service condition and the start/end dates exist from contract
		// 2026-10-28 on: the contract that served the carrier accounts decides
		// whether the editor offers them.
		if ( $this->client instanceof Client && strcmp( $this->client->last_api_version(), ServiceSelectionContract::SINCE ) >= 0 ) {
			$config['services']   = $this->get_services_for_js( $accounts, $carriers );
			$config['datedRules'] = true;
		}

		wp_localize_script( 'shipbg-pricing-rules', 'ShipBGPricingRules', $config );
	}

	/**
	 * Register REST API routes for pricing rules management.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		// GET / POST pricing-rules.
		register_rest_route(
			'shipbg/v1',
			'/pricing-rules',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_list' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'handle_create' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);

		// PUT pricing-rules/reorder — must be before the (?P<id>...) route to avoid collision.
		register_rest_route(
			'shipbg/v1',
			'/pricing-rules/reorder',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'handle_reorder' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);

		// GET pricing-rules/templates — must be before the (?P<id>...) route to avoid collision.
		register_rest_route(
			'shipbg/v1',
			'/pricing-rules/templates',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_list_templates' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);

		// PUT / DELETE pricing-rules/{id}.
		register_rest_route(
			'shipbg/v1',
			'/pricing-rules/(?P<id>[a-zA-Z0-9-]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'handle_update' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'handle_delete' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Permission callback for pricing rules REST endpoints.
	 *
	 * @since 1.0.0
	 *
	 * @return bool|\WP_Error True if permitted, WP_Error otherwise.
	 */
	public function check_permission() {
		if ( ! Capabilities::current_user_can( 'manage_settings' ) ) {
			return new \WP_Error(
				'shipbg_rest_forbidden',
				__( 'You do not have permission to access this resource.', 'shipbg-for-woocommerce' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * REST handler: list all pricing rules for the domain.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_list( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP REST API.
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		try {
			$response = $this->client->get( '/pricing-rules' );
			$data     = isset( $response['data'] ) ? $response['data'] : $response;

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => $data,
				),
				200
			);
		} catch ( ApiException $e ) {
			return $this->api_error_response( $e );
		}
	}

	/**
	 * REST handler: list pricing rule templates from the ShipBG backend.
	 *
	 * Pre-built templates the merchant can use to seed the rule editor.
	 * Forwards the current user's language (bg or en, via Client::accept_language())
	 * as Accept-Language so the backend translates name + description
	 * server-side. No caching at either layer.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_list_templates( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP REST API.
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		try {
			$headers = array( 'Accept-Language' => Client::accept_language() );

			$response = $this->client->get(
				'/pricing-rule-templates',
				array(),
				array( 'headers' => $headers )
			);
			$data     = isset( $response['data'] ) ? $response['data'] : $response;

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => is_array( $data ) ? $data : array(),
				),
				200
			);
		} catch ( ApiException $e ) {
			return $this->api_error_response( $e );
		}
	}

	/**
	 * REST handler: create a new pricing rule.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_create( \WP_REST_Request $request ) {
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = array();
		}

		try {
			$response = $this->client->post( '/pricing-rules', $this->with_store_timezone( $body ) );
			$data     = isset( $response['data'] ) ? $response['data'] : $response;

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => $data,
				),
				201
			);
		} catch ( ApiException $e ) {
			return $this->api_error_response( $e );
		}
	}

	/**
	 * REST handler: update a pricing rule.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_update( \WP_REST_Request $request ) {
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		$id   = sanitize_text_field( (string) $request->get_param( 'id' ) );
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = array();
		}

		try {
			$response = $this->client->put( '/pricing-rules/' . $id, $this->with_store_timezone( $body ) );
			$data     = isset( $response['data'] ) ? $response['data'] : $response;

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => $data,
				),
				200
			);
		} catch ( ApiException $e ) {
			return $this->api_error_response( $e );
		}
	}

	/**
	 * REST handler: delete a pricing rule.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_delete( \WP_REST_Request $request ) {
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		$id = sanitize_text_field( (string) $request->get_param( 'id' ) );

		try {
			$this->client->delete( '/pricing-rules/' . $id );

			return new \WP_REST_Response(
				array(
					'success' => true,
				),
				200
			);
		} catch ( ApiException $e ) {
			return $this->api_error_response( $e );
		}
	}

	/**
	 * REST handler: reorder pricing rules by priority.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_reorder( \WP_REST_Request $request ) {
		$error = $this->require_api_client();
		if ( $error ) {
			return $error;
		}

		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = array();
		}

		try {
			$response = $this->client->post( '/pricing-rules:reorder', $body );
			$data     = isset( $response['data'] ) ? $response['data'] : $response;

			return new \WP_REST_Response(
				array(
					'success' => true,
					'data'    => $data,
				),
				200
			);
		} catch ( ApiException $e ) {
			return $this->api_error_response( $e );
		}
	}

	/**
	 * Attach the store timezone to a rule that carries start/end dates.
	 *
	 * The dates are calendar days in the store's own timezone, which only
	 * WordPress knows, so ShipBG receives it with every dated save.
	 *
	 * @since 1.9.3
	 *
	 * @param array<string, mixed> $body Rule payload from the editor.
	 *
	 * @return array<string, mixed>
	 */
	private function with_store_timezone( array $body ): array {
		if ( array_key_exists( 'starts_on', $body ) || array_key_exists( 'ends_on', $body ) ) {
			$body['timezone'] = TrackingDateFormatter::site_timezone_string();
		}

		return $body;
	}

	/**
	 * Check if the API client is configured.
	 *
	 * @since 1.0.0
	 *
	 * @return \WP_Error|null Null if configured, WP_Error otherwise.
	 *
	 * @phpstan-assert !null $this->client
	 */
	private function require_api_client() {
		if ( ! $this->client instanceof Client ) {
			return new \WP_Error(
				'shipbg_not_connected',
				__( 'ShipBG API is not connected. Please configure your API credentials.', 'shipbg-for-woocommerce' ),
				array( 'status' => 503 )
			);
		}

		return null;
	}

	/**
	 * Fetch the merchant's carrier accounts from the ShipBG API.
	 *
	 * Returns an empty array if the client is not connected or the request fails.
	 *
	 * @return array<int|string, mixed>
	 */
	private function get_carrier_accounts(): array {
		if ( ! $this->client instanceof Client ) {
			return array();
		}

		try {
			$response = $this->client->get( '/carrier-accounts' );
		} catch ( \Exception $e ) {
			return array();
		}

		return is_array( $response ) ? $response : array();
	}

	/**
	 * Get the list of configured carriers for the JS condition builder.
	 *
	 * Returns one slug/name pair per carrier of the merchant's accounts.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int|string, mixed> $accounts Carrier accounts from the ShipBG API.
	 *
	 * @return array<int, array{slug: string, name: string}>
	 */
	private function get_carriers_for_js( array $accounts ): array {
		$carriers = array();
		$seen     = array();

		foreach ( $accounts as $account ) {
			$slug = isset( $account['carrier'] ) ? (string) $account['carrier'] : '';

			if ( '' === $slug || isset( $seen[ $slug ] ) ) {
				continue;
			}

			$seen[ $slug ] = true;
			$name          = CarrierService::CARRIERS[ $slug ] ?? $slug;

			$carriers[] = array(
				'slug' => $slug,
				'name' => $name,
			);
		}

		return $carriers;
	}

	/**
	 * Get the carrier services the Service condition can name.
	 *
	 * Reads each account's capabilities `service_selection` and keeps the
	 * services the merchant offers (`enabled`) and the carrier allows
	 * (`availability` = `allowed`). An account whose capabilities cannot be
	 * read contributes no services.
	 *
	 * @param array<int|string, mixed>                      $accounts Carrier accounts from the ShipBG API.
	 * @param array<int, array{slug: string, name: string}> $carriers Carriers of those accounts.
	 *
	 * @return array<int, array{value: string, label: string}> `<carrier>:<key>` values labelled "<Carrier> · <checkout name>".
	 */
	private function get_services_for_js( array $accounts, array $carriers ): array {
		if ( ! $this->client instanceof Client ) {
			return array();
		}

		$carrier_names = array_column( $carriers, 'name', 'slug' );
		$carrier_api   = new CarrierService( $this->client );
		$services      = array();

		foreach ( $accounts as $account ) {
			$slug = is_array( $account ) && isset( $account['carrier'] ) ? (string) $account['carrier'] : '';
			$id   = is_array( $account ) && isset( $account['id'] ) ? (string) $account['id'] : '';
			if ( '' === $slug || '' === $id || ! isset( $carrier_names[ $slug ] ) ) {
				continue;
			}

			try {
				$capabilities = $carrier_api->get_capabilities( $id );
			} catch ( ApiException $e ) {
				continue;
			}

			$selection = $capabilities['service_selection'] ?? array();
			if ( ! is_array( $selection ) ) {
				continue;
			}

			foreach ( $selection as $service ) {
				if ( ! is_array( $service ) || true !== ( $service['enabled'] ?? null ) || 'allowed' !== ( $service['availability'] ?? null ) ) {
					continue;
				}

				$key           = isset( $service['key'] ) ? (string) $service['key'] : '';
				$checkout_name = isset( $service['checkout_name'] ) ? (string) $service['checkout_name'] : '';
				$value         = $slug . ':' . $key;
				if ( '' === $key || '' === $checkout_name || isset( $services[ $value ] ) ) {
					continue;
				}

				$services[ $value ] = array(
					'value' => $value,
					'label' => $carrier_names[ $slug ] . ' · ' . $checkout_name,
				);
			}
		}

		return array_values( $services );
	}

	/**
	 * Get WooCommerce shipping classes for the condition builder.
	 *
	 * @return array<int, array{slug: string, name: string}>
	 */
	private function get_shipping_classes_for_js(): array {
		if ( ! function_exists( 'WC' ) ) {
			return array();
		}

		$woocommerce = WC();
		if ( ! $woocommerce instanceof \WooCommerce ) {
			return array();
		}

		$terms = $woocommerce->shipping()->get_shipping_classes();

		$shipping_classes = array();
		foreach ( $terms as $term ) {
			if ( ! $term instanceof \WP_Term || '' === $term->slug ) {
				continue;
			}

			$shipping_classes[] = array(
				'slug' => $term->slug,
				'name' => $term->name,
			);
		}

		return $shipping_classes;
	}

	/**
	 * Convert a backend API exception into a REST error.
	 *
	 * A 422 forwards the backend's field => messages[] map unchanged so the
	 * rule editor can show which field was rejected.
	 *
	 * @since 1.0.0
	 *
	 * @param ApiException $e Exception thrown by the API client.
	 *
	 * @return \WP_Error
	 */
	private function api_error_response( ApiException $e ): \WP_Error {
		if ( $e instanceof ValidationException ) {
			return new \WP_Error(
				'shipbg_validation_error',
				$e->getMessage(),
				array(
					'status' => $e->get_status_code(),
					'errors' => $e->get_errors(),
				)
			);
		}

		return new \WP_Error(
			'shipbg_api_error',
			$e->getMessage(),
			array( 'status' => $e->get_status_code() )
		);
	}

	/**
	 * Get internationalised strings for JavaScript.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Translation strings keyed by identifier.
	 */
	private function get_i18n_strings(): array {
		$order_total_subjects = array(
			'none' => __( 'the order total', 'shipbg-for-woocommerce' ),
			'incl' => __( 'the order total including VAT', 'shipbg-for-woocommerce' ),
			'excl' => __( 'the order total excluding VAT', 'shipbg-for-woocommerce' ),
		);
		$order_total_subject  = $order_total_subjects[ $this->order_total_vat_mode() ];

		return array(
			'confirmDelete'             => __( 'Delete this rule? This cannot be undone.', 'shipbg-for-woocommerce' ),
			'saving'                    => __( 'Saving…', 'shipbg-for-woocommerce' ),
			'saved'                     => __( 'Saved', 'shipbg-for-woocommerce' ),
			'errorSaving'               => __( 'Error saving rule.', 'shipbg-for-woocommerce' ),
			'nameRequired'              => __( 'Enter a rule name.', 'shipbg-for-woocommerce' ),
			'invalidAmount'             => __( 'Enter amounts as a non-negative number with one "." or "," and at most two decimals (e.g. 4.50 or 4,50).', 'shipbg-for-woocommerce' ),
			'invalidNumber'             => __( 'Enter a non-negative number with one "." or "," and at most six decimals (e.g. 1.5 or 1,5).', 'shipbg-for-woocommerce' ),
			/* translators: %s: store currency symbol. */
			'amountInclVat'             => __( 'Price incl. VAT (%s):', 'shipbg-for-woocommerce' ),
			/* translators: %s: store currency symbol. */
			'amountOffInclVat'          => __( 'Amount off incl. VAT (%s):', 'shipbg-for-woocommerce' ),
			/* translators: %s: store currency symbol. */
			'subsidyInclVat'            => __( 'Amount incl. VAT (%s):', 'shipbg-for-woocommerce' ),
			'errorLoading'              => __( 'Error loading rules.', 'shipbg-for-woocommerce' ),
			'errorDeleting'             => __( 'Error deleting rule.', 'shipbg-for-woocommerce' ),
			'errorReordering'           => __( 'Error saving new order.', 'shipbg-for-woocommerce' ),
			'noRules'                   => __( 'No pricing rules yet. Click "Add Rule" to create one.', 'shipbg-for-woocommerce' ),
			'addRule'                   => __( 'Add Rule', 'shipbg-for-woocommerce' ),
			'editRule'                  => __( 'Edit Rule', 'shipbg-for-woocommerce' ),
			'fromTemplate'              => __( 'From template', 'shipbg-for-woocommerce' ),
			'errorLoadingTemplates'     => __( 'Error loading templates.', 'shipbg-for-woocommerce' ),
			'noTemplatesAvailable'      => __( 'No templates available for your configured carriers.', 'shipbg-for-woocommerce' ),
			'scheduleActive'            => __( 'Active', 'shipbg-for-woocommerce' ),
			'scheduleScheduled'         => __( 'Upcoming', 'shipbg-for-woocommerce' ),
			'scheduleExpired'           => __( 'Expired', 'shipbg-for-woocommerce' ),
			'endBeforeStart'            => __( 'The end date cannot be before the start date.', 'shipbg-for-woocommerce' ),
			'fieldOrderWeight'          => __( 'Order weight', 'shipbg-for-woocommerce' ),
			'fieldProductShippingClass' => __( 'Product shipping class', 'shipbg-for-woocommerce' ),
			'fieldCarrier'              => __( 'Carrier', 'shipbg-for-woocommerce' ),
			'fieldDeliveryType'         => __( 'Delivery type', 'shipbg-for-woocommerce' ),
			'fieldService'              => __( 'Service', 'shipbg-for-woocommerce' ),
			'deliveryHome'              => __( 'Door to door', 'shipbg-for-woocommerce' ),
			'deliveryPickup'            => __( 'Pickup point / Office', 'shipbg-for-woocommerce' ),
			'opIn'                      => __( 'in', 'shipbg-for-woocommerce' ),
			'opNotIn'                   => __( 'not in', 'shipbg-for-woocommerce' ),
			'opContains'                => __( 'contains', 'shipbg-for-woocommerce' ),
			'opDoesNotContain'          => __( 'does not contain', 'shipbg-for-woocommerce' ),
			'valuePlaceholder'          => __( 'value', 'shipbg-for-woocommerce' ),
			/* translators: %s: store currency code. */
			'amountPlaceholder'         => __( 'amount in %s (e.g. 50.00)', 'shipbg-for-woocommerce' ),
			'noCarriers'                => __( 'No carriers configured', 'shipbg-for-woocommerce' ),
			'noShippingClasses'         => __( 'No shipping classes configured', 'shipbg-for-woocommerce' ),
			'removeCondition'           => __( 'Remove condition', 'shipbg-for-woocommerce' ),
			'always'                    => __( 'Always', 'shipbg-for-woocommerce' ),
			'summaryFreeShipping'       => __( 'Free shipping', 'shipbg-for-woocommerce' ),
			/* translators: %s: amount with currency symbol. */
			'summaryFlatRate'           => __( 'Flat rate: %s', 'shipbg-for-woocommerce' ),
			/* translators: %s: percentage, e.g. 10%. */
			'summaryDiscountPercent'    => __( 'Discount: %s', 'shipbg-for-woocommerce' ),
			/* translators: %s: amount with currency symbol. */
			'summaryDiscountOff'        => __( 'Discount: %s off', 'shipbg-for-woocommerce' ),
			/* translators: %s: amount with currency symbol or percentage. */
			'summarySubsidy'            => __( 'Subsidy: %s', 'shipbg-for-woocommerce' ),
			'edit'                      => __( 'Edit', 'shipbg-for-woocommerce' ),
			'delete'                    => __( 'Delete', 'shipbg-for-woocommerce' ),
			'dragToReorder'             => __( 'Drag to reorder', 'shipbg-for-woocommerce' ),
			'toggleEnabled'             => __( 'Toggle enabled', 'shipbg-for-woocommerce' ),
			'loading'                   => __( 'Loading…', 'shipbg-for-woocommerce' ),
			'dismiss'                   => __( 'Dismiss', 'shipbg-for-woocommerce' ),
			'percentOff'                => __( 'Percent off:', 'shipbg-for-woocommerce' ),
			'percent'                   => __( 'Percent:', 'shipbg-for-woocommerce' ),
			/* translators: %s: store currency symbol. */
			'fixedAmountOption'         => __( 'Fixed amount (%s)', 'shipbg-for-woocommerce' ),
			'percentageOption'          => __( 'Percentage', 'shipbg-for-woocommerce' ),
			'colPriority'               => __( 'Priority', 'shipbg-for-woocommerce' ),
			'colName'                   => __( 'Name', 'shipbg-for-woocommerce' ),
			'colConditions'             => __( 'Conditions', 'shipbg-for-woocommerce' ),
			'colAction'                 => __( 'Action', 'shipbg-for-woocommerce' ),
			'colEnabled'                => __( 'Enabled', 'shipbg-for-woocommerce' ),
			'colActions'                => __( 'Actions', 'shipbg-for-woocommerce' ),
			'ruleAndConditions'         => __( 'Rule and conditions', 'shipbg-for-woocommerce' ),
			'sectionPrice'              => __( 'Price', 'shipbg-for-woocommerce' ),
			'sectionSettings'           => __( 'Settings', 'shipbg-for-woocommerce' ),
			'activePeriod'              => __( 'Active period (optional)', 'shipbg-for-woocommerce' ),
			'summaryHeading'            => __( 'In brief', 'shipbg-for-woocommerce' ),
			'conditionIf'               => __( 'If', 'shipbg-for-woocommerce' ),
			'conditionAnd'              => __( 'and', 'shipbg-for-woocommerce' ),
			'conditionField'            => __( 'Field', 'shipbg-for-woocommerce' ),
			'conditionComparison'       => __( 'Comparison', 'shipbg-for-woocommerce' ),
			'conditionValue'            => __( 'Value', 'shipbg-for-woocommerce' ),
			'closeEditor'               => __( 'Close rule editor', 'shipbg-for-woocommerce' ),
			'weightUnit'                => __( 'kg', 'shipbg-for-woocommerce' ),
			'explainFreeShipping'       => __( 'The customer does not pay for shipping.', 'shipbg-for-woocommerce' ),
			'explainFlatRate'           => __( 'Replaces the shipping price shown to the customer.', 'shipbg-for-woocommerce' ),
			'explainPercentageDiscount' => __( 'Reduces the shipping price by this percentage.', 'shipbg-for-woocommerce' ),
			'explainFixedDiscount'      => __( 'Reduces the shipping price by this amount.', 'shipbg-for-woocommerce' ),
			'explainMerchantSubsidy'    => __( 'The part of the shipping cost paid by the merchant.', 'shipbg-for-woocommerce' ),
			'subjectOrderTotal'         => $order_total_subject,
			'subjectWeight'             => __( 'the weight', 'shipbg-for-woocommerce' ),
			'subjectCarrier'            => __( 'the carrier', 'shipbg-for-woocommerce' ),
			'subjectDelivery'           => __( 'delivery', 'shipbg-for-woocommerce' ),
			'subjectService'            => __( 'the service', 'shipbg-for-woocommerce' ),
			/* translators: %s: condition value, including its unit where applicable. */
			'isValue'                   => __( 'is %s', 'shipbg-for-woocommerce' ),
			/* translators: %s: condition value, including its unit where applicable. */
			'isNotValue'                => __( 'is not %s', 'shipbg-for-woocommerce' ),
			/* translators: %s: lower bound, including its unit. */
			'isAtLeast'                 => __( 'is at least %s', 'shipbg-for-woocommerce' ),
			/* translators: %s: upper bound, including its unit. */
			'isAtMost'                  => __( 'is at most %s', 'shipbg-for-woocommerce' ),
			/* translators: %s: exclusive lower bound, including its unit. */
			'isMoreThan'                => __( 'is more than %s', 'shipbg-for-woocommerce' ),
			/* translators: %s: exclusive upper bound, including its unit. */
			'isLessThan'                => __( 'is less than %s', 'shipbg-for-woocommerce' ),
			/* translators: %s: permitted carriers or services. */
			'isOneOf'                   => __( 'is one of %s', 'shipbg-for-woocommerce' ),
			/* translators: %s: product shipping class names. */
			'containsShippingClass'     => __( 'the order contains products with shipping class %s', 'shipbg-for-woocommerce' ),
			/* translators: %s: product shipping class names. */
			'excludesShippingClass'     => __( 'the order contains no products with shipping class %s', 'shipbg-for-woocommerce' ),
			'sentenceHome'              => __( 'to the address', 'shipbg-for-woocommerce' ),
			'sentencePickup'            => __( 'to a pickup point or office', 'shipbg-for-woocommerce' ),
			'completeSummary'           => __( 'Complete the conditions and price to see a summary.', 'shipbg-for-woocommerce' ),
			'subsidyMode'               => __( 'Contribution type', 'shipbg-for-woocommerce' ),
		);
	}
}
