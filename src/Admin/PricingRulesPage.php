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

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\Exceptions\ValidationException;
use ShipBG\WooCommerce\Services\CarrierService;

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
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'shipbg-for-woocommerce' ) );
		}

		wc_get_template(
			'admin/pricing-rules.php',
			array(),
			'',
			SHIPBG_PLUGIN_DIR . 'templates/'
		);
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

		wp_localize_script(
			'shipbg-pricing-rules',
			'ShipBGPricingRules',
			array(
				'restUrl'         => esc_url_raw( rest_url( 'shipbg/v1/pricing-rules' ) ),
				'nonce'           => wp_create_nonce( 'wp_rest' ),
				'i18n'            => $this->get_i18n_strings(),
				'carriers'        => $this->get_carriers_for_js(),
				'shippingClasses' => $this->get_shipping_classes_for_js(),
				'currency'        => get_woocommerce_currency(),
				'currencySymbol'  => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			)
		);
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
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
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
	 * Forwards the merchant's WP locale (first two characters of get_locale())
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
			$locale  = strtolower( substr( (string) get_locale(), 0, 2 ) );
			$headers = array( 'Accept-Language' => '' === $locale ? 'en' : $locale );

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
			$response = $this->client->post( '/pricing-rules', $body );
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
			$response = $this->client->put( '/pricing-rules/' . $id, $body );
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
	 * Get the list of configured carriers for the JS condition builder.
	 *
	 * Fetches carrier accounts from the ShipBG API and returns an array of
	 * slug/name pairs. Falls back to an empty array if the client is not
	 * connected or the request fails.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array{slug: string, name: string}>
	 */
	private function get_carriers_for_js(): array {
		if ( ! $this->client instanceof Client ) {
			return array();
		}

		try {
			$response = $this->client->get( '/carrier-accounts' );
			$accounts = is_array( $response ) ? $response : array();
		} catch ( \Exception $e ) {
			return array();
		}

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
		return array(
			'confirmDelete'         => __( 'Delete this rule? This cannot be undone.', 'shipbg-for-woocommerce' ),
			'saving'                => __( 'Saving…', 'shipbg-for-woocommerce' ),
			'saved'                 => __( 'Saved', 'shipbg-for-woocommerce' ),
			'errorSaving'           => __( 'Error saving rule.', 'shipbg-for-woocommerce' ),
			'nameRequired'          => __( 'Enter a rule name.', 'shipbg-for-woocommerce' ),
			'invalidAmount'         => __( 'Enter amounts as a non-negative number with a dot and at most two decimals (e.g. 4.50).', 'shipbg-for-woocommerce' ),
			'errorLoading'          => __( 'Error loading rules.', 'shipbg-for-woocommerce' ),
			'errorDeleting'         => __( 'Error deleting rule.', 'shipbg-for-woocommerce' ),
			'errorReordering'       => __( 'Error saving new order.', 'shipbg-for-woocommerce' ),
			'noRules'               => __( 'No pricing rules yet. Click "Add Rule" to create one.', 'shipbg-for-woocommerce' ),
			'addRule'               => __( 'Add Rule', 'shipbg-for-woocommerce' ),
			'editRule'              => __( 'Edit Rule', 'shipbg-for-woocommerce' ),
			'fromTemplate'          => __( 'From template', 'shipbg-for-woocommerce' ),
			'errorLoadingTemplates' => __( 'Error loading templates.', 'shipbg-for-woocommerce' ),
			'noTemplatesAvailable'  => __( 'No templates available for your configured carriers.', 'shipbg-for-woocommerce' ),
		);
	}
}
