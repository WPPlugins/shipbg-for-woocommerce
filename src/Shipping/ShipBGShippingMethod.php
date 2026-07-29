<?php
/**
 * ShipBGShippingMethod file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\Admin\SenderSettings;
use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\Blocks\BlockCheckoutContext;
use ShipBG\WooCommerce\Blocks\ShipBGBlocksExtend;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Core\Logger;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\DefaultCustomerLocation;
use ShipBG\WooCommerce\Services\RateService;
use ShipBG\WooCommerce\Services\RecipientAddressMapper;
use ShipBG\WooCommerce\Services\UnitConverter;

defined( 'ABSPATH' ) || exit;

/**
 * Dynamic ShipBG shipping rates for WooCommerce checkout.
 *
 * @property string $id
 * @property int $instance_id
 * @property string $method_title
 * @property string $method_description
 * @property array<int, string> $supports
 * @property string $enabled
 * @property string $title
 * @property array<string, mixed> $settings
 * @property array<string, mixed> $instance_form_fields
 *
 * @method void init_settings()
 * @method void process_admin_options()
 * @method void add_rate( array<string, mixed> $rate )
 */
class ShipBGShippingMethod extends \WC_Shipping_Method {

	/**
	 * Session key for computed rate metadata.
	 *
	 * @var string
	 */
	const SESSION_RATE_META_KEY = 'shipbg_shipping_rate_meta';

	/**
	 * Rate service dependency.
	 *
	 * @var RateService
	 */
	private RateService $rate_service;

	/**
	 * Sender settings dependency.
	 *
	 * @var SenderSettings
	 */
	private SenderSettings $sender_settings;

	/**
	 * Carrier service dependency.
	 *
	 * @var CarrierService
	 */
	private CarrierService $carrier_service;

	/**
	 * Initialize the shipping method instance.
	 *
	 * @param  int                 $instance_id  Shipping instance ID.
	 * @param  RateService|null    $rate_service  Optional injected rate service.
	 * @param  SenderSettings|null $sender_settings  Optional injected sender settings.
	 * @param  CarrierService|null $carrier_service  Optional injected carrier service.
	 */
	public function __construct( int $instance_id = 0, ?RateService $rate_service = null, ?SenderSettings $sender_settings = null, ?CarrierService $carrier_service = null ) {
		$this->id                 = 'shipbg';
		$this->instance_id        = self::wp_absint( $instance_id );
		$this->method_title       = \__( 'ShipBG Shipping', 'shipbg-for-woocommerce' );
		$this->method_description = \__( 'Dynamic shipping rates from ShipBG API.', 'shipbg-for-woocommerce' );
		$this->supports           = array( 'shipping-zones', 'instance-settings' );

		$this->rate_service    = null !== $rate_service ? $rate_service : new RateService( self::build_api_client() );
		$this->sender_settings = null !== $sender_settings ? $sender_settings : new SenderSettings();
		$this->carrier_service = null !== $carrier_service ? $carrier_service : new CarrierService( self::build_api_client() );

		$this->init();
	}

