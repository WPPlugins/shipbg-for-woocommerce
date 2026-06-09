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
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Core\Logger;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\RateService;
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
	 * Calculation request token used to detect stale async responses.
	 *
	 * @var string
	 */
	private string $calc_request_token = '';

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
		$this->calc_request_token = (string) \microtime( true ) . '_' . self::wp_rand();
		$transient_key            = $this->get_calc_sequence_key();
		\set_transient( $transient_key, $this->calc_request_token, 120 );

		$destination = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : array();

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

		// Fallback safety net: when the live rate-calc returns nothing OR the
		// backend call failed (backend down, carrier API timeouts, destination
		// unsupported) we inject flat rates for every carrier the merchant
		// enabled in Settings → Fallback Rates. Without this the customer would
		// see "no shipping methods available" and likely abandon the cart.
		if ( null === $delivery_options || $this->is_delivery_options_empty( $delivery_options ) ) {
			$delivery_options = $this->build_fallback_delivery_options( $delivery_options );
		}

		if ( null !== $delivery_options ) {
			$this->process_delivery_options( $delivery_options, $package, $destination );
		}
	}

	/**
	 * True if the delivery-options payload has neither home nor pickup rates.
	 *
	 * @param  array<string, mixed> $delivery_options  Backend response.
	 */
	private function is_delivery_options_empty( array $delivery_options ): bool {
		$home   = isset( $delivery_options['home_options'] ) && is_array( $delivery_options['home_options'] ) ? $delivery_options['home_options'] : array();
		$pickup = isset( $delivery_options['pickup_options'] ) && is_array( $delivery_options['pickup_options'] ) ? $delivery_options['pickup_options'] : array();

		return count( $home ) === 0 && count( $pickup ) === 0;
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

		$snapshot = array(
			'rate_source'    => isset( $option['rate_source'] ) ? (string) $option['rate_source'] : 'carrier',
			'applied_rules'  => isset( $option['applied_rules'] ) && is_array( $option['applied_rules'] ) ? $option['applied_rules'] : array(),
			'base_amount'    => $base_amount,
			'final_amount'   => (int) $final_amount,
			'currency'       => $currency,
			'snapshotted_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'carrier'        => isset( $option['carrier'] ) ? (string) $option['carrier'] : '',
			'service_code'   => isset( $option['service_code'] ) ? (string) $option['service_code'] : '',
		);

		return (string) wp_json_encode( $snapshot );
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
		$carriers = CarrierService::filter_available_carriers( array( 'speedy', 'econt', 'sameday', 'boxnow', 'bgpost', 'a1post', 'postone' ) );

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
	 * Get the transient key for per-customer shipping calculation sequence.
	 *
	 * @return string
	 */
	private function get_calc_sequence_key(): string {
		$customer_id = 'guest';
		$wc          = self::wc();
		if ( null !== $wc && isset( $wc->session ) ) {
			$customer_id = (string) $wc->session->get_customer_id();
		}

		return 'shipbg_calc_seq_' . $customer_id;
	}

	/**
	 * Check whether the current calculation request is the latest one.
	 *
	 * @return bool
	 */
	private function is_latest_calc_request(): bool {
		return \get_transient( $this->get_calc_sequence_key() ) === $this->calc_request_token;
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
			$parts                   = explode( ':', $selected_id );
			$selected_carrier_prefix = isset( $parts[0] ) ? (string) $parts[0] : '';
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
	 * Optimized-mode rate emission: one WC rate per (carrier × delivery_type).
	 *
	 * Replaces the binary `shipbg_to_address` / `shipbg_pickup_point` collapse
	 * with granular rates that the native WC `<ul class="woocommerce-shipping-methods">`
	 * can render as cards (restyled by checkout-optimized.css). Each rate id
	 * follows `shipbg_<carrier>_<delivery_type>` (e.g. `shipbg_speedy_office`).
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
			$seen_kinds = array();
			foreach ( $pickup_options as $option ) {
				if ( ! is_array( $option ) ) {
					continue;
				}
				$carrier       = (string) ( $option['carrier'] ?? '' );
				$delivery_type = (string) ( $option['delivery_type'] ?? '' );
				if ( '' === $carrier || '' === $delivery_type ) {
					continue;
				}
				$kind = $carrier . ':' . $delivery_type;
				if ( isset( $seen_kinds[ $kind ] ) ) {
					continue;
				}
				$seen_kinds[ $kind ] = true;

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
	 * Build a granular WC rate from a single backend option.
	 *
	 * The service_type composite is derived from the carrier's `send_from`
	 * config (office drop-off vs courier pickup) and the recipient delivery
	 * type — not a hardcoded `door` sender. See {@see ServiceType}.
	 *
	 * @param  array<string, mixed> $option        Backend option.
	 * @param  string               $currency      Currency code.
	 * @param  array<string, mixed> $package       Shipping package.
	 * @return array<string, mixed>|null
	 */
	private function build_granular_rate( array $option, string $currency, array $package ): ?array {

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
		$price              = isset( $option['price'] ) && is_array( $option['price'] ) ? $option['price'] : array();
		$rate_amount_cents  = isset( $price['amount'] ) && is_numeric( $price['amount'] ) ? (int) $price['amount'] : 0;
		$rate_currency      = isset( $price['currency'] ) ? (string) $price['currency'] : $currency;
		$pickup_point_id    = isset( $option['pickup_point_id'] ) ? (string) $option['pickup_point_id'] : '';
		$location_name      = isset( $option['location_name'] ) ? (string) $option['location_name'] : '';

		$label = $this->build_granular_label( $carrier, $delivery_type );
		$cost  = (string) ( $rate_amount_cents / 100 );

		$meta = array(
			'carrier'                    => $carrier,
			'service_type'               => $service_type,
			'service_code'               => $service_code,
			'carrier_account_id'         => $carrier_account_id,
			'estimated_days'             => isset( $option['estimated_days'] ) ? (int) $option['estimated_days'] : 0,
			'_shipbg_pickup_point_id'    => $pickup_point_id,
			'_shipbg_pickup_point_name'  => $location_name,
			'_shipbg_carrier'            => $carrier,
			'_shipbg_service_code'       => $service_code,
			'_shipbg_service_type'       => $service_type,
			'_shipbg_carrier_account_id' => $carrier_account_id,
			'_shipbg_delivery_type'      => $delivery_type,
			'_shipbg_rate_amount'        => (string) $rate_amount_cents,
			'_shipbg_rate_currency'      => $rate_currency,
			'_shipbg_rate_snapshot'      => $this->build_rate_snapshot( $option, (string) $rate_amount_cents, $rate_currency ),
			'_shipbg_mode'               => 'optimized',
		);

		return array(
			'id'        => 'shipbg_' . $carrier . '_' . $delivery_type,
			'label'     => $label,
			'cost'      => $cost,
			'package'   => $package,
			'meta_data' => $meta,
		);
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
		$sender = $this->sender_settings->get_sender_address();

		$payload = array(
			'city'         => isset( $sender['city'] ) ? (string) $sender['city'] : '',
			'postal_code'  => isset( $sender['postal_code'] ) ? (string) $sender['postal_code'] : '',
			'country_code' => isset( $sender['country_code'] ) ? \strtoupper( (string) $sender['country_code'] ) : 'BG',
		);

		foreach ( array( 'name', 'phone', 'email', 'company', 'street', 'street_number', 'apartment', 'floor', 'entrance', 'block', 'note' ) as $key ) {
			if ( isset( $sender[ $key ] ) && '' !== (string) $sender[ $key ] ) {
				$payload[ $key ] = (string) $sender[ $key ];
			}
		}

		return $payload;
	}

	/**
	 * Build recipient payload.
	 *
	 * @param  array<string, mixed> $destination  Destination payload.
	 * @return array<string, mixed>
	 */
	private function build_recipient_payload( array $destination ): array {
		$address_1 = isset( $destination['address_1'] ) ? trim( (string) $destination['address_1'] ) : '';
		$address_2 = isset( $destination['address_2'] ) ? trim( (string) $destination['address_2'] ) : '';

		if ( '' === $address_1 && isset( $destination['address'] ) ) {
			$address_1 = trim( (string) $destination['address'] );
		}

		$state = isset( $destination['state'] ) ? (string) $destination['state'] : '';

		$payload = array(
			'city'         => isset( $destination['city'] ) ? (string) $destination['city'] : '',
			'postal_code'  => isset( $destination['postcode'] ) ? (string) $destination['postcode'] : '',
			'country_code' => isset( $destination['country'] ) ? \strtoupper( (string) $destination['country'] ) : 'BG',
		);

		if ( '' !== $address_1 ) {
			$payload['street'] = $address_1;
		}

		if ( '' !== $address_2 ) {
			$payload['address_line'] = $address_2;
		}

		if ( '' !== $state ) {
			$payload['state'] = $state;
		}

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
	 * address via `/wp-json/shipbg/v1/geocode`. Passing them through lets the
	 * backend skip its synchronous Photon round-trip in
	 * `BuildCheckoutOptionsAction::backfillRecipientCoordinates()`. If absent,
	 * the backend still falls back to its own geocode — zero-fallback policy
	 * preserved.
	 *
	 * @return array{latitude: float, longitude: float}|null
	 */
	private function resolve_recipient_coordinates(): ?array {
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
				// Use subtotal (cart contents) rather than get_total() because the
				// grand total is zero during calculate_shipping() — shipping cost
				// has not been determined yet (circular dependency).
				$cod_amount = (float) $wc->cart->get_subtotal();
				if ( $cod_amount > 0 ) {
					$options['cod_amount'] = $cod_amount;
				}
			}
		}

		return $options;
	}

	/**
	 * Normalize one WooCommerce rate.
	 *
	 * @param  array<string, mixed> $rate  Source rate.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-ignore method.unused
	 */
	private function prepare_wc_rate( array $rate ): ?array {
		$carrier      = self::wp_sanitize_title( (string) ( $rate['carrier'] ?? '' ) );
		$service_type = self::wp_sanitize_title( (string) ( $rate['service_type'] ?? '' ) );

		if ( '' === $carrier || '' === $service_type ) {
			return null;
		}

		$label = isset( $rate['name'] ) && '' !== (string) $rate['name']
			? (string) $rate['name']
			: ucfirst( $carrier ) . ' - ' . str_replace( '_', ' ', $service_type );

		$label = (string) self::wp_apply_filters( 'shipbg_shipping_rate_label', $label, $rate );

		return array(
			'id'        => 'shipbg_' . $carrier . '_' . $service_type,
			'label'     => $label,
			'cost'      => max( 0.0, (float) ( $rate['rate_amount'] ?? 0.0 ) ),
			'meta_data' => array(
				'carrier'            => $carrier,
				'service_type'       => $service_type,
				'carrier_account_id' => isset( $rate['carrier_account_id'] ) ? (string) $rate['carrier_account_id'] : '',
				'estimated_days'     => isset( $rate['estimated_days'] ) ? (int) $rate['estimated_days'] : 0,
			),
		);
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
	 * Create pickup-point meta rate.
	 *
	 * @param  array<int, array<string, mixed>> $rates  Rate list.
	 * @return array<string, mixed>|null
	 */
	private function build_pickup_point_meta_rate( array $rates ): ?array {
		if ( empty( $rates ) ) {
			return null;
		}

		$to_office_types = array( 'office_to_office', 'door_to_office' );
		$office_rates    = array_values(
			array_filter(
				$rates,
				static function ( $rate ) use ( $to_office_types ) {
					return is_array( $rate )
						&& isset( $rate['service_type'] )
						&& in_array( $rate['service_type'], $to_office_types, true );
				}
			)
		);

		$best = $this->rate_service->get_cheapest_rate( $office_rates );
		if ( null === $best ) {
			$best = $rates[0];
		}

		$label = self::wp_get_option( 'shipbg_pickup_point_label', '' );
		$label = '' !== $label ? $label : \__( 'To pickup point', 'shipbg-for-woocommerce' );

		return array(
			'id'        => 'shipbg_pickup_point',
			'label'     => $label,
			'cost'      => max( 0.0, (float) ( $best['rate_amount'] ?? 0.0 ) ),
			'meta_data' => array(
				'carrier'            => isset( $best['carrier'] ) ? self::wp_sanitize_title( (string) $best['carrier'] ) : '',
				'service_type'       => isset( $best['service_type'] ) ? self::wp_sanitize_title( (string) $best['service_type'] ) : '',
				'service_code'       => isset( $best['service_code'] ) ? (string) $best['service_code'] : '',
				'carrier_account_id' => isset( $best['carrier_account_id'] ) ? (string) $best['carrier_account_id'] : '',
				'estimated_days'     => isset( $best['estimated_days'] ) ? (int) $best['estimated_days'] : 0,
			),
		);
	}

	/**
	 * Create cheapest door-to-door delivery rate.
	 *
	 * Filters out office_to_office rates, then picks the cheapest remaining
	 * rate to present as a single "To address" shipping option.
	 *
	 * @param  array<int, array<string, mixed>> $rates  Rate list.
	 * @return array<string, mixed>|null
	 */
	private function build_address_delivery_rate( array $rates ): ?array {
		$to_office_types = array( 'office_to_office', 'door_to_office' );
		$door_rates      = array_values(
			array_filter(
				$rates,
				static function ( $rate ) use ( $to_office_types ) {
					return is_array( $rate )
						&& ( ! isset( $rate['service_type'] ) || ! in_array( $rate['service_type'], $to_office_types, true ) );
				}
			)
		);

		$best = $this->rate_service->get_cheapest_rate( $door_rates );

		if ( null === $best ) {
			return null;
		}

		$label = self::wp_get_option( 'shipbg_address_delivery_label', '' );
		$label = '' !== $label ? $label : \__( 'To address', 'shipbg-for-woocommerce' );

		return array(
			'id'        => 'shipbg_to_address',
			'label'     => $label,
			'cost'      => max( 0.0, (float) ( $best['rate_amount'] ?? 0.0 ) ),
			'meta_data' => array(
				'carrier'            => isset( $best['carrier'] ) ? self::wp_sanitize_title( (string) $best['carrier'] ) : '',
				'service_type'       => isset( $best['service_type'] ) ? self::wp_sanitize_title( (string) $best['service_type'] ) : '',
				'service_code'       => isset( $best['service_code'] ) ? (string) $best['service_code'] : '',
				'carrier_account_id' => isset( $best['carrier_account_id'] ) ? (string) $best['carrier_account_id'] : '',
				'estimated_days'     => isset( $best['estimated_days'] ) ? (int) $best['estimated_days'] : 0,
			),
		);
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

		return CarrierService::filter_available_carriers( array_values( array_unique( array_filter( $slugs ) ) ) );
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
	 * Reads order_total (cents) and product_categories from the WooCommerce package.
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

		$context = array(
			'order_total'        => $order_total_cents,
			'product_categories' => array_values( array_unique( $categories ) ),
			'display_currency'   => self::wp_get_woocommerce_currency(),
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
	 * The composite id has the format `<carrier>:<service>:<type>:<pointId>`.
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
		if ( '' === $selected || false === strpos( $selected, ':' ) ) {
			return '';
		}

		$carrier = strtok( $selected, ':' );

		return false === $carrier ? '' : (string) $carrier;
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
				if ( ! empty( $defaults['include_shipping_in_cod'] ) ) {
					$econt['include_shipping_in_cod'] = true;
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
			} elseif ( 'postone' === $carrier ) {
				$defaults = isset( $settings['postone_defaults'] ) && is_array( $settings['postone_defaults'] )
					? $settings['postone_defaults']
					: array();

				$postone = array();
				if ( ! empty( $defaults['receiver_vat_number'] ) ) {
					$postone['receiver_vat_number'] = $defaults['receiver_vat_number'];
				}

				if ( ! empty( $postone ) ) {
					$cached['postone'] = $postone;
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
