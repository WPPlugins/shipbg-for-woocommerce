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
use ShipBG\WooCommerce\Services\InvalidMoneyException;
use ShipBG\WooCommerce\Services\Money;
use ShipBG\WooCommerce\Services\ParcelCalculator;
use ShipBG\WooCommerce\Services\PricingRuleOrderTotal;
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
	 * Rate/item meta flag set on merchant flat-rate (outage) fallback rates.
	 */
	const FALLBACK_RATE_META_KEY = '_shipbg_fallback_rate';

	/**
	 * Session flag: the selected option left the quote and was dropped (see process_delivery_options()).
	 *
	 * @var string
	 */
	const SELECTION_DROPPED_SESSION_KEY = 'shipbg_selection_dropped';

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
		$parcel    = $this->build_parcel_payload( ( new ParcelCalculator() )->for_package( $package ) );
		$carriers  = $this->get_enabled_carrier_slugs();

		$delivery_options = $this->fetch_live_delivery_options( $sender, $recipient, $parcel, $carriers, $package );

		// Fallback safety net: only when no usable API payload exists. A valid
		// empty 200 response means "ShipBG has no rates", so we must let
		// WooCommerce behave natively and register no ShipBG rates. An answer
		// without a currency, or that offered options of which none carries a
		// price, is not usable: like an amount that is not minor units, it gets
		// the fallback rates, or else is handled as an empty answer.
		if ( null !== $delivery_options ) {
			$this->log_backend_rate_errors( $delivery_options );
			$has_currency = self::has_currency( $delivery_options );
			if ( ! $has_currency ) {
				Logger::error( 'Delivery options came without a currency and were not offered.' );
			}
			$priced           = $this->without_unpriced_options( $delivery_options );
			$delivery_options = ! $has_currency || ( self::offers_options( $delivery_options ) && ! self::offers_options( $priced ) )
				? ( $this->build_fallback_delivery_options( null ) ?? $priced )
				: $priced;
		} else {
			$delivery_options = $this->build_fallback_delivery_options( null );
		}

		if ( null !== $delivery_options ) {
			$this->process_delivery_options( $delivery_options, $package, $destination );
			return;
		}

		$this->forget_delivery_options();
	}

	/**
	 * Drop the stored delivery options and the selection made from them.
	 *
	 * Runs when the quote for the current destination failed and no fallback
	 * rate is configured. The session otherwise keeps the previous
	 * destination's options, and the checkout fragment, the chosen-method sync
	 * and the order meta writer keep acting on a quote that no longer applies.
	 *
	 * @return void
	 */
	private function forget_delivery_options(): void {
		$wc = self::wc();
		if ( null === $wc || ! isset( $wc->session ) ) {
			return;
		}

		$wc->session->set( 'shipbg_delivery_options', null );
		$wc->session->set( 'shipbg_selected_option_id', '' );
	}
	/**
	 * Ask the backend for live delivery options.
	 *
	 * Returns null when no live payload can be had — backend unreachable,
	 * carrier timeout, non-2xx, or an amount that cannot be expressed in minor
	 * units — so the caller still renders the merchant's fallback rates. That
	 * is exactly the outage case the checkout-resilience fallback exists for.
	 *
	 * @param  array<string, mixed> $sender     Sender payload.
	 * @param  array<string, mixed> $recipient  Recipient payload.
	 * @param  array<string, mixed> $parcel     Parcel payload.
	 * @param  array<int, string>   $carriers   Enabled carrier slugs.
	 * @param  array<string, mixed> $package    WooCommerce package.
	 * @return array<string, mixed>|null
	 */
	private function fetch_live_delivery_options( array $sender, array $recipient, array $parcel, array $carriers, array $package ): ?array {
		try {
			$options = $this->build_rate_options( $package );
			$context = $this->build_order_context( $package );

			return $this->rate_service->get_delivery_options( $sender, $recipient, $parcel, $options, $carriers, $context );
		} catch ( ApiException | InvalidMoneyException $e ) {
			Logger::error( 'Live rate calc failed, falling back to flat rates: ' . $e->getMessage() );

			return null;
		}
	}

	/**
	 * Log the per-carrier rejections the backend reported alongside the
	 * delivery options, so an empty checkout is never silent. See
	 * {@see CheckoutRateErrorLog} for what the merchant reads.
	 *
	 * @param  array<string, mixed> $delivery_options  Backend delivery options payload.
	 * @return void
	 */
	private function log_backend_rate_errors( array $delivery_options ): void {
		$entries = CheckoutRateErrorLog::entries(
			$delivery_options,
			$this->rate_service->last_delivery_options_request_id()
		);

		foreach ( $entries as $entry ) {
			if ( 'debug' === $entry['level'] ) {
				Logger::debug( $entry['message'] );
				continue;
			}

			Logger::error( $entry['message'] );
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
	 * Read a saved fallback price as minor units.
	 *
	 * A blank price means "not configured" and is skipped silently; 0 is a
	 * valid (free) fallback price.
	 * A saved value that no longer parses must not vanish silently — it takes
	 * the checkout's outage safety net with it — so it is logged as an error
	 * (and flagged to the merchant on the Fallback Rates settings). The stored
	 * option is never rewritten.
	 *
	 * @param  string $option_id Option id, e.g. shipbg_fallback_speedy_amount.
	 * @return int|null Minor units (0 allowed), or null when blank or unusable.
	 */
	private function read_fallback_cents( string $option_id ): ?int {
		$amount_raw = trim( (string) \get_option( $option_id, '' ) );
		if ( '' === $amount_raw ) {
			return null;
		}

		$cents = Money::try_parse_decimal( $amount_raw );
		if ( null === $cents ) {
			Logger::error( sprintf( 'Fallback price option %s has an invalid saved value and was skipped.', $option_id ) );
		}

		return $cents;
	}

	/**
	 * Build a synthetic delivery-options payload from the merchant's
	 * configured fallback rates.
	 *
	 * Only runs when the live rate-calc failed. Returns null if no
	 * fallback is enabled for any carrier — in that case the checkout
	 * will still see "no rates available" and WC's default flat_rate
	 * method (if any) takes over. Only the delivery types each carrier
	 * offers are read (FallbackRateCarriers), so a saved price for an
	 * unsupported type never reaches the customer.
	 *
	 * @param  array<string, mixed>|null $existing  Backend response (may be partial/empty/null).
	 * @return array<string, mixed>|null
	 */
	private function build_fallback_delivery_options( $existing ): ?array {
		// Fallback prices are always in the store currency; WooCommerce treats
		// the rate cost as store currency, so never relabel a foreign currency.
		$shop_currency = self::wp_get_woocommerce_currency();

		$home_options = array();
		foreach ( FallbackRateCarriers::carriers_for( FallbackRateCarriers::HOME ) as $slug ) {
			$enabled = 'yes' === \get_option( FallbackRateCarriers::enabled_option( $slug, FallbackRateCarriers::HOME ), 'no' );
			if ( ! $enabled ) {
				continue;
			}

			$cents = $this->read_fallback_cents( FallbackRateCarriers::amount_option( $slug, FallbackRateCarriers::HOME ) );
			if ( null === $cents ) {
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
					'currency' => $shop_currency,
				),
				'estimated_days'  => 0,
				'estimated_label' => \__( 'Flat rate', 'shipbg-for-woocommerce' ),
				'location_name'   => \__( 'Flat-rate delivery', 'shipbg-for-woocommerce' ),
				'tag'             => null,
				'rate_source'     => 'fallback',
				'metadata'        => array( 'fallback' => true ),
			);
		}

		$pickup_options = array();
		foreach ( FallbackRateCarriers::carriers_for( FallbackRateCarriers::PICKUP ) as $slug ) {
			$enabled = 'yes' === \get_option( FallbackRateCarriers::enabled_option( $slug, FallbackRateCarriers::PICKUP ), 'no' );
			if ( ! $enabled ) {
				continue;
			}

			$cents = $this->read_fallback_cents( FallbackRateCarriers::amount_option( $slug, FallbackRateCarriers::PICKUP ) );
			if ( null === $cents ) {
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
					'currency' => $shop_currency,
				),
				'estimated_days'  => 0,
				'estimated_label' => \__( 'Flat rate', 'shipbg-for-woocommerce' ),
				'location_name'   => \__( 'Flat-rate pickup', 'shipbg-for-woocommerce' ),
				'tag'             => null,
				'rate_source'     => 'fallback',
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

		$delivery_options = $this->without_unpriced_options( $delivery_options );

		// Block (Gutenberg) checkout uses Option A: native per-carrier rate radios,
		// filtered to the single delivery type the customer toggled (address vs
		// pickup_point). This is a separate emission path so the binary/optimized
		// emitters below — shared with classic checkout, which never sets
		// `shipbg_delivery_type` — keep emitting both delivery types and never
		// lose their pickup rates.
		if ( $this->is_block_checkout_request() ) {
			$this->emit_block_rates( $this->keep_rejected_home_options( $delivery_options, $package, $destination ), $package, $destination );
			return;
		}

		if ( \ShipBG\WooCommerce\Settings\CheckoutModeSetting::is_optimized() ) {
			$this->emit_granular_rates( $this->keep_rejected_home_options( $delivery_options, $package, $destination ), $package, $destination );
			return;
		}

		$meta_map       = array();
		$home_options   = isset( $delivery_options['home_options'] ) && is_array( $delivery_options['home_options'] ) ? $delivery_options['home_options'] : array();
		$pickup_options = isset( $delivery_options['pickup_options'] ) && is_array( $delivery_options['pickup_options'] ) ? $delivery_options['pickup_options'] : array();
		// A minimum is offered only while a priced option stands behind it.
		$home_min_amount   = array() === $home_options ? null : self::min_amount( $delivery_options, 'home_min' );
		$pickup_min_amount = array() === $pickup_options ? null : self::min_amount( $delivery_options, 'pickup_min' );
		$currency          = (string) $delivery_options['currency'];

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

		// From contract 2026-10-28 on the card names a carrier service; the
		// composite rate follows that service, not the carrier's first option.
		$selected_service_code = ServiceSelectionContract::lists_every_service( $delivery_options )
			? ServiceSelectionContract::service_code_from_option_id( $selected_id )
			: null;

		// The selected card is one exact backend option: the rate's price, meta and
		// snapshot all come from it, never from another option of the carrier. A
		// selection the current quote no longer has is dropped with its stored
		// point, and the checkout behaves as if nothing was selected yet: the
		// customer picks again (validation requires a selection and a point).
		$exact_home   = self::selected_option_in( $home_options, $selected_id, $selected_service_code );
		$exact_pickup = self::selected_option_in( $pickup_options, $selected_id, $selected_service_code );
		if ( '' !== $selected_id && null === $exact_home && null === $exact_pickup ) {
			if ( null !== $session_holder && isset( $session_holder->session ) ) {
				foreach ( array( 'shipbg_selected_option_id', 'shipbg_pickup_point_id', 'shipbg_carrier_point_id', 'shipbg_pickup_point_name' ) as $stale_key ) {
					$session_holder->session->set( $stale_key, '' );
				}
				// Placement then answers "no longer available" and redraws, not
				// "select an option": the dropped id and point are not kept.
				$session_holder->session->set( self::SELECTION_DROPPED_SESSION_KEY, true );
			}
			$selected_id             = '';
			$pickup_point_id         = '';
			$pickup_point_name       = '';
			$selected_carrier_prefix = '';
			$selected_service_code   = null;
		} elseif ( '' !== $selected_id && null !== $session_holder && isset( $session_holder->session ) ) {
			// A selection the quote has replaces any earlier dropped one.
			$session_holder->session->set( self::SELECTION_DROPPED_SESSION_KEY, false );
		}
		if ( null !== $exact_home ) {
			$home_min_amount = self::option_amount( $exact_home );
		}
		if ( null !== $exact_pickup ) {
			$pickup_min_amount = self::option_amount( $exact_pickup );
			// The selected option identifies its point: the order stores that
			// quoted point, whatever the bare id of the session holds (validation
			// refuses a different one), so a live order is never point-less.
			$quoted_point = (string) ( $exact_pickup['pickup_point_id'] ?? '' );
			if ( '' !== $quoted_point ) {
				$pickup_point_id = $quoted_point;
			}
		}

		if ( null !== $home_min_amount ) {
			$home_pick = $exact_home;
			if ( null === $home_pick && '' !== $selected_carrier_prefix ) {
				$home_pick = self::first_option_of( $home_options, $selected_carrier_prefix, $selected_service_code );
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
			$home_base_label         = self::classic_option_label( 'shipbg_address_delivery_label', 'To address', __( 'To address', 'shipbg-for-woocommerce' ) );
			$home_label              = self::filter_rate_label( $home_base_label, is_array( $home_pick ) ? $home_pick : array(), 'home', $package );
			$home_meta               = array(
				'_shipbg_own_label'          => $home_label === $home_base_label ? $home_base_label : '',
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

			$rate = array(
				'id'        => 'shipbg_to_address',
				'label'     => $home_label,
				'package'   => $package,
				'meta_data' => $home_meta,
			) + InclusiveShippingTax::split( (int) $home_min_amount, $this->is_taxable() );

			$this->add_rate( $rate );
			$meta_map[ $rate['id'] ] = $home_meta;
		}

		if ( null !== $pickup_min_amount ) {
			$pickup_template = $exact_pickup;
			if ( null === $pickup_template && '' !== $selected_carrier_prefix ) {
				$pickup_template = self::first_option_of( $pickup_options, $selected_carrier_prefix, $selected_service_code );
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
			$pickup_base_label      = self::classic_option_label( 'shipbg_pickup_point_label', 'To pickup point', __( 'To pickup point', 'shipbg-for-woocommerce' ) );
			$pickup_label           = self::filter_rate_label( $pickup_base_label, is_array( $pickup_template ) ? $pickup_template : array(), 'pickup', $package );
			$pickup_meta            = array(
				'_shipbg_own_label'          => $pickup_label === $pickup_base_label ? $pickup_base_label : '',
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

			$point_json = is_array( $pickup_template ) ? PickupRatePoint::meta_value( $pickup_template ) : '';
			if ( '' !== $point_json ) {
				$pickup_meta[ PickupRatePoint::META_KEY ] = $point_json;
			}

			$rate = array(
				'id'        => 'shipbg_pickup_point',
				'label'     => $pickup_label,
				'package'   => $package,
				'meta_data' => $pickup_meta,
			) + InclusiveShippingTax::split( (int) $pickup_min_amount, $this->is_taxable() );

			$this->add_rate( $rate );
			$meta_map[ $rate['id'] ] = $pickup_meta;
		}

		$this->store_rate_metadata_in_session( $package, $meta_map );
		$this->store_unavailable_rates_in_session( $meta_map );

		$wc = self::wc();
		if ( null !== $wc && isset( $wc->session ) ) {
			$delivery_options['_schema_version'] = SHIPBG_VERSION;
			$wc->session->set( 'shipbg_delivery_options', $delivery_options );
		}
	}

	/**
	 * Keep a carrier's home rate on the checkout after the carrier refused the address.
	 *
	 * The backend answers an address the carrier rejects (Econt: wrong postcode
	 * for the city) with that carrier's home option missing and the reason in
	 * `errors[]`. Emitting nothing would make WooCommerce drop the customer's
	 * selected rate, flip the checkout to a pickup rate and collapse the address
	 * form — the customer never learns what to fix. Instead the last home options
	 * this carrier quoted for the same cart are emitted again (same rate id, so
	 * the selection survives) flagged with the customer-facing reason. Checkout
	 * validation refuses the flagged rate until the address is corrected.
	 *
	 * The snapshot is per carrier and keyed by cart contents + destination
	 * country: a price remembered for another cart or country would mislead.
	 * It is always the LAST quote where the carrier priced home delivery, not
	 * the first (which is the store-base-location quote).
	 *
	 * Classic (binary) checkout is deliberately not routed through here: its
	 * single `shipbg_to_address` rate collapses all carriers, so another
	 * carrier's home rate legitimately takes over there.
	 *
	 * @param  array<string, mixed> $delivery_options Backend `/checkout/options` payload.
	 * @param  array<string, mixed> $package          Shipping package.
	 * @param  array<string, mixed> $destination      Destination data.
	 * @return array<string, mixed> Payload with refused home options re-added and flagged.
	 */
	private function keep_rejected_home_options( array $delivery_options, array $package, array $destination ): array {
		$wc = self::wc();
		if ( null === $wc || ! isset( $wc->session ) || ! empty( $delivery_options['is_fallback'] ) ) {
			return $delivery_options;
		}

		$home_options = isset( $delivery_options['home_options'] ) && is_array( $delivery_options['home_options'] ) ? $delivery_options['home_options'] : array();
		$errors       = isset( $delivery_options['errors'] ) && is_array( $delivery_options['errors'] ) ? $delivery_options['errors'] : array();
		$cart_key     = $this->home_snapshot_key( $package, $destination );

		$snapshot = $wc->session->get( UnavailableRate::SNAPSHOT_SESSION_KEY, array() );
		$snapshot = is_array( $snapshot ) ? $snapshot : array();

		// Remember every carrier that priced home delivery in this quote.
		$present = array();
		foreach ( $home_options as $option ) {
			$carrier = is_array( $option ) ? (string) ( $option['carrier'] ?? '' ) : '';
			if ( '' === $carrier ) {
				continue;
			}
			unset( $option[ UnavailableRate::META_KEY ] );
			$present[ $carrier ][] = $option;
		}
		foreach ( $present as $carrier => $options ) {
			$snapshot[ $carrier ] = array(
				'key'     => $cart_key,
				'options' => $options,
			);
		}

		// Put back the ones the carrier refused in this quote.
		foreach ( $errors as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}
			$carrier = (string) ( $error['carrier'] ?? '' );
			if (
				'' === $carrier
				|| isset( $present[ $carrier ] )
				|| ! in_array( (string) ( $error['code'] ?? '' ), UnavailableRate::RESTORABLE_ERROR_CODES, true )
				|| ! isset( $snapshot[ $carrier ]['options'] )
				|| ( $snapshot[ $carrier ]['key'] ?? '' ) !== $cart_key
			) {
				continue;
			}

			$reason = UnavailableRate::customer_message( (string) ( $error['message'] ?? '' ) );
			foreach ( (array) $snapshot[ $carrier ]['options'] as $option ) {
				if ( ! is_array( $option ) ) {
					continue;
				}
				$option[ UnavailableRate::META_KEY ] = $reason;
				$home_options[]                      = $option;
			}
			$present[ $carrier ] = true;
		}

		$wc->session->set( UnavailableRate::SNAPSHOT_SESSION_KEY, $snapshot );
		$delivery_options['home_options'] = $home_options;

		return $delivery_options;
	}

	/**
	 * Snapshot key: what is being shipped and to which country.
	 *
	 * @param  array<string, mixed> $package     Shipping package.
	 * @param  array<string, mixed> $destination Destination data.
	 * @return string
	 */
	private function home_snapshot_key( array $package, array $destination ): string {
		$payload = self::wp_json_encode(
			array(
				\strtoupper( (string) ( $destination['country'] ?? '' ) ),
				$this->contents_fingerprint( $package ),
			)
		);

		return md5( false !== $payload ? $payload : '' );
	}

	/**
	 * Persist `rate_id => reason` for the rates flagged in THIS emission.
	 *
	 * Always rewritten (empty when nothing is flagged) so validation and the
	 * block extension never act on a previous package's flags.
	 *
	 * @param  array<string, array<string, mixed>> $rate_map Rate metadata map of the current emission.
	 */
	private function store_unavailable_rates_in_session( array $rate_map ): void {
		$wc = self::wc();
		if ( null === $wc || ! isset( $wc->session ) ) {
			return;
		}

		$unavailable = array();
		foreach ( $rate_map as $rate_id => $meta ) {
			$reason = is_array( $meta ) && isset( $meta[ UnavailableRate::META_KEY ] ) ? (string) $meta[ UnavailableRate::META_KEY ] : '';
			if ( '' !== $reason ) {
				$unavailable[ (string) $rate_id ] = $reason;
			}
		}

		$wc->session->set( UnavailableRate::SESSION_KEY, $unavailable );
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

		$currency       = (string) $delivery_options['currency'];
		$home_options   = isset( $delivery_options['home_options'] ) && is_array( $delivery_options['home_options'] ) ? $delivery_options['home_options'] : array();
		$pickup_options = isset( $delivery_options['pickup_options'] ) && is_array( $delivery_options['pickup_options'] ) ? $delivery_options['pickup_options'] : array();
		$meta_map       = array();
		$per_service    = ServiceSelectionContract::lists_every_service( $delivery_options );

		foreach ( $home_options as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}
			$rate = $this->build_granular_rate( $option, $currency, $package, 'optimized', $per_service );
			if ( null !== $rate ) {
				$this->add_rate( $rate );
				$meta_map[ $rate['id'] ] = $rate['meta_data'];
			}
		}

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
			$kind            = $per_service
				? $carrier . ':' . $delivery_type . ':' . (string) ( $option['service_code'] ?? '' )
				: $carrier . ':' . $delivery_type;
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
			$service_label = $per_service ? ServiceSelectionContract::pickup_service_label( $option, $pickup_options ) : '';
			$rate          = $this->build_granular_rate( $option, $currency, $package, 'optimized', $per_service, $service_label );
			if ( null !== $rate ) {
				$this->add_rate( $rate );
				$meta_map[ $rate['id'] ] = $rate['meta_data'];
			}
		}

		$this->store_rate_metadata_in_session( $package, $meta_map );
		$this->store_unavailable_rates_in_session( $meta_map );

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
	 * Rate ids follow the granular convention `shipbg_<carrier>_<delivery_type>`;
	 * from contract 2026-10-28 on every carrier service is its own rate with a
	 * per-service token appended (see build_granular_rate_id()).
	 *
	 * @param  array<string, mixed> $delivery_options  Delivery options API response.
	 * @param  array<string, mixed> $package           Shipping package.
	 * @param  array<string, mixed> $destination       Destination data.
	 * @return void
	 */
	private function emit_block_rates( array $delivery_options, array $package, array $destination ): void {

		$currency       = (string) $delivery_options['currency'];
		$home_options   = isset( $delivery_options['home_options'] ) && is_array( $delivery_options['home_options'] ) ? $delivery_options['home_options'] : array();
		$pickup_options = isset( $delivery_options['pickup_options'] ) && is_array( $delivery_options['pickup_options'] ) ? $delivery_options['pickup_options'] : array();
			$meta_map   = array();

		$delivery_type = 'address';
		$wc            = self::wc();
		if ( null !== $wc && isset( $wc->session ) ) {
			$stored        = (string) $wc->session->get( ShipBGBlocksExtend::DELIVERY_TYPE_KEY, 'address' );
			$delivery_type = \in_array( $stored, array( 'address', 'pickup_point' ), true ) ? $stored : 'address';
		}

		// From contract 2026-10-28 on every carrier service is its own rate.
		$per_service = ServiceSelectionContract::lists_every_service( $delivery_options );

		if ( 'pickup_point' === $delivery_type ) {
			// One pickup rate per carrier and pickup type (office / locker), per
			// carrier service from 2026-10-28. The backend pre-sorts pickup
			// options by distance, so the first option per slot is the nearest.
			// When the customer has explicitly picked a point (via the finder /
			// map), that point wins the slot of its own carrier and type so the
			// label (point name) and the priced rate are the SAME point —
			// mirrors classic build_recommendations.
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
				$carrier     = (string) ( $option['carrier'] ?? '' );
				$option_type = (string) ( $option['delivery_type'] ?? '' );
				if ( '' === $carrier || '' === $option_type ) {
					continue;
				}
				$slot             = $per_service
					? $carrier . ':' . $option_type . ':' . (string) ( $option['service_code'] ?? '' )
					: $carrier . ':' . $option_type;
				$is_picked_office = (
					$carrier === $picked_carrier
					&& '' !== $picked_point
					&& (string) ( $option['pickup_point_id'] ?? '' ) === $picked_point
				);
				if ( $is_picked_office ) {
					$by_carrier[ $slot ] = $option; // Picked office overrides closest.
				} elseif ( ! isset( $by_carrier[ $slot ] ) ) {
					$by_carrier[ $slot ] = $option; // Else first seen = nearest.
				}
			}

			foreach ( $by_carrier as $option ) {
				$service_label = $per_service ? ServiceSelectionContract::pickup_service_label( $option, $pickup_options ) : '';
				$rate          = $this->build_granular_rate( $option, $currency, $package, 'block', $per_service, $service_label );
				if ( null !== $rate ) {
					$this->add_rate( $rate );
					$meta_map[ $rate['id'] ] = $rate['meta_data'];
				}
			}
		} else {
			// Address delivery: one home rate per carrier (per carrier service from 2026-10-28).
			$seen_carriers = array();
			foreach ( $home_options as $option ) {
				if ( ! is_array( $option ) ) {
					continue;
				}
				$carrier = (string) ( $option['carrier'] ?? '' );
				if ( '' === $carrier || ( ! $per_service && isset( $seen_carriers[ $carrier ] ) ) ) {
					continue;
				}
				$seen_carriers[ $carrier ] = true;

				$rate = $this->build_granular_rate( $option, $currency, $package, 'block', $per_service );
				if ( null !== $rate ) {
					$this->add_rate( $rate );
					$meta_map[ $rate['id'] ] = $rate['meta_data'];
				}
			}
		}

		$this->store_rate_metadata_in_session( $package, $meta_map );
		$this->store_unavailable_rates_in_session( $meta_map );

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
	 * @param  bool                 $per_service   Whether each carrier service is its own rate (contract 2026-10-28 on).
	 * @param  string               $service_label Office and service name of a pickup rate, or empty.
	 * @return array<string, mixed>|null
	 */
	private function build_granular_rate( array $option, string $currency, array $package, string $mode = 'optimized', bool $per_service = false, string $service_label = '' ): ?array {

		$carrier       = isset( $option['carrier'] ) ? self::wp_sanitize_title( (string) $option['carrier'] ) : '';
		$delivery_type = isset( $option['delivery_type'] ) ? self::wp_sanitize_title( (string) $option['delivery_type'] ) : '';

		if ( '' === $carrier || '' === $delivery_type ) {
			return null;
		}

		if ( ! self::is_priced( $option ) ) {
			return null;
		}

		$service_type = ServiceType::from_option(
			isset( $option['service_type'] ) ? (string) $option['service_type'] : '',
			ServiceType::is_pickup( $delivery_type )
		);

		$service_code       = isset( $option['service_code'] ) ? (string) $option['service_code'] : '';
		$carrier_account_id = isset( $option['carrier_account_id'] ) ? (string) $option['carrier_account_id'] : '';
		$option_id          = isset( $option['id'] ) ? (string) $option['id'] : '';
		$price              = $option['price'];
		$rate_amount_cents  = (int) $price['amount'];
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
		//
		// From contract 2026-10-28 on a pickup rate names its service only where
		// the carrier offers several at that office ($service_label, see
		// ServiceSelectionContract::pickup_service_label()); otherwise it keeps
		// the usual pickup label, never the service's checkout_label.
		$is_pickup = ServiceType::is_pickup( $delivery_type );
		if ( '' !== $service_label ) {
			$label = $service_label;
			$parts = array(
				'point_name' => $location_name,
				'service'    => isset( $option['checkout_name'] ) ? trim( (string) $option['checkout_name'] ) : '',
			);
		} elseif ( '' !== $checkout_label && ! ( $per_service && $is_pickup ) ) {
			$label = $checkout_label;
			$parts = array( 'checkout_label' => $checkout_label );
		} elseif ( 'block' === $mode && $is_pickup && '' !== $location_name ) {
			$label = $location_name;
			$parts = array( 'point_name' => $location_name );
		} else {
			$label = DeliveryLabel::for_delivery_type( $carrier, $delivery_type );
			$parts = array( 'delivery' => $label );
		}
		$meta = array(
			'carrier'                    => $carrier,
			'service_type'               => $service_type,
			'service_code'               => $service_code,
			'carrier_account_id'         => $carrier_account_id,
			'estimated_days'             => isset( $option['estimated_days'] ) ? (int) $option['estimated_days'] : 0,
			'_shipbg_pickup_point_id'    => $pickup_point_id,
			'_shipbg_pickup_point_name'  => ServiceType::is_pickup( $delivery_type ) ? $location_name : '',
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

		if ( $is_pickup ) {
			$point_json = PickupRatePoint::meta_value( $option );
			if ( '' !== $point_json ) {
				$meta[ PickupRatePoint::META_KEY ] = $point_json;
			}
		}

		// From contract 2026-10-28 on the order keeps the name of the service the
		// customer chose for the order screen, as the backend sent it.
		$service_name = $per_service ? ServiceSelectionContract::order_service_name( $option ) : '';
		if ( '' !== $service_name ) {
			$meta['_shipbg_service_name'] = $service_name;
		}

		// Merchant flat-rate outage option: flag it on the rate so the order is
		// marked for manual handling whichever checkout mode saves it.
		if ( true === ( $option['metadata']['fallback'] ?? false ) ) {
			$meta[ self::FALLBACK_RATE_META_KEY ] = 'yes';
		}

		// Set only by keep_rejected_home_options(): the carrier refused this
		// address, the rate is shown for orientation and cannot be ordered.
		$unavailable_reason = isset( $option[ UnavailableRate::META_KEY ] ) ? trim( (string) $option[ UnavailableRate::META_KEY ] ) : '';
		if ( '' !== $unavailable_reason ) {
			$meta[ UnavailableRate::META_KEY ] = $unavailable_reason;
		}

		// The merchant's outage fallback wording stays fixed so it cannot pass
		// as a carrier quote.
		if ( ! isset( $meta[ self::FALLBACK_RATE_META_KEY ] ) ) {
			$label = self::filter_label_parts( $label, $parts, $option, $mode, $package );
			$label = self::filter_rate_label( $label, $option, 'option', $package );
		}

		return array(
			'id'        => $this->build_granular_rate_id( $option, $carrier, $delivery_type, $mode, $per_service ),
			'label'     => $label,
			'package'   => $package,
			'meta_data' => $meta,
		) + InclusiveShippingTax::split( $rate_amount_cents, $this->is_taxable() );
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
	 * From contract 2026-10-28 on ($per_service) every mode appends the token,
	 * so each carrier service is a distinct choice. A pickup token names the
	 * carrier service, not the office, so picking another office keeps the
	 * customer's chosen rate.
	 *
	 * @param  array<string, mixed> $option         Backend option.
	 * @param  string               $carrier        Carrier slug.
	 * @param  string               $delivery_type  Delivery type slug.
	 * @param  string               $mode           Emission mode (`optimized` | `block`).
	 * @param  bool                 $per_service    Whether each carrier service is its own rate.
	 * @return string
	 */
	private function build_granular_rate_id( array $option, string $carrier, string $delivery_type, string $mode, bool $per_service = false ): string {
		$base = 'shipbg_' . $carrier . '_' . $delivery_type;

		if ( $per_service && ServiceType::is_pickup( $delivery_type ) ) {
			$service_code = isset( $option['service_code'] ) ? (string) $option['service_code'] : '';

			return $base . '_' . substr( hash( 'sha256', $carrier . ':' . $service_code . ':' . $delivery_type ), 0, 12 );
		}

		if ( ! $per_service && ( 'optimized' !== $mode || ServiceType::is_pickup( $delivery_type ) ) ) {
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
	 * Build parcel payload from the measured parcel.
	 *
	 * @param  array{weight: float, length: float, width: float, height: float} $measured  Parcel in store units, from ParcelCalculator.
	 * @return array<string, float>
	 * @throws \RuntimeException When the converted weight is not positive.
	 */
	private function build_parcel_payload( array $measured ): array {
		// Raw store-unit values are converted first; the converter rounds in the
		// base units (cm / kg). No minimum is invented in store units.
		$parcel = ( new UnitConverter() )->convert_parcel( $measured );

		if ( (float) $parcel['weight'] <= 0 ) {
			// Only reachable via the shipbg_package_weight filter or a sub-gram
			// weight; surface it instead of inventing a weight.
			throw new \RuntimeException( 'Package weight converts to a non-positive value; not requesting rates.' );
		}

		return $parcel;
	}

	/**
	 * Apply the `shipbg_checkout_rate_label` filter to a rate label.
	 *
	 * @param  string               $label    Computed label.
	 * @param  array<string, mixed> $option   Backend option the rate was built from (empty when none).
	 * @param  string               $context  `home`, `pickup` or `option`.
	 * @param  array<string, mixed> $package  Shipping package.
	 * @return string
	 */
	private static function filter_rate_label( string $label, array $option, string $context, array $package ): string {
		/**
		 * Filters the label of a ShipBG shipping rate.
		 *
		 * Changes the label only; rate id, cost, meta and the rate snapshot are
		 * untouched. Applied to every rate this shipping method adds, in classic
		 * and Blocks checkout alike. Context: `home` and `pickup` are the classic
		 * binary rows, `option` a per-option row (optimized classic and Blocks).
		 * The merchant's flat-rate outage (`fallback_*`) rows are never passed
		 * through it, so their wording cannot pass as a carrier quote.
		 *
		 * Runs when the rate is built. In optimized checkout,
		 * `shipbg_enhanced_checkout_rate_label` is applied afterwards to the
		 * rendered label, so it wins when both change the same rate.
		 *
		 * Invariants: must return a non-empty string; anything else is ignored and
		 * the original label kept.
		 *
		 * @since 1.10.0
		 *
		 * @param string               $label    Rate label.
		 * @param array<string, mixed> $option   Backend option behind the rate (empty array for a binary row with no option).
		 * @param string               $context  One of `home`, `pickup` or `option`.
		 * @param array<string, mixed> $package  WooCommerce shipping package.
		 */
		$filtered = self::wp_apply_filters( 'shipbg_checkout_rate_label', $label, $option, $context, $package );

		return is_string( $filtered ) && '' !== trim( $filtered ) ? $filtered : $label;
	}

	/**
	 * Let a theme rebuild a rate label from the parts it is made of.
	 *
	 * @param  string                $label    Label as ShipBG builds it.
	 * @param  array<string, string> $parts   Parts the label is made of, by name.
	 * @param  array<string, mixed>  $option   Backend option the rate was built from.
	 * @param  string                $mode     `optimized` or `block`.
	 * @param  array<string, mixed>  $package  Shipping package.
	 * @return string The label unchanged unless the filter changed the parts.
	 */
	private static function filter_label_parts( string $label, array $parts, array $option, string $mode, array $package ): string {
		$point = PickupRatePoint::from_option( $option );

		/**
		 * Filters the parts a ShipBG rate label is made of.
		 *
		 * `$parts` is ordered and keyed by what each part is: `point_name`
		 * and `service` (a pickup point's name, and the service the merchant
		 * named), `checkout_label` (a label the backend sent whole) or
		 * `delivery` (the "Carrier — Type" name). Drop a part, reorder or add
		 * your own (for instance `$point['address']`) and ShipBG joins what is
		 * left with `shipbg_checkout_rate_label_separator`. The label stays as
		 * ShipBG builds it while the parts are returned unchanged. Applies to
		 * Blocks and optimized checkout rates, not to the merchant's fallback
		 * rates. `shipbg_checkout_rate_label` still runs afterwards.
		 *
		 * `point_name` is the name the carrier gives the point; some carriers
		 * (BOX NOW) put the street and city in it.
		 *
		 * @since 1.10.6
		 *
		 * @param array<string, string>     $parts   Ordered label parts.
		 * @param array<string, mixed>|null $point   Quoted pickup point, see shipbg_get_pickup_rate_point(); null for rates without one.
		 * @param array<string, mixed>      $option  Backend option behind the rate.
		 * @param string                    $context `blocks` or `optimized`.
		 * @param array<string, mixed>      $package WooCommerce shipping package.
		 */
		$context  = 'block' === $mode ? 'blocks' : $mode;
		$filtered = self::wp_apply_filters( 'shipbg_checkout_rate_label_parts', $parts, $point, $option, $context, $package );
		if ( ! is_array( $filtered ) || $filtered === $parts ) {
			return $label;
		}

		$values = array();
		foreach ( $filtered as $value ) {
			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				$values[] = trim( (string) $value );
			}
		}
		if ( array() === $values ) {
			return $label;
		}

		/**
		 * Filters the separator between the parts of a rate label.
		 *
		 * @since 1.10.6
		 *
		 * @param string               $separator Default ` · `.
		 * @param array<string, mixed> $parts     The parts being joined.
		 * @param string               $context   `blocks` or `optimized`.
		 */
		$separator = self::wp_apply_filters( 'shipbg_checkout_rate_label_separator', ' · ', $filtered, $context );

		return implode( is_string( $separator ) ? $separator : ' · ', $values );
	}

	/**
	 * Build options payload.
	 *
	 * @param  array<string, mixed> $package  Shipping package being rated.
	 * @return array<string, mixed>
	 */
	private function build_rate_options( array $package = array() ): array {
		$options = array();
		$wc      = self::wc();

		if ( null !== $wc && isset( $wc->session ) ) {
			$payment_method = (string) $wc->session->get( 'chosen_payment_method', '' );

			// One filter (`shipbg_is_cod_gateway`) decides COD for the quote and the shipment.
			$is_cod = CODHandler::is_cod_gateway( $payment_method );

			if ( $is_cod && isset( $wc->cart ) ) {
				// Shipping has not been determined yet, so derive the payable
				// non-shipping amount from WooCommerce's calculated totals.
				$cod_cents = Money::from_store_sum(
					$wc->cart->get_cart_contents_total(),
					$wc->cart->get_cart_contents_tax(),
					$wc->cart->get_fee_total(),
					$wc->cart->get_fee_tax()
				);
				if ( $cod_cents > 0 ) {
					$options['cod_amount_cents'] = $cod_cents;
				}
			}
		}

		// Cart value is an order fact, not a carrier-account default. Send it
		// once and let the backend's effective-options resolver decide whether
		// the selected carrier account enables declared-value insurance.
		if ( null !== $wc && isset( $wc->cart ) ) {
			$declared_value = Money::from_store_amount( $wc->cart->get_subtotal() );
			if ( $declared_value > 0 ) {
				// Integer minor units on the wire; RateService forwards them as is.
				$options['declared_value'] = $declared_value;
			}
		}

		return $options;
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

		$slugs = CarrierService::normalize_carrier_slugs( array_values( array_unique( array_filter( $slugs ) ) ) );

		/**
		 * Filters active carriers that may provide checkout delivery options.
		 *
		 * Callback results may only narrow the active carrier list. Return an empty
		 * array to disable ShipBG checkout carriers; non-array results disable them
		 * rather than restoring the active list.
		 *
		 * @param array<int, string> $slugs Normalized active carrier slugs.
		 *
		 * @since 1.9.0
		 */
		$filtered_slugs = \apply_filters( 'shipbg_checkout_carriers', $slugs );

		if ( ! is_array( $filtered_slugs ) ) {
			return array();
		}

		$filtered_slugs = CarrierService::normalize_carrier_slugs( $filtered_slugs );

		return array_values( array_intersect( $slugs, $filtered_slugs ) );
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

		$session_data = $wc->session->get( self::SESSION_RATE_META_KEY, array() );
		$session_data = is_array( $session_data ) ? $session_data : array();
		// The readers (blocks/classic/optimized order meta, selection sync)
		// resolve a rate id with the FIRST package map that contains it, so
		// the map just calculated must come first. An older destination's map
		// (e.g. the live quotes from before an outage) would otherwise win
		// and write its stale amount/carrier onto the order.
		$package_hash = $this->hash_package( $package );
		unset( $session_data[ $package_hash ] );
		$session_data = array( $package_hash => $rate_map ) + $session_data;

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

		$order_total_cents = PricingRuleOrderTotal::for_package( $package );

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
	 * Build explicit per-order carrier choices.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function build_checkout_carrier_options(): array {
		$selected_carrier = $this->resolve_selected_carrier();
		$carrier_point_id = $this->resolve_carrier_point_id();

		if ( '' !== $selected_carrier && '' !== $carrier_point_id ) {
			return array(
				$selected_carrier => array(
					'pickup_point_id' => $carrier_point_id,
				),
			);
		}

		return array();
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
		$meta   = self::session_rate_meta_for_rate_id( $chosen );
		if ( ServiceType::is_pickup( isset( $meta['_shipbg_delivery_type'] ) ? (string) $meta['_shipbg_delivery_type'] : '' ) ) {
			$carrier = isset( $meta['_shipbg_carrier'] ) ? (string) $meta['_shipbg_carrier'] : (string) ( $meta['carrier'] ?? '' );
			if ( '' !== $carrier ) {
				return $carrier;
			}
		}

		if ( self::is_pickup_rate( $chosen ) ) {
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
	private static function session_rate_meta_for_rate_id( string $rate_id ): array {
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
	 * The exact backend option a classic selection names.
	 *
	 * By option id, else by carrier + point (+ service) for the JS composite
	 * of a point that was not in the quote yet; the same lookup the classic
	 * checkout prices the rate with.
	 *
	 * @param  array<int, mixed> $options       Backend options.
	 * @param  string            $selected_id   Selected option id.
	 * @param  string|null       $service_code  Carrier service code from contract 2026-10-28 on.
	 * @return array<string, mixed>|null
	 */
	private static function selected_option_in( array $options, string $selected_id, ?string $service_code ): ?array {
		if ( '' === $selected_id ) {
			return null;
		}
		foreach ( $options as $option ) {
			if ( is_array( $option ) && isset( $option['id'] ) && (string) $option['id'] === $selected_id ) {
				return $option;
			}
		}

		$parts = explode( ':', $selected_id );
		if ( count( $parts ) < 4 ) {
			return null;
		}
		foreach ( $options as $option ) {
			if (
				is_array( $option )
				&& (string) ( $option['carrier'] ?? '' ) === $parts[0]
				&& '' !== (string) ( $option['pickup_point_id'] ?? '' )
				&& (string) end( $parts ) === (string) $option['pickup_point_id']
				&& ( null === $service_code || '' === $service_code || (string) ( $option['service_code'] ?? '' ) === $service_code )
			) {
				return $option;
			}
		}

		return null;
	}

	/**
	 * Price of a backend option in minor units, or null when it carries none.
	 *
	 * @param  array<string, mixed> $option Backend option.
	 * @return int|null
	 */
	private static function option_amount( array $option ): ?int {
		return isset( $option['price']['amount'] ) && is_numeric( $option['price']['amount'] ) ? (int) $option['price']['amount'] : null;
	}

	/**
	 * First option of a carrier, of one carrier service when a code is given.
	 *
	 * @param  array<int, mixed> $options       Backend options in backend order.
	 * @param  string            $carrier       Carrier slug.
	 * @param  string|null       $service_code  Carrier service code; null or empty matches any service.
	 * @return array<string, mixed>|null
	 */
	private static function first_option_of( array $options, string $carrier, ?string $service_code ): ?array {
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) || ! isset( $option['carrier'] ) || (string) $option['carrier'] !== $carrier ) {
				continue;
			}
			if ( null !== $service_code && '' !== $service_code && (string) ( $option['service_code'] ?? '' ) !== $service_code ) {
				continue;
			}

			return $option;
		}

		return null;
	}

	/**
	 * Whether a ShipBG native rate is a pickup rate.
	 *
	 * The delivery type comes from the rate's own `_shipbg_delivery_type` meta
	 * (stored in session when the rate was emitted). When the session holds no
	 * meta for the id, it is read from the id as build_granular_rate_id() wrote
	 * it: `shipbg_<carrier>_<delivery_type>`, from contract 2026-10-28 on
	 * followed by `_<12 hex>` service token.
	 *
	 * @param  string $rate_id  Woo shipping rate id, with or without the `:N` instance suffix.
	 * @return bool
	 */
	public static function is_pickup_rate( string $rate_id ): bool {
		$head = (string) strtok( $rate_id, ':' );
		if ( 0 !== strpos( $head, 'shipbg_' ) ) {
			return false;
		}

		$meta = self::session_rate_meta_for_rate_id( $rate_id );
		if ( isset( $meta['_shipbg_delivery_type'] ) && '' !== (string) $meta['_shipbg_delivery_type'] ) {
			return ServiceType::is_pickup( (string) $meta['_shipbg_delivery_type'] );
		}

		$parts         = explode( '_', (string) preg_replace( '/_[0-9a-f]{12}$/', '', $head ) );
		$delivery_type = (string) end( $parts );

		return ServiceType::is_pickup( $delivery_type );
	}
	/**
	 * Build deterministic package hash.
	 *
	 * @param  array<string, mixed> $package  Package payload.
	 */
	private function hash_package( array $package ): string {
		$destination = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : array();
		$payload     = self::wp_json_encode( array( $destination, $this->contents_fingerprint( $package ) ) );

		return md5( false !== $payload ? $payload : '' );
	}

	/**
	 * Product/variation/quantity fingerprint of the package contents.
	 *
	 * @param  array<string, mixed> $package Package payload.
	 * @return string[]
	 */
	private function contents_fingerprint( array $package ): array {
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

		return $fingerprint;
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
	 * The merchant's name for a Classic checkout option, or the translated
	 * default when they set none.
	 *
	 * General settings saved before 1.8.5 stored the field's default text, and
	 * from an English admin that is the untranslated source string. Settings
	 * are never rewritten, so that stored default is shown translated here.
	 *
	 * @param  string $option      Option holding the merchant's name.
	 * @param  string $source      The untranslated default text.
	 * @param  string $translated  The default text in the site language.
	 * @return string
	 */
	private static function classic_option_label( string $option, string $source, string $translated ): string {
		$label = trim( (string) self::wp_get_option( $option, '' ) );

		return '' === $label || $source === $label ? $translated : $label;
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
	 * Whether a backend option carries a price; logs the one that does not.
	 *
	 * An option without a numeric amount is never offered: shown, it would read
	 * as free shipping. A numeric 0 (a pricing rule) is a price.
	 *
	 * @param  array<string, mixed> $option Backend option.
	 * @return bool
	 */
	private static function is_priced( array $option ): bool {
		if ( isset( $option['price']['amount'] ) && is_numeric( $option['price']['amount'] ) ) {
			return true;
		}

		Logger::error(
			sprintf(
				'Delivery option %s from %s has no price and was skipped.',
				isset( $option['id'] ) ? (string) $option['id'] : '',
				isset( $option['carrier'] ) ? (string) $option['carrier'] : ''
			)
		);

		return false;
	}

	/**
	 * Delivery options without the options that carry no price or currency.
	 *
	 * Every checkout path (classic cards, optimized, block, fallback) reads the
	 * options from here, so an unpriced option is never offered or stored. When a
	 * list loses an option, its `home_min` / `pickup_min` is taken again over the
	 * options that stay, so no rate keeps the price of an option it no longer offers.
	 *
	 * @param  array<string, mixed> $delivery_options Delivery options payload.
	 * @return array<string, mixed>
	 */
	private function without_unpriced_options( array $delivery_options ): array {
		// A response without a currency cannot be priced: no currency is assumed,
		// nothing is offered, and the stored options are replaced like an empty answer.
		if ( ! self::has_currency( $delivery_options ) ) {
			return array(
				'currency'       => '',
				'home_options'   => array(),
				'pickup_options' => array(),
				'home_min'       => null,
				'pickup_min'     => null,
			) + $delivery_options;
		}

		foreach ( array( 'home', 'pickup' ) as $kind ) {
			$key = $kind . '_options';
			if ( ! isset( $delivery_options[ $key ] ) || ! is_array( $delivery_options[ $key ] ) ) {
				continue;
			}

			$priced = array_values(
				array_filter( $delivery_options[ $key ], static fn ( $option ): bool => is_array( $option ) && self::is_priced( $option ) )
			);
			if ( count( $priced ) !== count( $delivery_options[ $key ] ) ) {
				$cheapest                           = $this->find_cheapest_option( $priced );
				$delivery_options[ $kind . '_min' ] = null === $cheapest ? null : array(
					'amount'   => (int) $cheapest['price']['amount'],
					'currency' => isset( $cheapest['price']['currency'] ) ? (string) $cheapest['price']['currency'] : (string) $delivery_options['currency'],
				);
			}
			$delivery_options[ $key ] = $priced;
		}

		return $delivery_options;
	}

	/**
	 * Whether a delivery options payload names its currency.
	 *
	 * @param  array<string, mixed> $delivery_options Delivery options payload.
	 * @return bool
	 */
	private static function has_currency( array $delivery_options ): bool {
		return isset( $delivery_options['currency'] ) && is_string( $delivery_options['currency'] ) && '' !== trim( $delivery_options['currency'] );
	}

	/**
	 * Whether a delivery options payload offers any home or pickup option.
	 *
	 * @param  array<string, mixed> $delivery_options Delivery options payload.
	 * @return bool
	 */
	private static function offers_options( array $delivery_options ): bool {
		return ! empty( $delivery_options['home_options'] ) || ! empty( $delivery_options['pickup_options'] );
	}

	/**
	 * Amount of the payload's `home_min` / `pickup_min`, null when it has none.
	 *
	 * A minimum without a numeric amount is logged and offers no rate.
	 *
	 * @param  array<string, mixed> $delivery_options Delivery options payload.
	 * @param  string               $key              `home_min` or `pickup_min`.
	 * @return int|null
	 */
	private static function min_amount( array $delivery_options, string $key ): ?int {
		if ( ! isset( $delivery_options[ $key ] ) ) {
			return null;
		}
		if ( isset( $delivery_options[ $key ]['amount'] ) && is_numeric( $delivery_options[ $key ]['amount'] ) ) {
			return (int) $delivery_options[ $key ]['amount'];
		}

		Logger::error( sprintf( 'Delivery options %s has no price and its rate was not offered.', $key ) );

		return null;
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