	/**
	 * Initialize method settings.
	 *
	 * @return void
	 */
	public function init() {
		$this->init_form_fields();
		$this->init_settings();

		$this->enabled = isset( $this->settings['enabled'] ) ? (string) $this->settings['enabled'] : 'yes';
		$this->title   = isset( $this->settings['title'] ) && '' !== (string) $this->settings['title']
			? (string) $this->settings['title']
			: \__( 'ShipBG Shipping', 'shipbg-for-woocommerce' );

		self::wp_add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Define instance settings fields.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		$this->instance_form_fields = array(
			'enabled' => array(
				'title'       => \__( 'Enable/Disable', 'shipbg-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => \__( 'Enable ShipBG shipping rates', 'shipbg-for-woocommerce' ),
				'default'     => 'yes',
				'description' => \__( 'Enable live ShipBG rates in checkout.', 'shipbg-for-woocommerce' ),
			),
			'title'   => array(
				'title'       => \__( 'Method title', 'shipbg-for-woocommerce' ),
				'type'        => 'text',
				'default'     => \__( 'ShipBG Shipping', 'shipbg-for-woocommerce' ),
				'description' => \__( 'Title displayed to customers at checkout.', 'shipbg-for-woocommerce' ),
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Calculate checkout shipping rates.
	 *
	 * @param  array<string, mixed> $package  Package payload.
	 * @return void
	 */
	public function calculate_shipping( $package = array() ) {
		if ( 'yes' !== $this->enabled ) {
			return;
		}

		try {
			$this->do_calculate_shipping( $package );
		} catch ( \Throwable $e ) {
			// Never let our plugin crash the checkout. If the ShipBG API is
			// down or returns an unexpected error, we simply offer no rates
			// so other shipping methods can still render.
			Logger::error( 'calculate_shipping failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Internal rate calculation — may throw on API errors.
	 *
	 * @param  array<string, mixed> $package  Package payload.
	 * @return void
	 */
	private function do_calculate_shipping( array $package ): void {
		$destination = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : array();
		$destination = DefaultCustomerLocation::apply_to_destination( $destination );

		if ( ! $this->is_supported_destination_country( $destination ) ) {
			return;
		}

		$sender    = $this->build_sender_payload();
		$recipient = $this->build_recipient_payload( $destination );
		$weight    = $this->calculate_package_weight( $package );
		$parcel    = $this->build_parcel_payload( $package, $weight );
		$options   = $this->build_rate_options();
		$carriers  = $this->get_enabled_carrier_slugs();

		$context = $this->build_order_context( $package );

		try {
			$delivery_options = $this->rate_service->get_delivery_options( $sender, $recipient, $parcel, $options, $carriers, $context );
		} catch ( ApiException $e ) {
			// Backend unreachable, carrier API timeout, or non-2xx response.
			// Don't bail — null out so the fallback injector below runs. This
			// is the actual outage case the fallback rates exist to cover.
			Logger::error( 'Live rate calc failed, falling back to flat rates: ' . $e->getMessage() );
			$delivery_options = null;
		}

		// Fallback safety net: only when no usable API payload exists. A valid
		// empty 200 response means "ShipBG has no rates", so we must let
		// WooCommerce behave natively and register no ShipBG rates.
		if ( null === $delivery_options ) {
			$delivery_options = $this->build_fallback_delivery_options( null );
		}

		if ( null !== $delivery_options ) {
			$this->process_delivery_options( $delivery_options, $package, $destination );
		}
	}
	/**
	 * Build rate snapshot for tracing pricing rules.
	 *
	 * @param  array<string, mixed> $option        Delivery option payload.
	 * @param  string               $final_amount  Final rate amount.
	 * @param  string               $currency      Currency code.
	 * @return string JSON-encoded snapshot.
	 */
	private function build_rate_snapshot( array $option, string $final_amount, string $currency ): string {
		$base_amount = null;
		if ( isset( $option['base_amount'] ) ) {
			$base_amount = (int) $option['base_amount'];
		} elseif ( isset( $option['price']['base_amount'] ) ) {
			$base_amount = (int) $option['price']['base_amount'];
		}

		return \ShipBG\WooCommerce\Services\RateSnapshot::build(
			array(
				'carrier'            => isset( $option['carrier'] ) ? (string) $option['carrier'] : '',
				'carrier_account_id' => isset( $option['carrier_account_id'] ) ? (string) $option['carrier_account_id'] : '',
				'service_code'       => isset( $option['service_code'] ) ? (string) $option['service_code'] : '',
				'final_amount'       => (int) $final_amount,
				'currency'           => $currency,
				'applied_rules'      => isset( $option['applied_rules'] ) && is_array( $option['applied_rules'] ) ? $option['applied_rules'] : array(),
				'base_amount'        => $base_amount,
				// Checkout options carry the backend's own provenance flag; keep
				// honouring it verbatim rather than re-deriving it here.
				'rate_source'        => isset( $option['rate_source'] ) ? (string) $option['rate_source'] : 'carrier',
			)
		);
	}

	/**
	 * Build a synthetic delivery-options payload from the merchant's
	 * configured fallback rates.
	 *
	 * Only runs when the live rate-calc failed. Returns null if no
	 * fallback is enabled for any carrier — in that case the checkout
	 * will still see "no rates available" and WC's default flat_rate
	 * method (if any) takes over. Fallback options are always home
	 * delivery: pickup offices without geocoded coordinates are
	 * meaningless to the customer at checkout time.
	 *
	 * @param  array<string, mixed>|null $existing  Backend response (may be partial/empty/null).
	 * @return array<string, mixed>|null
	 */
	private function build_fallback_delivery_options( $existing ): ?array {
		$carriers = CarrierService::filter_available_carriers( array( 'speedy', 'econt', 'sameday', 'boxnow', 'bgpost', 'a1post', 'postone', 'direx' ) );

		$home_options = array();
		foreach ( $carriers as $slug ) {
			$enabled = 'yes' === \get_option( 'shipbg_fallback_' . $slug . '_enabled', 'no' );
			if ( ! $enabled ) {
				continue;
			}

			$amount_raw = (string) \get_option( 'shipbg_fallback_' . $slug . '_amount', '' );
			if ( '' === $amount_raw || ! is_numeric( $amount_raw ) ) {
				continue;
			}

			$currency = (string) \get_option( 'shipbg_fallback_' . $slug . '_currency', 'EUR' );
			$cents    = (int) round( (float) $amount_raw * 100 );
			if ( $cents <= 0 ) {
				continue;
			}

			$home_options[] = array(
				'id'              => 'fallback_' . $slug . '_home',
				'carrier'         => $slug,
				'delivery_type'   => 'home_delivery',
				'service_type'    => 'door_to_door',
				'service_code'    => $slug . '_fallback',
				'price'           => array(
					'amount'   => $cents,
					'currency' => $currency,
				),
				'estimated_days'  => 0,
				'estimated_label' => \__( 'Flat rate', 'shipbg-for-woocommerce' ),
				'location_name'   => \__( 'Flat-rate delivery', 'shipbg-for-woocommerce' ),
				'tag'             => null,
				'metadata'        => array( 'fallback' => true ),
			);
		}

		$pickup_options = array();
		foreach ( $carriers as $slug ) {
			$enabled = 'yes' === \get_option( 'shipbg_fallback_' . $slug . '_pickup_enabled', 'no' );
			if ( ! $enabled ) {
				continue;
			}

			$amount_raw = (string) \get_option( 'shipbg_fallback_' . $slug . '_pickup_amount', '' );
			if ( '' === $amount_raw || ! is_numeric( $amount_raw ) ) {
				continue;
			}

			$pickup_currency = (string) \get_option( 'shipbg_fallback_' . $slug . '_currency', 'EUR' );
			$cents           = (int) round( (float) $amount_raw * 100 );
			if ( $cents <= 0 ) {
				continue;
			}

			$pickup_options[] = array(
				'id'              => 'fallback_' . $slug . '_office',
				'carrier'         => $slug,
				'delivery_type'   => 'office',
				'service_type'    => 'door_to_office',
				'service_code'    => $slug . '_fallback_pickup',
				'pickup_point_id' => '',
				'price'           => array(
					'amount'   => $cents,
					'currency' => $pickup_currency,
				),
				'estimated_days'  => 0,
				'estimated_label' => \__( 'Flat rate', 'shipbg-for-woocommerce' ),
				'location_name'   => \__( 'Flat-rate pickup', 'shipbg-for-woocommerce' ),
				'tag'             => null,
				'metadata'        => array( 'fallback' => true ),
			);
		}

		if ( count( $home_options ) === 0 && count( $pickup_options ) === 0 ) {
			return null;
		}

		$payload = is_array( $existing ) ? $existing : array();

		if ( count( $home_options ) > 0 ) {
			// Tag the cheapest option so the recommendation template renders
			// it as a card (build_recommendations only picks up tagged
			// options). Ties are broken by whichever came first — carrier
			// order above is stable across requests.
			usort( $home_options, static fn ( array $a, array $b ): int => (int) $a['price']['amount'] <=> (int) $b['price']['amount'] );
			foreach ( $home_options as $idx => &$opt ) {
				$opt['tag'] = 0 === $idx ? 'cheapest' : 'recommended';
			}
			unset( $opt );

			$prices    = array_map( static fn ( array $o ): int => (int) $o['price']['amount'], $home_options );
			$min_price = min( $prices );
			$currency  = (string) $home_options[0]['price']['currency'];

			$payload['home_options'] = $home_options;
			$payload['home_min']     = array(
				'amount'   => $min_price,
				'currency' => $currency,
			);
		} else {
			$payload['home_options'] = array();
			$payload['home_min']     = null;
			// Derive currency from pickup options when there are no home options.
			$currency = (string) $pickup_options[0]['price']['currency'];
		}

		$payload['pickup_options'] = array();
		$payload['pickup_min']     = null;
		$payload['currency']       = $currency;
		$payload['is_fallback']    = true;

		if ( count( $pickup_options ) > 0 ) {
			usort( $pickup_options, static fn ( array $a, array $b ): int => (int) $a['price']['amount'] <=> (int) $b['price']['amount'] );
			$pickup_prices             = array_map( static fn ( array $o ): int => (int) $o['price']['amount'], $pickup_options );
			$payload['pickup_options'] = $pickup_options;
			$payload['pickup_min']     = array(
				'amount'   => min( $pickup_prices ),
				'currency' => (string) $pickup_options[0]['price']['currency'],
			);
		}

		/**
		 * Filters the fallback delivery options before they are registered.
		 *
		 * @param array<string, mixed> $payload  Synthetic delivery options.
		 *
		 * @return array<string, mixed>
		 */
		return (array) \apply_filters( 'shipbg_fallback_delivery_options', $payload );
	}

	/**
	 * Process delivery options response into WooCommerce shipping rates.
	 *
	 * @param  array<string, mixed> $delivery_options  Delivery options API response.
	 * @param  array<string, mixed> $package           Shipping package.
	 * @param  array<string, mixed> $destination       Destination data.
	 * @return void
	 */
	private function process_delivery_options( array $delivery_options, array $package, array $destination ): void {

		// Block (Gutenberg) checkout uses Option A: native per-carrier rate radios,
		// filtered to the single delivery type the customer toggled (address vs
		// pickup_point). This is a separate emission path so the binary/optimized
		// emitters below — shared with classic checkout, which never sets
		// `shipbg_delivery_type` — keep emitting both delivery types and never
		// lose their pickup rates.
		if ( $this->is_block_checkout_request() ) {
			$this->emit_block_rates( $delivery_options, $package, $destination );
			return;
		}

		if ( \ShipBG\WooCommerce\Settings\CheckoutModeSetting::is_optimized() ) {
			$this->emit_granular_rates( $delivery_options, $package, $destination );
			return;
		}

		$meta_map          = array();
		$home_min          = isset( $delivery_options['home_min'] ) && is_array( $delivery_options['home_min'] ) ? $delivery_options['home_min'] : null;
		$pickup_min        = isset( $delivery_options['pickup_min'] ) && is_array( $delivery_options['pickup_min'] ) ? $delivery_options['pickup_min'] : null;
		$home_min_amount   = isset( $home_min['amount'] ) ? (int) $home_min['amount'] : null;
		$pickup_min_amount = isset( $pickup_min['amount'] ) ? (int) $pickup_min['amount'] : null;
		$currency          = isset( $delivery_options['currency'] ) ? (string) $delivery_options['currency'] : 'BGN';
		$home_options      = isset( $delivery_options['home_options'] ) && is_array( $delivery_options['home_options'] ) ? $delivery_options['home_options'] : array();
		$pickup_options    = isset( $delivery_options['pickup_options'] ) && is_array( $delivery_options['pickup_options'] ) ? $delivery_options['pickup_options'] : array();

		$selected_id       = '';
		$pickup_point_id   = '';
		$pickup_point_name = '';
		$session_holder    = self::wc();
		if ( null !== $session_holder && isset( $session_holder->session ) ) {
			$selected_id       = (string) $session_holder->session->get( 'shipbg_selected_option_id', '' );
			$pickup_point_id   = (string) $session_holder->session->get( 'shipbg_carrier_point_id', '' );
			$pickup_point_name = (string) $session_holder->session->get( 'shipbg_pickup_point_name', '' );
		}

		$selected_carrier_prefix = '';
		if ( '' !== $selected_id ) {
			$selected_carrier_prefix = self::carrier_slug_from_option_id( $selected_id );
		}

		if ( null !== $home_min_amount ) {
			$home_pick = null;
			if ( '' !== $selected_carrier_prefix ) {
				foreach ( $home_options as $opt ) {
					if ( is_array( $opt ) && isset( $opt['carrier'] ) && (string) $opt['carrier'] === $selected_carrier_prefix ) {
						$home_pick = $opt;
						break;
					}
				}
			}
			if ( null === $home_pick ) {
				$home_pick = $this->find_cheapest_option( $home_options );
			}
			$home_carrier            = is_array( $home_pick ) && isset( $home_pick['carrier'] ) ? (string) $home_pick['carrier'] : '';
			$home_service_code       = is_array( $home_pick ) && isset( $home_pick['service_code'] ) ? (string) $home_pick['service_code'] : '';
			$home_carrier_account_id = is_array( $home_pick ) && isset( $home_pick['carrier_account_id'] ) ? (string) $home_pick['carrier_account_id'] : '';
			$home_price              = is_array( $home_pick ) && isset( $home_pick['price'] ) && is_array( $home_pick['price'] ) ? $home_pick['price'] : array();
			$home_rate_amount        = isset( $home_price['amount'] ) && is_numeric( $home_price['amount'] ) ? (string) (int) $home_price['amount'] : '';
			$home_rate_currency      = isset( $home_price['currency'] ) ? (string) $home_price['currency'] : $currency;
			$home_service_type       = ServiceType::from_option(
				is_array( $home_pick ) && isset( $home_pick['service_type'] ) ? (string) $home_pick['service_type'] : '',
				false
			);
			$home_meta               = array(
				'carrier'                    => $home_carrier,
				'service_type'               => $home_service_type,
				'service_code'               => $home_service_code,
				'carrier_account_id'         => $home_carrier_account_id,
				'estimated_days'             => is_array( $home_pick ) && isset( $home_pick['estimated_days'] ) ? (int) $home_pick['estimated_days'] : 0,
				'_shipbg_pickup_point_id'    => '',
				'_shipbg_pickup_point_name'  => '',
				'_shipbg_carrier'            => $home_carrier,
				'_shipbg_service_code'       => $home_service_code,
				'_shipbg_service_type'       => $home_service_type,
				'_shipbg_carrier_account_id' => $home_carrier_account_id,
				'_shipbg_rate_amount'        => $home_rate_amount,
				'_shipbg_rate_currency'      => $home_rate_currency,
				'_shipbg_rate_snapshot'      => is_array( $home_pick ) ? $this->build_rate_snapshot( $home_pick, $home_rate_amount, $home_rate_currency ) : '',
			);

			$label = \__( 'To address', 'shipbg-for-woocommerce' );
			$rate  = array(
				'id'        => 'shipbg_to_address',
				'label'     => $label,
				'cost'      => (string) ( $home_min_amount / 100 ),
				'package'   => $package,
				'meta_data' => $home_meta,
			);

			$this->add_rate( $rate );
			$meta_map[ $rate['id'] ] = $home_meta;
		}

		$destination_country = isset( $destination['country'] ) ? \strtoupper( (string) $destination['country'] ) : '';

		if ( null !== $pickup_min_amount && $this->is_pickup_point_allowed_for_country( $destination_country ) ) {
			$pickup_template = null;
			if ( '' !== $selected_carrier_prefix ) {
				foreach ( $pickup_options as $opt ) {
					if ( is_array( $opt ) && isset( $opt['carrier'] ) && (string) $opt['carrier'] === $selected_carrier_prefix ) {
						$pickup_template = $opt;
						break;
					}
				}
			}
			if ( null === $pickup_template ) {
				$pickup_template = $this->find_cheapest_option( $pickup_options );
			}
			$tpl_carrier            = is_array( $pickup_template ) && isset( $pickup_template['carrier'] ) ? (string) $pickup_template['carrier'] : '';
			$tpl_service_code       = is_array( $pickup_template ) && isset( $pickup_template['service_code'] ) ? (string) $pickup_template['service_code'] : '';
			$tpl_carrier_account_id = is_array( $pickup_template ) && isset( $pickup_template['carrier_account_id'] ) ? (string) $pickup_template['carrier_account_id'] : '';
			$tpl_price              = is_array( $pickup_template ) && isset( $pickup_template['price'] ) && is_array( $pickup_template['price'] ) ? $pickup_template['price'] : array();
			$tpl_rate_amount        = isset( $tpl_price['amount'] ) && is_numeric( $tpl_price['amount'] ) ? (string) (int) $tpl_price['amount'] : '';
			$tpl_rate_currency      = isset( $tpl_price['currency'] ) ? (string) $tpl_price['currency'] : $currency;
			$pickup_service_type    = ServiceType::from_option(
				is_array( $pickup_template ) && isset( $pickup_template['service_type'] ) ? (string) $pickup_template['service_type'] : '',
				true
			);
			$pickup_meta            = array(
				'carrier'                    => $tpl_carrier,
				'service_type'               => $pickup_service_type,
				'service_code'               => $tpl_service_code,
				'carrier_account_id'         => $tpl_carrier_account_id,
				'estimated_days'             => is_array( $pickup_template ) && isset( $pickup_template['estimated_days'] ) ? (int) $pickup_template['estimated_days'] : 0,
				'_shipbg_pickup_point_id'    => $pickup_point_id,
				'_shipbg_pickup_point_name'  => $pickup_point_name,
				'_shipbg_carrier'            => $tpl_carrier,
				'_shipbg_service_code'       => $tpl_service_code,
				'_shipbg_service_type'       => $pickup_service_type,
				'_shipbg_carrier_account_id' => $tpl_carrier_account_id,
				'_shipbg_rate_amount'        => $tpl_rate_amount,
				'_shipbg_rate_currency'      => $tpl_rate_currency,
				'_shipbg_rate_snapshot'      => is_array( $pickup_template ) ? $this->build_rate_snapshot( $pickup_template, $tpl_rate_amount, $tpl_rate_currency ) : '',
			);

			$label = \__( 'To pickup point', 'shipbg-for-woocommerce' );
			$rate  = array(
				'id'        => 'shipbg_pickup_point',
				'label'     => $label,
				'cost'      => (string) ( $pickup_min_amount / 100 ),
				'package'   => $package,
				'meta_data' => $pickup_meta,
			);

			$this->add_rate( $rate );
			$meta_map[ $rate['id'] ] = $pickup_meta;
		}

		$this->store_rate_metadata_in_session( $package, $meta_map );

		$wc = self::wc();
		if ( null !== $wc && isset( $wc->session ) ) {
			$delivery_options['_schema_version'] = SHIPBG_VERSION;
			$wc->session->set( 'shipbg_delivery_options', $delivery_options );
		}
	}

	/**
	 * Optimized-mode rate emission: native WC rates for ShipBG options.
	 *
	 * Replaces the binary `shipbg_to_address` / `shipbg_pickup_point` collapse
	 * with granular rates that the native WC `<ul class="woocommerce-shipping-methods">`
	 * can render as cards (restyled by checkout-optimized.css). Address/home
	 * rates get one native WC rate per backend option and carry the backend
	 * option id in rate meta. Pickup stays grouped by carrier/type because the
	 * concrete pickup point remains selected in the pickup sub-form.
	 *
	 * Pickup options for the same (carrier × delivery_type) are collapsed to ONE
	 * rate — the backend returns pickup options pre-sorted by distance, so the
	 * first one seen represents the nearest pickup point for that carrier. The
	 * specific pickup point can be changed by the customer via the
	 * OptimizedSubFormRenderer search UI.
	 *
	 * @param  array<string, mixed> $delivery_options  Delivery options API response.
	 * @param  array<string, mixed> $package           Shipping package.
	 * @param  array<string, mixed> $destination       Destination data.
	 * @return void
	 */
	private function emit_granular_rates( array $delivery_options, array $package, array $destination ): void {

		$currency            = isset( $delivery_options['currency'] ) ? (string) $delivery_options['currency'] : 'BGN';
		$home_options        = isset( $delivery_options['home_options'] ) && is_array( $delivery_options['home_options'] ) ? $delivery_options['home_options'] : array();
		$pickup_options      = isset( $delivery_options['pickup_options'] ) && is_array( $delivery_options['pickup_options'] ) ? $delivery_options['pickup_options'] : array();
		$destination_country = isset( $destination['country'] ) ? \strtoupper( (string) $destination['country'] ) : '';
		$meta_map            = array();

		foreach ( $home_options as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}
			$rate = $this->build_granular_rate( $option, $currency, $package );
			if ( null !== $rate ) {
				$this->add_rate( $rate );
				$meta_map[ $rate['id'] ] = $rate['meta_data'];
			}
		}

		if ( $this->is_pickup_point_allowed_for_country( $destination_country ) ) {
			$picked_carrier = $this->resolve_selected_carrier();
			$picked_point   = $this->resolve_carrier_point_id();
			$by_kind        = array();
			foreach ( $pickup_options as $option ) {
				if ( ! is_array( $option ) ) {
					continue;
				}
				$carrier       = (string) ( $option['carrier'] ?? '' );
				$delivery_type = (string) ( $option['delivery_type'] ?? '' );
				if ( '' === $carrier || '' === $delivery_type ) {
					continue;
				}
				$kind            = $carrier . ':' . $delivery_type;
				$is_picked_point = (
					$carrier === $picked_carrier
					&& '' !== $picked_point
					&& (string) ( $option['pickup_point_id'] ?? '' ) === $picked_point
				);
				if ( $is_picked_point || ! isset( $by_kind[ $kind ] ) ) {
					$by_kind[ $kind ] = $option;
				}
			}

			foreach ( $by_kind as $option ) {
				$rate = $this->build_granular_rate( $option, $currency, $package );
				if ( null !== $rate ) {
					$this->add_rate( $rate );
					$meta_map[ $rate['id'] ] = $rate['meta_data'];
				}
			}
		}

		$this->store_rate_metadata_in_session( $package, $meta_map );

		$wc = self::wc();
		if ( null !== $wc && isset( $wc->session ) ) {
			$delivery_options['_schema_version'] = SHIPBG_VERSION;
			$wc->session->set( 'shipbg_delivery_options', $delivery_options );
		}
	}

	/**
	 * True when rate calc is being performed for the block (Gutenberg) checkout.
	 *
	 * Three signals, any of which means "the block checkout is the surface":
	 *
	 *  1. A WooCommerce Store API request — every block extensionCartUpdate /
	 *     cart fetch (the re-quote path).
	 *  2. The store's configured Checkout page is the checkout block — the
	 *     canonical production case; needed because the initial page render
	 *     preloads the cart in a NON-Store-API context (`is_store_api_request()`
	 *     is false during `rest_preload_api_request`), so without this the first
	 *     paint would fall back to the binary emitter.
	 *  3. The page currently being rendered contains the checkout block — covers
	 *     a checkout block placed on a non-default page.
	 *
	 * Classic-checkout stores match none of these (their checkout POST is not a
	 * Store API request and their pages carry no checkout block), so the shared
	 * binary/optimized emitters are never affected.
	 */
	private function is_block_checkout_request(): bool {
		return BlockCheckoutContext::is_block_request();
	}

	/**
	 * Block-checkout rate emission: per-carrier rates for the single delivery
	 * type the customer toggled (Option A).
	 *
	 * The Store API extension ({@see ShipBGBlocksExtend}) stores the chosen
	 * delivery type in the `shipbg_delivery_type` session key (`address` |
	 * `pickup_point`, default `address`). This emitter renders the native WC
	 * rate radios for ONLY that delivery type — one rate per carrier — so the
	 * toggle swaps the whole radio set. The specific pickup office is carried in
	 * the session by the extension and written to order meta at placement
	 * (`update_order_from_request`); the rate itself only needs to carry the
	 * carrier / service_code / service_type / account so `store_rate_meta_on_order`
	 * can copy them onto the order.
	 *
	 * Rate ids follow the granular convention `shipbg_<carrier>_<delivery_type>`.
	 *
	 * @param  array<string, mixed> $delivery_options  Delivery options API response.
	 * @param  array<string, mixed> $package           Shipping package.
	 * @param  array<string, mixed> $destination       Destination data.
	 * @return void
	 */
	private function emit_block_rates( array $delivery_options, array $package, array $destination ): void {

		$currency            = isset( $delivery_options['currency'] ) ? (string) $delivery_options['currency'] : 'BGN';
		$home_options        = isset( $delivery_options['home_options'] ) && is_array( $delivery_options['home_options'] ) ? $delivery_options['home_options'] : array();
		$pickup_options      = isset( $delivery_options['pickup_options'] ) && is_array( $delivery_options['pickup_options'] ) ? $delivery_options['pickup_options'] : array();
		$destination_country = isset( $destination['country'] ) ? \strtoupper( (string) $destination['country'] ) : '';
		$meta_map            = array();

		$delivery_type = 'address';
		$wc            = self::wc();
		if ( null !== $wc && isset( $wc->session ) ) {
			$stored        = (string) $wc->session->get( ShipBGBlocksExtend::DELIVERY_TYPE_KEY, 'address' );
			$delivery_type = \in_array( $stored, array( 'address', 'pickup_point' ), true ) ? $stored : 'address';
		}

		if ( 'pickup_point' === $delivery_type && $this->is_pickup_point_allowed_for_country( $destination_country ) ) {
			// One pickup rate per carrier. The backend pre-sorts pickup options by
			// distance, so the first option per carrier is the nearest. When the
			// customer has explicitly picked an office (via the finder / map), that
			// office wins its carrier's slot so the label (office name) and the
			// priced rate are the SAME office — mirrors classic build_recommendations.
			$picked_carrier = '';
			$picked_point   = $this->resolve_carrier_point_id();
			$selected       = ( null !== $wc && isset( $wc->session ) )
				? $wc->session->get( ShipBGBlocksExtend::PICKUP_POINT_KEY, null )
				: null;
			if ( is_array( $selected ) && isset( $selected['carrier'] ) ) {
				$picked_carrier = (string) $selected['carrier'];
			}

			$by_carrier = array();
			foreach ( $pickup_options as $option ) {
				if ( ! is_array( $option ) ) {
					continue;
				}
				$carrier = (string) ( $option['carrier'] ?? '' );
				if ( '' === $carrier ) {
					continue;
				}
				$is_picked_office = (
					$carrier === $picked_carrier
					&& '' !== $picked_point
					&& (string) ( $option['pickup_point_id'] ?? '' ) === $picked_point
				);
				if ( $is_picked_office ) {
					$by_carrier[ $carrier ] = $option; // Picked office overrides closest.
				} elseif ( ! isset( $by_carrier[ $carrier ] ) ) {
					$by_carrier[ $carrier ] = $option; // Else first seen = nearest.
				}
			}

			foreach ( $by_carrier as $option ) {
				$rate = $this->build_granular_rate( $option, $currency, $package, 'block' );
				if ( null !== $rate ) {
					$this->add_rate( $rate );
					$meta_map[ $rate['id'] ] = $rate['meta_data'];
				}
			}
		} else {
			// Address delivery: one home rate per carrier.
			$seen_carriers = array();
			foreach ( $home_options as $option ) {
				if ( ! is_array( $option ) ) {
					continue;
				}
				$carrier = (string) ( $option['carrier'] ?? '' );
				if ( '' === $carrier || isset( $seen_carriers[ $carrier ] ) ) {
					continue;
				}
				$seen_carriers[ $carrier ] = true;

				$rate = $this->build_granular_rate( $option, $currency, $package, 'block' );
				if ( null !== $rate ) {
					$this->add_rate( $rate );
					$meta_map[ $rate['id'] ] = $rate['meta_data'];
				}
			}
		}

		$this->store_rate_metadata_in_session( $package, $meta_map );

		if ( null !== $wc && isset( $wc->session ) ) {
			$delivery_options['_schema_version'] = SHIPBG_VERSION;
			$wc->session->set( 'shipbg_delivery_options', $delivery_options );
		}
	}

	/**
	 * Build a granular WC rate from a single backend option.
	 *
	 * The service_type composite is derived from the carrier's `send_from`
	 * config (office drop-off vs courier pickup) and the recipient delivery
	 * type — not a hardcoded `door` sender. See {@see ServiceType}.
	 *
	 * @param  array<string, mixed> $option        Backend option.
	 * @param  string               $currency      Currency code.
	 * @param  array<string, mixed> $package       Shipping package.
	 * @param  string               $mode          Emission mode tag stored on the rate (`optimized` | `block`).
	 * @return array<string, mixed>|null
	 */
	private function build_granular_rate( array $option, string $currency, array $package, string $mode = 'optimized' ): ?array {

		$carrier       = isset( $option['carrier'] ) ? self::wp_sanitize_title( (string) $option['carrier'] ) : '';
		$delivery_type = isset( $option['delivery_type'] ) ? self::wp_sanitize_title( (string) $option['delivery_type'] ) : '';

		if ( '' === $carrier || '' === $delivery_type ) {
			return null;
		}

		$service_type = ServiceType::from_option(
			isset( $option['service_type'] ) ? (string) $option['service_type'] : '',
			ServiceType::is_pickup( $delivery_type )
		);

		$service_code       = isset( $option['service_code'] ) ? (string) $option['service_code'] : '';
		$carrier_account_id = isset( $option['carrier_account_id'] ) ? (string) $option['carrier_account_id'] : '';
		$option_id          = isset( $option['id'] ) ? (string) $option['id'] : '';
		$price              = isset( $option['price'] ) && is_array( $option['price'] ) ? $option['price'] : array();
		$rate_amount_cents  = isset( $price['amount'] ) && is_numeric( $price['amount'] ) ? (int) $price['amount'] : 0;
		$rate_currency      = isset( $price['currency'] ) ? (string) $price['currency'] : $currency;
		$pickup_point_id    = isset( $option['pickup_point_id'] ) ? (string) $option['pickup_point_id'] : '';
		$location_name      = isset( $option['location_name'] ) ? (string) $option['location_name'] : '';
		$checkout_label     = isset( $option['checkout_label'] ) ? trim( (string) $option['checkout_label'] ) : '';

		// Block pickup rates are labeled with the real office name (location_name)
		// so the native WC radio reads "easybox OMB Варна Св. Ирина" instead of
		// "Sameday — Locker". Zero-fallback: fall back to the carrier — type label
		// only when the backend returns no office name (a real absence), never a
		// fabricated office. Address rates and the classic/optimized modes keep the
		// carrier — type label.
		if ( '' !== $checkout_label ) {
			$label = $checkout_label;
		} elseif ( 'block' === $mode && ServiceType::is_pickup( $delivery_type ) && '' !== $location_name ) {
			$label = $location_name;
		} else {
			$label = $this->build_granular_label( $carrier, $delivery_type );
		}
		$cost = (string) ( $rate_amount_cents / 100 );

		$meta = array(
			'carrier'                    => $carrier,
			'service_type'               => $service_type,
			'service_code'               => $service_code,
			'carrier_account_id'         => $carrier_account_id,
			'estimated_days'             => isset( $option['estimated_days'] ) ? (int) $option['estimated_days'] : 0,
			'_shipbg_pickup_point_id'    => $pickup_point_id,
			'_shipbg_pickup_point_name'  => $location_name,
			'_shipbg_carrier'            => $carrier,
			'_shipbg_option_id'          => $option_id,
			'_shipbg_service_code'       => $service_code,
			'_shipbg_service_type'       => $service_type,
			'_shipbg_carrier_account_id' => $carrier_account_id,
			'_shipbg_delivery_type'      => $delivery_type,
			'_shipbg_rate_amount'        => (string) $rate_amount_cents,
			'_shipbg_rate_currency'      => $rate_currency,
			'_shipbg_rate_snapshot'      => $this->build_rate_snapshot( $option, (string) $rate_amount_cents, $rate_currency ),
			'_shipbg_mode'               => $mode,
		);

		return array(
			'id'        => $this->build_granular_rate_id( $option, $carrier, $delivery_type, $mode ),
			'label'     => $label,
			'cost'      => $cost,
			'package'   => $package,
			'meta_data' => $meta,
		);
	}

	/**
	 * Build the WC rate id for granular/native ShipBG rates.
	 *
	 * Blocks keep the legacy `shipbg_<carrier>_<delivery_type>` ids because the
	 * Store API extension already keys state against those ids. Optimized classic
	 * address/home rates append a deterministic option token so two backend
	 * options for the same carrier/type become distinct native WC choices. Pickup
	 * remains grouped until the pickup-point sub-form is refactored separately.
	 *
	 * @param  array<string, mixed> $option         Backend option.
	 * @param  string               $carrier        Carrier slug.
	 * @param  string               $delivery_type  Delivery type slug.
	 * @param  string               $mode           Emission mode (`optimized` | `block`).
	 * @return string
	 */
	private function build_granular_rate_id( array $option, string $carrier, string $delivery_type, string $mode ): string {
		$base = 'shipbg_' . $carrier . '_' . $delivery_type;

		if ( 'optimized' !== $mode || ServiceType::is_pickup( $delivery_type ) ) {
			return $base;
		}

		$option_id = isset( $option['id'] ) ? trim( (string) $option['id'] ) : '';
		$identity  = '' !== $option_id
			? $option_id
			: (string) wp_json_encode(
				array(
					'carrier'            => $carrier,
					'delivery_type'      => $delivery_type,
					'service_code'       => isset( $option['service_code'] ) ? (string) $option['service_code'] : '',
					'carrier_account_id' => isset( $option['carrier_account_id'] ) ? (string) $option['carrier_account_id'] : '',
					'price'              => isset( $option['price'] ) && is_array( $option['price'] ) ? $option['price'] : array(),
				)
			);

		return $base . '_' . substr( hash( 'sha256', $identity ), 0, 12 );
	}

	/**
	 * Human-readable rate label for the granular mode.
	 *
	 * @param  string $carrier        Carrier slug.
	 * @param  string $delivery_type  Delivery type slug.
	 * @return string
	 */
	private function build_granular_label( string $carrier, string $delivery_type ): string {

		return \sprintf(
			'%s — %s',
			\ucfirst( $carrier ),
			\ucfirst( \str_replace( '_', ' ', $delivery_type ) )
		);
	}

	/**
	 * Build sender payload.     *
	 *
	 * @return array<string, mixed>
	 */
	private function build_sender_payload(): array {
		return array();
	}

	/**
	 * Build recipient payload.
	 *
	 * @param  array<string, mixed> $destination  Destination payload.
	 * @return array<string, mixed>
	 */
	private function build_recipient_payload( array $destination ): array {
		$payload = RecipientAddressMapper::to_shipbg_recipient( $destination );

		$carrier_point_id = $this->resolve_carrier_point_id();

		if ( '' !== $carrier_point_id ) {
			$payload['office_id'] = $carrier_point_id;
		}

		$coords = $this->resolve_recipient_coordinates();
		if ( null !== $coords ) {
			$payload['latitude']  = $coords['latitude'];
			$payload['longitude'] = $coords['longitude'];
		}

		return $payload;
	}

	/**
	 * Read pre-resolved recipient coordinates from the WC session.
	 *
	 * Written by the classic checkout JS after it geocodes the customer's
	 * address via `/wp-json/shipbg/v1/geocode`. Enhanced checkout explicitly
	 * ignores this state and sends `geocode_recipient=false`, so neither the
	 * browser nor the backend performs geo positioning for that experience.
	 *
	 * @return array{latitude: float, longitude: float}|null
	 */
	private function resolve_recipient_coordinates(): ?array {
		if ( \ShipBG\WooCommerce\Settings\CheckoutModeSetting::is_optimized() && ! $this->is_block_checkout_request() ) {
			return null;
		}

		$wc = self::wc();
		if ( null === $wc || ! isset( $wc->session ) ) {
			return null;
		}

		$lat = $wc->session->get( 'shipbg_recipient_lat', '' );
		$lng = $wc->session->get( 'shipbg_recipient_lng', '' );

		if ( '' === (string) $lat || '' === (string) $lng || ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return null;
		}

		return array(
			'latitude'  => (float) $lat,
			'longitude' => (float) $lng,
		);
	}

	/**
	 * Resolve carrier point ID from WooCommerce session.
	 *
	 * Checks both Blocks checkout session key (array with carrier_point_id)
	 * and Classic checkout session key (plain string).
	 *
	 * @return string Carrier point ID or empty string.
	 */
	private function resolve_carrier_point_id(): string {
		$wc = self::wc();

		if ( null === $wc || ! isset( $wc->session ) ) {
			return '';
		}

		// Blocks checkout stores an array with carrier_point_id.
		$blocks_point = $wc->session->get( 'shipbg_selected_pickup_point', null );

		if ( is_array( $blocks_point ) && isset( $blocks_point['carrier_point_id'] ) && '' !== (string) $blocks_point['carrier_point_id'] ) {
			return (string) $blocks_point['carrier_point_id'];
		}

		// Classic checkout stores carrier_point_id as a plain string.
		$classic_point = $wc->session->get( 'shipbg_carrier_point_id', '' );

		if ( '' !== (string) $classic_point ) {
			return (string) $classic_point;
		}

		return '';
	}
	/**
	 * Sum package weight.
	 *
	 * @param  array<string, mixed> $package  Shipping package.
	 */
	private function calculate_package_weight( array $package ): float {
		$default_weight = (float) self::wp_get_option( 'shipbg_default_weight', '1' );
		$total_weight   = 0.0;
		$contents       = isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : array();

		foreach ( $contents as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$product = isset( $item['data'] ) && is_object( $item['data'] ) ? $item['data'] : null;
			if ( ! $product || ! method_exists( $product, 'get_weight' ) ) {
				continue;
			}

			$quantity = isset( $item['quantity'] ) ? max( 1, self::wp_absint( (int) $item['quantity'] ) ) : 1;
			$weight   = (float) $product->get_weight();

			if ( $weight <= 0 ) {
				$weight = $default_weight;
			}

			$total_weight += $weight * $quantity;
		}

		if ( $total_weight <= 0 ) {
			$total_weight = $default_weight;
		}

		$total_weight = (float) self::wp_apply_filters( 'shipbg_package_weight', $total_weight, $package );

		return max( 0.1, $total_weight );
	}

	/**
	 * Build parcel payload.
	 *
	 * @param  array<string, mixed> $package  Shipping package.
	 * @param  float                $weight  Weight.
	 * @return array<string, float>
	 */
	private function build_parcel_payload( array $package, float $weight ): array {
		$dimensions = $this->calculate_package_dimensions( $package );

		$parcel = array(
			'weight' => max( 0.1, $weight ),
			'length' => max( 1.0, $dimensions['length'] ),
			'width'  => max( 1.0, $dimensions['width'] ),
			'height' => max( 1.0, $dimensions['height'] ),
		);

		return ( new UnitConverter() )->convert_parcel( $parcel );
	}

	/**
	 * Compute package dimensions.
	 *
	 * @param  array<string, mixed> $package  Shipping package.
	 * @return array{length: float, width: float, height: float}
	 */
	private function calculate_package_dimensions( array $package ): array {
		$default_length = (float) self::wp_get_option( 'shipbg_default_length', '20' );
		$default_width  = (float) self::wp_get_option( 'shipbg_default_width', '15' );
		$default_height = (float) self::wp_get_option( 'shipbg_default_height', '10' );

		$contents = isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : array();

		$largest = array(
			'length' => 0.0,
			'width'  => 0.0,
			'height' => 0.0,
		);
		$sum     = array(
			'length' => 0.0,
			'width'  => 0.0,
			'height' => 0.0,
		);

		foreach ( $contents as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$product = isset( $item['data'] ) && is_object( $item['data'] ) ? $item['data'] : null;
			if ( ! $product || ! method_exists( $product, 'get_length' ) || ! method_exists( $product, 'get_width' ) || ! method_exists( $product, 'get_height' ) ) {
				continue;
			}

			$quantity = isset( $item['quantity'] ) ? max( 1, self::wp_absint( (int) $item['quantity'] ) ) : 1;
			$length   = max( 0.0, (float) $product->get_length() );
			$width    = max( 0.0, (float) $product->get_width() );
			$height   = max( 0.0, (float) $product->get_height() );

			if ( $length <= 0 ) {
				$length = $default_length;
			}
			if ( $width <= 0 ) {
				$width = $default_width;
			}
			if ( $height <= 0 ) {
				$height = $default_height;
			}

			$largest['length'] = max( $largest['length'], $length );
			$largest['width']  = max( $largest['width'], $width );
			$largest['height'] = max( $largest['height'], $height );

			$sum['length'] += $length * $quantity;
			$sum['width']  += $width * $quantity;
			$sum['height'] += $height * $quantity;
		}

		$strategy   = (string) self::wp_apply_filters( 'shipbg_package_dimensions_strategy', 'largest', $package );
		$dimensions = 'sum' === $strategy ? $sum : $largest;

		if ( $dimensions['length'] <= 0 && $dimensions['width'] <= 0 && $dimensions['height'] <= 0 ) {
			$dimensions = array(
				'length' => $default_length,
				'width'  => $default_width,
				'height' => $default_height,
			);
		}

		return $dimensions;
	}

	/**
	 * Build options payload.
	 *
	 * @return array<string, mixed>
	 */
	private function build_rate_options(): array {
		$options = array();
		$wc      = self::wc();

		if ( null !== $wc && isset( $wc->session ) ) {
			$payment_method = (string) $wc->session->get( 'chosen_payment_method', '' );

			if ( 'cod' === $payment_method && isset( $wc->cart ) ) {
				// Shipping has not been determined yet, so derive the payable
				// non-shipping amount from WooCommerce's calculated totals.
				$cod_amount = (float) $wc->cart->get_cart_contents_total()
					+ (float) $wc->cart->get_cart_contents_tax()
					+ (float) $wc->cart->get_fee_total()
					+ (float) $wc->cart->get_fee_tax();
				if ( $cod_amount > 0 ) {
					$options['cod_amount'] = $cod_amount;
				}
			}
		}

		// Speedy declared-value (insurance) toggle: when the merchant enables
		// it, checkout quotes must carry the same goods value the order
		// metabox auto-seeds (order subtotal), so the customer-facing price
		// already includes the insurance premium the label will be priced
		// with. With the toggle off no declared value is sent and the backend
		// gates the insurance service off on both paths.
		if ( null !== $wc && isset( $wc->cart ) ) {
			$carrier_defaults = $this->build_checkout_carrier_options();
			if ( ! empty( $carrier_defaults['speedy']['declared_value_enabled'] ) || ! empty( $carrier_defaults['sameday']['declared_value_enabled'] ) ) {
				$declared_value = (float) $wc->cart->get_subtotal();
				if ( $declared_value > 0 ) {
					// Backend reads options.declared_value as integer cents (rate
					// + create both divide by 100). Send cents so a whole-BGN cart
					// (e.g. 150.00) isn't mis-read as 150 cents by the normalizer.
					$options['declared_value'] = (int) round( $declared_value * 100 );
				}
			}
		}

		return $options;
	}

	/**
	 * Check whether pickup-point delivery is allowed for the given country.
	 *
	 * Reads the `shipbg_pickup_point_countries` option (set on the General
	 * settings page). When the option is empty or not set, pickup-point
	 * delivery is allowed for all countries.
	 *
	 * @param  string $country_code  ISO 3166-1 alpha-2 country code.
	 * @return bool
	 */
	private function is_pickup_point_allowed_for_country( string $country_code ): bool {
		// ShipBG pickup-point service is only available in BG, GR, and RO —
		// these are the default countries; admins can override via the
		// `shipbg_pickup_point_countries` option on the settings page.
		$allowed = self::wp_get_option( 'shipbg_pickup_point_countries', array( 'BG', 'GR', 'RO' ) );
		$allowed = is_array( $allowed ) ? $allowed : array();

		if ( empty( $allowed ) ) {
			return true;
		}

		return \in_array( \strtoupper( $country_code ), $allowed, true );
	}

	/**
	 * Whether ShipBG should calculate checkout rates for this destination.
	 *
	 * @param  array<string, mixed> $destination WooCommerce package destination.
	 * @return bool
	 */
	private function is_supported_destination_country( array $destination ): bool {
		$country_code = isset( $destination['country'] ) ? \strtoupper( trim( (string) $destination['country'] ) ) : '';

		return '' !== $country_code;
	}

	/**
	 * Resolve enabled carrier slugs.
	 *
	 * @return array<int, string>
	 */
	private function get_enabled_carrier_slugs(): array {
		$slugs = array();

		try {
			$accounts = $this->carrier_service->get_active_carriers();
		} catch ( \Throwable $exception ) {
			$accounts = array();
			unset( $exception );
		}

		foreach ( $accounts as $account ) {
			if ( is_array( $account ) && ! empty( $account['carrier'] ) ) {
				$slugs[] = self::wp_sanitize_title( (string) $account['carrier'] );
			}
		}

		$slugs   = CarrierService::normalize_carrier_slugs( array_values( array_unique( array_filter( $slugs ) ) ) );
		$allowed = CarrierService::get_checkout_enabled_carriers();

		if ( empty( $allowed ) ) {
			return $slugs;
		}

		return array_values( array_intersect( $slugs, $allowed ) );
	}

	/**
	 * Persist rate metadata in session.
	 *
	 * @param  array<string, mixed>                $package  Package payload.
	 * @param  array<string, array<string, mixed>> $rate_map  Rate metadata map.
	 */
	private function store_rate_metadata_in_session( array $package, array $rate_map ): void {
		$wc = self::wc();
		if ( null === $wc || ! isset( $wc->session ) || empty( $rate_map ) ) {
			return;
		}

		$session_data                                    = $wc->session->get( self::SESSION_RATE_META_KEY, array() );
		$session_data                                    = is_array( $session_data ) ? $session_data : array();
		$session_data[ $this->hash_package( $package ) ] = $rate_map;

		$wc->session->set( self::SESSION_RATE_META_KEY, $session_data );
	}

	/**
	 * Build order context for pricing rule evaluation.
	 *
	 * Reads order_total, product categories, and shipping classes from the WooCommerce package.
	 *
	 * @param  array<string, mixed> $package  WooCommerce shipping package.
	 * @return array<string, mixed>
	 */
	private function build_order_context( array $package ): array {
		$contents = isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : array();

		// contents_cost is the subtotal of the package excluding tax, in the store currency.
		// Fall back to summing line totals when contents_cost is unavailable.
		if ( isset( $package['contents_cost'] ) && is_numeric( $package['contents_cost'] ) ) {
			$total_float = (float) $package['contents_cost'];
		} else {
			$total_float = 0.0;
			foreach ( $contents as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$total_float += isset( $item['line_total'] ) && is_numeric( $item['line_total'] )
					? (float) $item['line_total']
					: 0.0;
			}
		}

		$order_total_cents = (int) round( $total_float * 100 );

		// Collect unique product category slugs from the package contents.
		// Batched into a single wp_get_object_terms() call so the cart-wide
		// lookup is one query rather than N queries (one per line item).
		$product_ids = array();
		foreach ( $contents as $item ) {
			if ( is_array( $item ) && ! empty( $item['product_id'] ) ) {
				$product_ids[] = (int) $item['product_id'];
			}
		}

		$categories = array();
		if ( ! empty( $product_ids ) ) {
			$terms = self::wp_get_object_terms(
				array_values( array_unique( $product_ids ) ),
				'product_cat',
				array( 'fields' => 'slugs' )
			);
			if ( is_array( $terms ) ) {
				$categories = $terms;
			}
		}

		$shipping_classes = array();
		foreach ( $contents as $item ) {
			$product = is_array( $item ) ? ( $item['data'] ?? null ) : null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			$shipping_class = $product->get_shipping_class();
			if ( '' !== $shipping_class ) {
				$shipping_classes[] = $shipping_class;
			}
		}

		$enhanced_classic_checkout = \ShipBG\WooCommerce\Settings\CheckoutModeSetting::is_optimized() && ! $this->is_block_checkout_request();
		$context                   = array(
			'order_total'              => $order_total_cents,
			'product_categories'       => array_values( array_unique( $categories ) ),
			'product_shipping_classes' => array_values( array_unique( $shipping_classes ) ),
			'display_currency'         => self::wp_get_woocommerce_currency(),
			'geocode_recipient'        => ! $enhanced_classic_checkout,
		);

		$carrier_options = $this->build_checkout_carrier_options();
		if ( ! empty( $carrier_options ) ) {
			$context['carrier_options'] = $carrier_options;
		}

		return $context;
	}

	/**
	 * Build carrier-specific options from carrier account default settings.
	 *
	 * Reads saved defaults (SMS notification, payment side, payer, etc.) from
	 * the carrier accounts API so that checkout rate calculations match the
	 * rates a merchant would see when creating a shipment from the admin.
	 *
	 * Results are cached for the duration of the request via static variable.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function build_checkout_carrier_options(): array {
		static $cached_defaults = null;

		if ( null === $cached_defaults ) {
			$cached_defaults = $this->build_carrier_defaults();
		}

		$options          = $cached_defaults;
		$selected_carrier = $this->resolve_selected_carrier();
		$carrier_point_id = $this->resolve_carrier_point_id();

		if ( '' !== $selected_carrier && '' !== $carrier_point_id ) {
			$existing                     = isset( $options[ $selected_carrier ] ) && is_array( $options[ $selected_carrier ] )
				? $options[ $selected_carrier ]
				: array();
			$existing['pickup_point_id']  = $carrier_point_id;
			$options[ $selected_carrier ] = $existing;
		}

		return $options;
	}

	/**
	 * Resolve the carrier slug encoded in the customer's selected option id.
	 *
	 * Used to thread the user's pickup-point choice into the correct
	 * `carrier_options[carrier].pickup_point_id` slot on the next
	 * `/checkout/options` call.
	 */
	private function resolve_selected_carrier(): string {
		$wc = self::wc();

		if ( null === $wc || ! isset( $wc->session ) ) {
			return '';
		}

		$blocks_point = $wc->session->get( 'shipbg_selected_pickup_point', null );
		if ( is_array( $blocks_point ) && isset( $blocks_point['carrier'] ) && '' !== (string) $blocks_point['carrier'] ) {
			return (string) $blocks_point['carrier'];
		}

		$selected = (string) $wc->session->get( 'shipbg_selected_option_id', '' );
		if ( '' !== $selected ) {
			return self::carrier_slug_from_option_id( $selected );
		}

		$chosen = $wc->session->get( 'chosen_shipping_methods', array() );
		$chosen = is_array( $chosen ) && isset( $chosen[0] ) ? (string) $chosen[0] : '';
		$meta   = $this->session_rate_meta_for_rate_id( $chosen );
		if ( ServiceType::is_pickup( isset( $meta['_shipbg_delivery_type'] ) ? (string) $meta['_shipbg_delivery_type'] : '' ) ) {
			$carrier = isset( $meta['_shipbg_carrier'] ) ? (string) $meta['_shipbg_carrier'] : (string) ( $meta['carrier'] ?? '' );
			if ( '' !== $carrier ) {
				return $carrier;
			}
		}

		if ( self::is_pickup_rate_id( $chosen ) ) {
			return self::carrier_slug_from_option_id( $chosen );
		}

		return '';
	}

	/**
	 * Read cached ShipBG rate meta for a Woo shipping rate id.
	 *
	 * @param  string $rate_id Woo shipping rate id.
	 * @return array<string, mixed>
	 */
	private function session_rate_meta_for_rate_id( string $rate_id ): array {
		if ( '' === $rate_id ) {
			return array();
		}

		$wc = self::wc();
		if ( null === $wc || ! isset( $wc->session ) ) {
			return array();
		}

		$all_meta = $wc->session->get( self::SESSION_RATE_META_KEY, array() );
		$all_meta = is_array( $all_meta ) ? $all_meta : array();
		$base     = (string) preg_replace( '/:\d+$/', '', $rate_id );

		foreach ( $all_meta as $package_meta ) {
			if ( ! is_array( $package_meta ) ) {
				continue;
			}

			foreach ( array( $rate_id, $base ) as $candidate ) {
				if ( isset( $package_meta[ $candidate ] ) && is_array( $package_meta[ $candidate ] ) ) {
					return $package_meta[ $candidate ];
				}
			}
		}

		return array();
	}

	/**
	 * Extract the canonical carrier slug from a selected-option id.
	 *
	 * Two formats reach this method depending on checkout mode:
	 *
	 * - Optimized / custom-theme checkout emits the WC rate id, optionally
	 *   suffixed with the chosen pickup point: `shipbg_<carrier>_<type>` or
	 *   `shipbg_<carrier>_<type>:<pointId>` (e.g. `shipbg_econt_office:39816`).
	 *   The carrier is the second underscore-delimited segment, matching the
	 *   rate-id parsing in RateRowRenderer and OptimizedSubFormRenderer.
	 * - Fallback rates emit `fallback_<carrier>_<type>` (e.g.
	 *   `fallback_econt_office`). The real chosen carrier is still the middle
	 *   segment; the order carrier is later stored as `fallback`.
	 * - Standard checkout emits the backend delivery-option id
	 *   `<carrier>:<service>:<type>:<pointId>` (e.g. `econt:1:office:39816`).
	 *   The carrier is the first colon-delimited segment.
	 *
	 * Returning the rate id verbatim (the old `strtok($id, ':')` behaviour)
	 * threaded the chosen pickup_point_id under a bogus
	 * `carrier_options['shipbg_econt_office']` key that the backend ignores, so
	 * the per-office re-quote never happened and checkout kept charging the
	 * nearest-office representative price instead of the office the customer
	 * actually picked.
	 *
	 * @param  string $selected_option_id  Composite selection id from the session.
	 * @return string Canonical carrier slug, or empty string when unresolved.
	 */
	private static function carrier_slug_from_option_id( string $selected_option_id ): string {
		if ( '' === $selected_option_id ) {
			return '';
		}

		$head = (string) strtok( $selected_option_id, ':' );
		if ( '' === $head ) {
			return '';
		}

		if ( 0 === strpos( $head, 'shipbg_' ) ) {
			$parts = explode( '_', $head );

			return isset( $parts[1] ) ? (string) $parts[1] : '';
		}

		if ( 0 === strpos( $head, 'fallback_' ) ) {
			$parts = explode( '_', $head );

			return isset( $parts[1] ) ? (string) $parts[1] : '';
		}

		return $head;
	}

	/**
	 * Determine whether a ShipBG native rate id represents pickup delivery.
	 *
	 * @param  string $rate_id  Woo shipping rate id.
	 * @return bool
	 */
	private static function is_pickup_rate_id( string $rate_id ): bool {
		if ( '' === $rate_id ) {
			return false;
		}

		$head = (string) strtok( $rate_id, ':' );
		if ( 0 !== strpos( $head, 'shipbg_' ) ) {
			return false;
		}

		$parts         = explode( '_', $head );
		$delivery_type = (string) end( $parts );

		return ServiceType::is_pickup( $delivery_type );
	}

	/**
	 * Load per-account defaults that don't change within a request.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function build_carrier_defaults(): array {
		$cached   = array();
		$accounts = array();

		try {
			$client   = self::build_api_client();
			$service  = new CarrierService( $client );
			$accounts = $service->list_accounts();
		} catch ( \Throwable $e ) {
			// Never let our plugin crash the checkout. If the ShipBG API is
			// down or returns an unexpected error, we simply offer no rates
			// so other shipping methods can still render.
			Logger::error( 'calculate_shipping failed: ' . $e->getMessage() );
			return $cached;
		}

		foreach ( $accounts as $account ) {
			if ( empty( $account['is_active'] ) ) {
				continue;
			}

			$carrier  = $account['carrier'] ?? '';
			$settings = isset( $account['settings'] ) && is_array( $account['settings'] ) ? $account['settings'] : array();

			if ( 'econt' === $carrier ) {
				$defaults = isset( $settings['econt_defaults'] ) && is_array( $settings['econt_defaults'] )
					? $settings['econt_defaults']
					: array();

				$econt = array();
				if ( ! empty( $defaults['payment_side'] ) ) {
					$econt['payment_side'] = $defaults['payment_side'];
				}
				if ( ! empty( $defaults['payment_method'] ) ) {
					$econt['payment_method'] = $defaults['payment_method'];
				}
				if ( ! empty( $defaults['sms_notification'] ) ) {
					$econt['sms_notification'] = true;
				}
				if ( ! empty( $defaults['pay_after'] ) ) {
					$econt['pay_after'] = $defaults['pay_after'];
				}
				if ( ! empty( $defaults['cod_agreement_num'] ) ) {
					$econt['cod_agreement_num'] = $defaults['cod_agreement_num'];
				}
				if ( ! empty( $defaults['saturday_delivery'] ) ) {
					$econt['saturday_delivery'] = true;
				}
				if ( ! empty( $defaults['label_type'] ) ) {
					$econt['label_type'] = $defaults['label_type'];
				}
				if ( ! empty( $defaults['delivery_to_floor'] ) ) {
					$econt['delivery_to_floor'] = true;
				}
				if ( ! empty( $defaults['holiday_delivery_day'] ) ) {
					$econt['holiday_delivery_day'] = $defaults['holiday_delivery_day'];
				}
				$econt_send_from = $defaults['send_from'] ?? '';
				if ( 'office' === $econt_send_from && ! empty( $defaults['sender_office_code'] ) ) {
					$econt['send_from']          = 'office';
					$econt['sender_office_code'] = (string) $defaults['sender_office_code'];
				}

				if ( ! empty( $econt ) ) {
					$cached['econt'] = $econt;
				}
			} elseif ( 'speedy' === $carrier ) {
				$defaults = isset( $settings['speedy_defaults'] ) && is_array( $settings['speedy_defaults'] )
					? $settings['speedy_defaults']
					: array();

				$speedy    = array();
				$send_from = $defaults['send_from'] ?? '';
				if ( 'office' === $send_from && ! empty( $defaults['sender_office_id'] ) ) {
					$speedy['send_from']        = 'office';
					$speedy['sender_office_id'] = $defaults['sender_office_id'];
				}
				if ( ! empty( $defaults['payer'] ) ) {
					$speedy['payer'] = $defaults['payer'];
				}
				if ( ! empty( $defaults['cod_payer'] ) ) {
					$speedy['cod_payer'] = $defaults['cod_payer'];
				}
				if ( ! empty( $defaults['declared_value_payer'] ) ) {
					$speedy['declared_value_payer'] = $defaults['declared_value_payer'];
				}
				if ( ! empty( $defaults['saturday_delivery'] ) ) {
					$speedy['saturday_delivery'] = true;
				}
				if ( ! empty( $defaults['declared_value_enabled'] ) ) {
					$speedy['declared_value_enabled'] = true;
				}

				if ( ! empty( $speedy ) ) {
					$cached['speedy'] = $speedy;
				}
			} elseif ( 'boxnow' === $carrier ) {
				$defaults = isset( $settings['boxnow_defaults'] ) && is_array( $settings['boxnow_defaults'] )
					? $settings['boxnow_defaults']
					: array();

				$boxnow = array();
				// COD requires a BoxNow contract with COD enabled (API error
				// P411 otherwise). The `cod_enabled` setting is that gate: only
				// honour a `cod` payment mode when the merchant has switched it
				// on, otherwise force `prepaid` so we never attempt an
				// ineligible COD delivery.
				$cod_enabled = ! empty( $defaults['cod_enabled'] );
				if ( ! empty( $defaults['payment_mode'] ) ) {
					$boxnow['payment_mode'] = ( 'cod' === $defaults['payment_mode'] && ! $cod_enabled )
						? 'prepaid'
						: $defaults['payment_mode'];
				}
				if ( ! empty( $defaults['parcel_size'] ) ) {
					$boxnow['parcel_size'] = (int) $defaults['parcel_size'];
				}
				if ( ! empty( $defaults['allow_return'] ) ) {
					$boxnow['allow_return'] = true;
				}
				if ( ! empty( $defaults['notify_on_accepted'] ) ) {
					$boxnow['notify_on_accepted'] = $defaults['notify_on_accepted'];
				}
				if ( ! empty( $defaults['notify_sms_on_accepted'] ) ) {
					$boxnow['notify_sms_on_accepted'] = $defaults['notify_sms_on_accepted'];
				}
				if ( ! empty( $defaults['notify_customer_on_accepted_email'] ) ) {
					$boxnow['notify_on_accepted_email'] = true;
				}
				if ( ! empty( $defaults['notify_customer_on_accepted_sms'] ) ) {
					$boxnow['notify_on_accepted_sms'] = true;
				}

				if ( ! empty( $boxnow ) ) {
					$cached['boxnow'] = $boxnow;
				}
			} elseif ( 'sameday' === $carrier ) {
				$defaults = isset( $settings['sameday_defaults'] ) && is_array( $settings['sameday_defaults'] )
					? $settings['sameday_defaults']
					: array();

				// Insurance toggle: mirrors the Speedy declared-value gate so
				// checkout quotes and metabox recalculations price identically.
				if ( ! empty( $defaults['declared_value_enabled'] ) ) {
					$cached['sameday'] = array( 'declared_value_enabled' => true );
				}
			} elseif ( 'postone' === $carrier ) {
				$defaults = isset( $settings['postone_defaults'] ) && is_array( $settings['postone_defaults'] )
					? $settings['postone_defaults']
					: array();

				$postone = array();
				if ( ! empty( $defaults['receiver_vat_number'] ) ) {
					$postone['receiver_vat_number'] = $defaults['receiver_vat_number'];
				}

				// Insurance is a rate-affecting PostOne getPrice field. Forward the
				// merchant default so checkout quotes match the price the
				// metabox-created shipment is billed at; otherwise an insured order
				// is under-quoted at checkout and the merchant absorbs the delta.
				// Empty string is the "none" sentinel for the insurance select.
				if ( isset( $defaults['insurance'] ) && '' !== $defaults['insurance'] ) {
					$postone['insurance'] = $defaults['insurance'];
				}

				if ( ! empty( $postone ) ) {
					$cached['postone'] = $postone;
				}
			} elseif ( 'direx' === $carrier ) {
				$defaults = isset( $settings['direx_defaults'] ) && is_array( $settings['direx_defaults'] )
					? $settings['direx_defaults']
					: array();

				$direx = array();
				if ( ! empty( $defaults['receiver_vat_number'] ) ) {
					$direx['receiver_vat_number'] = $defaults['receiver_vat_number'];
				}

				// Insurance + COD method are rate-affecting Direx getPrice fields.
				// Forward the merchant defaults so checkout quotes match the price
				// the metabox-created shipment is billed at (otherwise an insured
				// or COD order is under-quoted at checkout and the merchant absorbs
				// the delta). Empty string is the "none" sentinel for both selects.
				if ( isset( $defaults['insurance'] ) && '' !== $defaults['insurance'] ) {
					$direx['insurance'] = $defaults['insurance'];
				}

				if ( isset( $defaults['cod_method'] ) && '' !== $defaults['cod_method'] ) {
					$direx['cod_method'] = $defaults['cod_method'];
				}

				if ( ! empty( $direx ) ) {
					$cached['direx'] = $direx;
				}
			}
		}

		return $cached;
	}

	/**
	 * Build deterministic package hash.
	 *
	 * @param  array<string, mixed> $package  Package payload.
	 */
	private function hash_package( array $package ): string {
		$destination = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : array();
		$contents    = isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : array();

		$fingerprint = array();
		foreach ( $contents as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$fingerprint[] = sprintf(
				'%d:%d:%d',
				(int) ( $item['product_id'] ?? 0 ),
				(int) ( $item['variation_id'] ?? 0 ),
				(int) ( $item['quantity'] ?? 1 )
			);
		}

		$payload = self::wp_json_encode( array( $destination, $fingerprint ) );

		return md5( false !== $payload ? $payload : '' );
	}

	/**
	 * Register ShipBG method in WooCommerce.
	 *
	 * @param  array<string, mixed> $methods  Existing methods.
	 * @return array<string, mixed>
	 */
	public static function register_shipping_method( array $methods ): array {
		$methods['shipbg'] = __CLASS__;

		return $methods;
	}

	/**
	 * Build package hash from mixed payload.
	 *
	 * @param  mixed $package  Package payload.
	 */
	private static function hash_package_static( $package ): string {
		if ( ! is_array( $package ) ) {
			return md5( '' );
		}

		$destination = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : array();
		$contents    = isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : array();

		$fingerprint = array();
		foreach ( $contents as $item ) {
			if ( is_array( $item ) ) {
				$fingerprint[] = sprintf( '%d:%d:%d', (int) ( $item['product_id'] ?? 0 ), (int) ( $item['variation_id'] ?? 0 ), (int) ( $item['quantity'] ?? 1 ) );
			}
		}

		$payload = self::wp_json_encode( array( $destination, $fingerprint ) );

		return md5( false !== $payload ? $payload : '' );
	}

	/**
	 * Build API client from settings.
	 */
	private static function build_api_client(): Client {
		$auth = new AuthService();

		return new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $auth->get_token() );
	}

	/**
	 * Cast positive integer.
	 *
	 * @param  int $value  Input value.
	 */
	private static function wp_absint( int $value ): int {
		if ( \function_exists( 'absint' ) ) {
			return (int) \call_user_func( 'absint', $value );
		}

		return max( 0, $value );
	}

	/**
	 * Register action callback safely.
	 *
	 * @param  string   $hook  Action hook.
	 * @param  callable $callback  Callback.
	 */
	private static function wp_add_action( string $hook, callable $callback ): void {
		if ( \function_exists( 'add_action' ) ) {
			\call_user_func( 'add_action', $hook, $callback );
		}
	}

	/**
	 * Sanitize slug-like string.
	 *
	 * @param  string $value  Input.
	 */
	private static function wp_sanitize_title( string $value ): string {
		if ( \function_exists( 'sanitize_title' ) ) {
			return (string) \call_user_func( 'sanitize_title', $value );
		}

		$sanitized = \preg_replace( '/[^a-z0-9_\-]+/', '-', $value );

		if ( ! \is_string( $sanitized ) ) {
			$sanitized = '';
		}

		return \strtolower( $sanitized );
	}

	/**
	 * Get WooCommerce instance.
	 *
	 * @return object|null
	 */
	private static function wc() {
		if ( \function_exists( 'WC' ) ) {
			$wc = \call_user_func( 'WC' );

			return \is_object( $wc ) ? $wc : null;
		}

		return null;
	}

	/**
	 * Run filter callback safely.
	 *
	 * @param  string $hook  Filter hook.
	 * @param  mixed  $value  Initial value.
	 * @param  mixed  ...$args  Extra args.
	 * @return mixed
	 */
	private static function wp_apply_filters( string $hook, $value, ...$args ) {
		if ( \function_exists( 'apply_filters' ) ) {
			return \call_user_func_array( 'apply_filters', \array_merge( array( $hook, $value ), $args ) );
		}

		return $value;
	}

	/**
	 * Read option safely.
	 *
	 * @param  string $key  Option key.
	 * @param  mixed  $default_value  Default value.
	 * @return mixed
	 */
	private static function wp_get_option( string $key, $default_value = '' ) {
		if ( \function_exists( 'get_option' ) ) {
			return \call_user_func( 'get_option', $key, $default_value );
		}

		return $default_value;
	}

	/**
	 * Generate a random integer using WordPress helper when available.
	 *
	 * @return int
	 */
	private static function wp_rand(): int {
		if ( \function_exists( 'wp_rand' ) ) {
			return (int) \call_user_func( 'wp_rand' );
		}

		return \random_int( 0, PHP_INT_MAX );
	}

	/**
	 * Read product taxonomy terms safely.
	 *
	 * @param  int    $object_id Taxonomy object ID.
	 * @param  string $taxonomy  Taxonomy slug.
	 * @return mixed
	 */
	private static function wp_get_the_terms( int $object_id, string $taxonomy ) {
		if ( \function_exists( 'get_the_terms' ) ) {
			return \call_user_func( 'get_the_terms', $object_id, $taxonomy );
		}

		return false;
	}

	/**
	 * Read taxonomy terms for multiple objects in a single batched call.
	 *
	 * @param  array<int, int>      $object_ids  Object IDs (e.g. product IDs).
	 * @param  string               $taxonomy    Taxonomy slug.
	 * @param  array<string, mixed> $args        Optional get_terms() args.
	 * @return mixed
	 */
	private static function wp_get_object_terms( array $object_ids, string $taxonomy, array $args = array() ) {
		if ( \function_exists( 'wp_get_object_terms' ) ) {
			return \call_user_func( 'wp_get_object_terms', $object_ids, $taxonomy, $args );
		}

		return array();
	}

	/**
	 * Read active WooCommerce display currency safely.
	 *
	 * @return string
	 */
	private static function wp_get_woocommerce_currency(): string {
		if ( \function_exists( 'get_woocommerce_currency' ) ) {
			return (string) \call_user_func( 'get_woocommerce_currency' );
		}

		return 'BGN';
	}

	/**
	 * Find the cheapest option from a delivery options array.
	 *
	 * @param  array<int, array<string, mixed>> $options Delivery options.
	 * @return array<string, mixed>|null The cheapest option, or null if empty.
	 */
	private function find_cheapest_option( array $options ): ?array {
		if ( empty( $options ) ) {
			return null;
		}

		$cheapest = null;
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) || ! isset( $option['price'] ) || ! is_array( $option['price'] ) || ! isset( $option['price']['amount'] ) ) {
				continue;
			}
			if ( null === $cheapest || (int) $option['price']['amount'] < (int) $cheapest['price']['amount'] ) {
				$cheapest = $option;
			}
		}

		return $cheapest;
	}

	/**
	 * Encode JSON safely.
	 *
	 * @param  mixed $value  Encoded value.
	 * @return string|false
	 */
	private static function wp_json_encode( $value ) {
		if ( \function_exists( 'wp_json_encode' ) ) {
			return \call_user_func( 'wp_json_encode', $value );
		}

		return false;
	}
}
