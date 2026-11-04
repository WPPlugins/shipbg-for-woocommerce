<?php
/**
 * RateService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Shipping\ServiceSelectionContract;

defined( 'ABSPATH' ) || exit;

/**
 * Rate calculation service.
 */
class RateService {

	/**
	 * API client instance.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Request-level memoization for `/checkout/options` responses.
	 *
	 * WooCommerce fires `WC_Cart::calculate_shipping()` more than once per
	 * cart update (every WC_Shipping_Zone match, every package, every
	 * recalculation triggered by other plugins). The plugin's shipping
	 * method then hits `get_delivery_options()` for each call. Without
	 * memoization, the same payload would hit the ShipBG API two or three
	 * times in one request — adding 4–8 seconds of wall-clock latency the
	 * user experiences as a slow "Updating…" spinner.
	 *
	 * Keyed by an md5 of the normalized request payload so identical
	 * payloads share the result and any change (carrier list, options,
	 * recipient) invalidates the cache automatically. Reset on every WP
	 * request because the property is static-per-process and Octane
	 * wipes it between requests.
	 *
	 * @var array<string, array<string, mixed>|null>
	 */
	private static array $request_cache = array();

	/**
	 * Backend `X-Request-ID` per memoized `/checkout/options` response.
	 *
	 * Kept beside $request_cache so a memoized response still reports the id
	 * of the request that actually produced it — reading it off the client
	 * after a cache hit would name an unrelated later request.
	 *
	 * @var array<string, string>
	 */
	private static array $request_id_cache = array();

	/**
	 * Backend `X-Request-ID` of the delivery options returned last.
	 *
	 * @var string
	 */
	private string $last_delivery_options_request_id = '';

	/**
	 * Constructor.
	 *
	 * @param  Client $client  API client.
	 */
	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * Calculate shipping rates.
	 *
	 * @param  array<string, mixed>    $sender_address  Sender address data.
	 * @param  array<string, mixed>    $recipient_address  Recipient address data.
	 * @param  array<string, mixed>    $parcel  Parcel dimensions and weight.
	 * @param  array<string, mixed>    $options  Rate calculation options.
	 * @param  array<int, string>|null $carriers  Carriers to calculate for.
	 * @param  array<string, mixed>    $context  Additional order context (order_total, product_categories, etc.).
	 * @return array{rates: array<int, array<string, mixed>>, errors: array<int, array<string, mixed>>}
	 */
	public function calculate( array $sender_address, array $recipient_address, array $parcel, array $options = array(), ?array $carriers = null, array $context = array() ): array {
		$normalized_carriers = $this->normalize_carriers( $carriers );

		$request_payload = array(
			'from_address' => $this->normalize_sender( $sender_address ),
			'to_address'   => $this->normalize_recipient( $recipient_address ),
			'parcel'       => $this->normalize_parcel( $parcel ),
			'options'      => $this->normalize_options( $options ),
			'currency'     => $this->resolve_display_currency( $context ),
		);

		if ( ! empty( $context ) ) {
			$request_payload = array_merge( $request_payload, $context );
		}

		if ( ! empty( $normalized_carriers['carriers'] ) ) {
			$request_payload['carriers'] = $normalized_carriers['carriers'];
		}

		$request_payload = (array) $this->call_wp_function(
			'apply_filters',
			array( 'shipbg_rate_request_args', $request_payload, $sender_address, $recipient_address, $parcel, $options, $carriers )
		);
		$rates           = array();
		$errors          = $normalized_carriers['errors'];

		try {
			// The backend words an error the merchant fixes in their account in their language.
			$response = $this->client->post(
				'/rates:quote',
				$request_payload,
				array( 'headers' => array( 'Accept-Language' => Client::accept_language() ) )
			);

			if ( isset( $response['rates'] ) && is_array( $response['rates'] ) ) {
				$rates = $response['rates'];
			} elseif ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
				$rates = $response['data'];
			} elseif ( is_array( $response ) ) {
				$rates = $response;
			}

			if ( isset( $response['errors'] ) && is_array( $response['errors'] ) ) {
				$errors = array_merge( $errors, array_values( $response['errors'] ) );
			}
		} catch ( ApiException $exception ) {
			$errors[] = array(
				'carrier' => 'all',
				'message' => $exception->getMessage(),
				'code'    => $exception->getCode(),
			);
		}

		$sorted_rates = $this->sort_rates_by_amount( $this->normalize_rates( $rates ) );
		$sorted_rates = (array) $this->call_wp_function(
			'apply_filters',
			array( 'shipbg_calculated_rates', $sorted_rates, $errors, $request_payload )
		);

		$result = array(
			'rates'  => $this->sort_rates_by_amount( $sorted_rates ),
			'errors' => $errors,
		);
		return $result;
	}

	/**
	 * Get delivery options (rates + pickup points + recommendations).
	 *
	 * @param  array<string, mixed>    $sender_address     Sender address data.
	 * @param  array<string, mixed>    $recipient_address  Recipient address data.
	 * @param  array<string, mixed>    $parcel             Parcel dimensions and weight.
	 * @param  array<string, mixed>    $options            Rate options.
	 * @param  array<int, string>|null $carriers           Carrier filter.
	 * @param  array<string, mixed>    $context            Additional context.
	 * @return array<string, mixed>|null Delivery options response or null on failure.
	 * @throws ApiException      If the API request fails.
	 * @throws \RuntimeException If the API returns an invalid response.
	 */
	public function get_delivery_options( array $sender_address, array $recipient_address, array $parcel, array $options = array(), ?array $carriers = null, array $context = array() ): ?array {
		$normalized_carriers = $this->normalize_carriers( $carriers );

		$request_payload = array(
			'sender'    => $this->normalize_sender( $sender_address ),
			'recipient' => $this->normalize_recipient( $recipient_address ),
			'parcel'    => $this->normalize_parcel( $parcel ),
			'options'   => $this->normalize_options( $options ),
			'currency'  => $this->resolve_display_currency( $context ),
		);

		if ( ! empty( $recipient_address['latitude'] ) ) {
			$request_payload['recipient']['latitude']  = (float) $recipient_address['latitude'];
			$request_payload['recipient']['longitude'] = (float) $recipient_address['longitude'];
		}

		if ( ! empty( $context ) ) {
			$request_payload = array_merge( $request_payload, $context );
		}

		if ( ! empty( $normalized_carriers['carriers'] ) ) {
			$request_payload['carriers'] = $normalized_carriers['carriers'];
		}

		$cache_key = md5( wp_json_encode( $request_payload ) );
		if ( isset( self::$request_cache[ $cache_key ] ) ) {
			$this->last_delivery_options_request_id = isset( self::$request_id_cache[ $cache_key ] )
				? self::$request_id_cache[ $cache_key ]
				: '';

			return self::$request_cache[ $cache_key ];
		}

		try {
			$response = $this->client->post( '/checkout/options', $request_payload );

			if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
				$response = $response['data'];
			}

			if ( ! is_array( $response ) ) {
				throw new \RuntimeException( 'ShipBG API returned invalid response for delivery options.' );
			}

			$this->validate_delivery_options_response( $response );

			// The checkout shape depends on the contract that served these
			// options (see ServiceSelectionContract); it travels with them.
			$api_version = $this->client->last_api_version();
			if ( '' !== $api_version ) {
				$response[ ServiceSelectionContract::VERSION_KEY ] = $api_version;
			}

			self::$request_cache[ $cache_key ]    = $response;
			self::$request_id_cache[ $cache_key ] = $this->client->last_request_id();

			$this->last_delivery_options_request_id = self::$request_id_cache[ $cache_key ];

			return $response;
		} catch ( ApiException $exception ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG rate calculation failed: ' . $exception->getMessage() );
			throw $exception;
		}
	}

	/**
	 * Backend `X-Request-ID` that produced the delivery options returned by
	 * the last `get_delivery_options()` call, or an empty string when the
	 * backend sent no identifier.
	 *
	 * @return string
	 */
	public function last_delivery_options_request_id(): string {
		return $this->last_delivery_options_request_id;
	}

	/**
	 * Get rates filtered by carrier slug.
	 *
	 * @param  array<int, array<string, mixed>> $rates  Rate data.
	 * @param  string                           $carrier_slug  Carrier slug to filter by.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_rates_for_carrier( array $rates, string $carrier_slug ): array {
		if ( '' === $carrier_slug ) {
			return $rates;
		}

		return array_values(
			array_filter(
				$rates,
				static function ( $rate ) use ( $carrier_slug ) {
					return is_array( $rate ) && isset( $rate['carrier'] ) && $carrier_slug === (string) $rate['carrier'];
				}
			)
		);
	}

	/**
	 * Normalize sender address for API request.
	 *
	 * @param  array<string, mixed> $sender  Raw sender data.
	 * @return array<string, string>
	 */
	private function normalize_sender( array $sender ): array {
		$normalized = array(
			'city'         => isset( $sender['city'] ) ? (string) $sender['city'] : '',
			'postal_code'  => isset( $sender['postal_code'] ) ? (string) $sender['postal_code'] : '',
			'country_code' => ( isset( $sender['country_code'] ) && '' !== (string) $sender['country_code'] ) ? strtoupper( (string) $sender['country_code'] ) : 'BG',
		);

		foreach ( array( 'name', 'phone', 'email', 'company', 'street', 'street_number', 'apartment', 'floor', 'entrance', 'block', 'note' ) as $key ) {
			if ( isset( $sender[ $key ] ) && '' !== (string) $sender[ $key ] ) {
				$normalized[ $key ] = (string) $sender[ $key ];
			}
		}

		return $normalized;
	}

	/**
	 * Normalize recipient address for API request.
	 *
	 * @param  array<string, mixed> $recipient  Raw recipient data.
	 * @return array<string, mixed>
	 */
	private function normalize_recipient( array $recipient ): array {
		return RecipientAddressMapper::to_shipbg_recipient( $recipient );
	}

	/**
	 * Normalize parcel dimensions for API request.
	 *
	 * @param  array<string, mixed> $parcel  Raw parcel data.
	 * @return array<string, float|int>
	 */
	private function normalize_parcel( array $parcel ): array {
		$normalized = array(
			'weight' => isset( $parcel['weight'] ) ? (float) $parcel['weight'] : 0.0,
		);

		// The count is part of what gets priced: N parcels quote as N packages
		// at the carrier, and the label carries the same N (#381).
		if ( isset( $parcel['count'] ) && is_numeric( $parcel['count'] ) && (int) $parcel['count'] >= 1 ) {
			$normalized['count'] = (int) $parcel['count'];
		}

		if ( isset( $parcel['width'] ) ) {
			$normalized['width'] = (float) $parcel['width'];
		}

		if ( isset( $parcel['height'] ) ) {
			$normalized['height'] = (float) $parcel['height'];
		}

		if ( isset( $parcel['length'] ) ) {
			$normalized['length'] = (float) $parcel['length'];
		}

		return $normalized;
	}

	/**
	 * Normalize rate calculation options.
	 *
	 * @param  array<string, mixed> $options  Raw options.
	 * @return array<string, mixed>
	 * @throws InvalidMoneyException When an amount is not integer minor units.
	 */
	private function normalize_options( array $options ): array {
		$normalized = array();

		// Every amount reaching this service is already integer minor units;
		// each caller converts once at its own edge through Money. A
		// major-unit key here is a caller bug, so fail loudly rather than
		// guess a unit.
		foreach ( array( 'cod_amount', 'cod' ) as $major_unit_key ) {
			if ( array_key_exists( $major_unit_key, $options ) ) {
				throw new InvalidMoneyException( 'Cash on delivery must be passed as cod_amount_cents (integer minor units).' );
			}
		}
		if ( isset( $options['cod_amount_cents'] ) ) {
			$cod_cents = Money::assert_minor_units( $options['cod_amount_cents'] );
			if ( $cod_cents > 0 ) {
				$normalized['cod_amount'] = $cod_cents;
			}
		}

		if ( isset( $options['fragile'] ) ) {
			$normalized['fragile'] = (bool) $options['fragile'];
		}

		// Integer minor units in, the same integer out (0 is a valid value).
		// Carriers (Speedy, BgPost) use it for the insurance premium.
		if ( array_key_exists( 'declared_value', $options ) ) {
			$normalized['declared_value'] = Money::assert_minor_units( $options['declared_value'] );
		}

		if ( isset( $options['declared_value_currency'] ) && is_string( $options['declared_value_currency'] ) ) {
			$normalized['declared_value_currency'] = strtoupper( $options['declared_value_currency'] );
		}

		if ( isset( $options['cod_currency'] ) && is_string( $options['cod_currency'] ) ) {
			$normalized['cod_currency'] = strtoupper( $options['cod_currency'] );
		}

		return $normalized;
	}

	/**
	 * Normalize raw rate response into standard format.
	 *
	 * @param  array<int, mixed> $rates  Raw rates from API.
	 * @return array<int, array<string, mixed>>
	 */
	private function normalize_rates( array $rates ): array {
		$normalized = array();

		foreach ( $rates as $rate ) {
			if ( ! is_array( $rate ) ) {
				continue;
			}

			// A rate without a price, or with a negative or fractional one in
			// minor units, is not a quote: it is left out, never priced as 0.
			$raw_amount = isset( $rate['rate_amount'] ) ? $rate['rate_amount'] : ( isset( $rate['amount'] ) ? $rate['amount'] : null );
			if ( ! is_numeric( $raw_amount ) || (float) $raw_amount < 0 || floor( (float) $raw_amount ) !== (float) $raw_amount ) {
				continue;
			}

			$applied_rules = isset( $rate['applied_rules'] ) && is_array( $rate['applied_rules'] )
				? array_values( $rate['applied_rules'] )
				: array();

			$estimated_days = 0;
			foreach ( array( 'estimated_days', 'estimated_delivery_days' ) as $days_key ) {
				if ( isset( $rate[ $days_key ] ) && is_numeric( $rate[ $days_key ] ) ) {
					$estimated_days = (int) $rate[ $days_key ];
					break;
				}
			}

			$normalized[] = array(
				'carrier'            => isset( $rate['carrier'] ) ? (string) $rate['carrier'] : '',
				'delivery_type'      => isset( $rate['delivery_type'] ) ? (string) $rate['delivery_type'] : '',
				'service_type'       => isset( $rate['service_type'] ) ? (string) $rate['service_type'] : ( isset( $rate['service_code'] ) ? (string) $rate['service_code'] : '' ),
				'service_code'       => isset( $rate['service_code'] ) ? (string) $rate['service_code'] : '',
				'rate_amount'        => (float) $raw_amount / 100,
				'rate_currency'      => isset( $rate['rate_currency'] ) ? (string) $rate['rate_currency'] : ( isset( $rate['currency'] ) ? (string) $rate['currency'] : '' ),
				'estimated_days'     => $estimated_days,
				'name'               => isset( $rate['name'] ) ? (string) $rate['name'] : ( isset( $rate['service_name'] ) ? (string) $rate['service_name'] : '' ),
				// The account the quote was priced against and the pricing
				// decision behind the amount. Dropping either produced orders
				// whose carrier, account and stored pricing rule disagreed.
				'carrier_account_id' => isset( $rate['carrier_account_id'] ) ? (string) $rate['carrier_account_id'] : '',
				'applied_rules'      => $applied_rules,
				'rate_source'        => isset( $rate['rate_source'] ) && is_string( $rate['rate_source'] ) && '' !== $rate['rate_source']
					? (string) $rate['rate_source']
					: RateSnapshot::derive_rate_source( $applied_rules ),
			);
			// The delivery classification the backend itself computed for this quote (sender and recipient
			// side), kept only when it sends one. `service_type` above also stands in for a service code.
			if ( isset( $rate['service_type'] ) && is_string( $rate['service_type'] ) && '' !== $rate['service_type'] ) {
				$normalized[ count( $normalized ) - 1 ]['quoted_service_type'] = $rate['service_type'];
			}
			// The service's checkout name (contract 2026-10-28), kept only when the backend sends it.
			if ( isset( $rate['service_label'] ) && is_string( $rate['service_label'] ) ) {
				$normalized[ count( $normalized ) - 1 ]['service_label'] = $rate['service_label'];
			}
			if ( isset( $rate['checkout_name'] ) && is_string( $rate['checkout_name'] ) ) {
				$normalized[ count( $normalized ) - 1 ]['checkout_name'] = $rate['checkout_name'];
			}
		}

		return $normalized;
	}

	/**
	 * Sort rates by amount ascending.
	 *
	 * @param  array<int, array<string, mixed>> $rates  Rate data.
	 * @return array<int, array<string, mixed>>
	 */
	private function sort_rates_by_amount( array $rates ): array {
		usort(
			$rates,
			static function ( array $left, array $right ) {
				$left_amount  = isset( $left['rate_amount'] ) ? (float) $left['rate_amount'] : 0.0;
				$right_amount = isset( $right['rate_amount'] ) ? (float) $right['rate_amount'] : 0.0;

				if ( $left_amount === $right_amount ) {
					return 0;
				}

				return ( $left_amount < $right_amount ) ? -1 : 1;
			}
		);

		return $rates;
	}

	/**
	 * Normalize carrier list and pre-populate errors for unsupported carriers.
	 *
	 * @param  array<int, string>|null $carriers  Raw carrier list.
	 * @return array{carriers: array<int, string>, errors: array<int, array<string, string>>}
	 */
	private function normalize_carriers( ?array $carriers ): array {
		if ( null === $carriers ) {
			return array(
				'carriers' => array(),
				'errors'   => array(),
			);
		}

		$normalized = array();
		$errors     = array();

		foreach ( $carriers as $carrier ) {
			$carrier_slug = preg_replace( '/[^a-z0-9_\-]/', '', (string) $carrier );
			$carrier_slug = is_string( $carrier_slug ) ? strtolower( $carrier_slug ) : '';

			if ( '' === $carrier_slug ) {
				continue;
			}

			if ( CarrierService::is_carrier_unavailable( $carrier_slug ) ) {
				continue;
			}

			$normalized[] = $carrier_slug;
		}

		return array(
			'carriers' => array_values( array_unique( $normalized ) ),
			'errors'   => $errors,
		);
	}

	/**
	 * Resolve display currency for API requests.
	 *
	 * Uses context value if present, otherwise falls back to store currency.
	 *
	 * @param  array<string, mixed> $context  Request context.
	 * @return string
	 */
	private function resolve_display_currency( array $context ): string {
		if ( isset( $context['display_currency'] ) && is_string( $context['display_currency'] ) && '' !== $context['display_currency'] ) {
			return $context['display_currency'];
		}

		return (string) $this->call_wp_function( 'get_woocommerce_currency' );
	}

	/**
	 * Call a WordPress function by name.
	 *
	 * @param  string            $callable_name  Function name.
	 * @param  array<int, mixed> $arguments  Function arguments.
	 * @return mixed
	 *
	 * @throws ApiException When the function does not exist.
	 */
	private function call_wp_function( string $callable_name, array $arguments = array() ) {
		if ( ! function_exists( $callable_name ) ) {
			throw new ApiException( sprintf( 'Required WordPress function is unavailable: %s', esc_html( (string) $callable_name ) ), 500 );
		}

		return call_user_func_array( $callable_name, $arguments );
	}

	/**
	 * Validate delivery options response from the ShipBG API.
	 *
	 * Ensures every option contains the required fields before they are
	 * stored in session or written to order meta.
	 *
	 * @param  array<string, mixed> $response API response data.
	 * @return void
	 * @throws \RuntimeException If any required field is missing.
	 */
	private function validate_delivery_options_response( array $response ): void {

		$required_keys = array( 'carrier', 'service_code' );
		$option_groups = array( 'home_options', 'pickup_options' );

		foreach ( $option_groups as $group_key ) {
			if ( ! isset( $response[ $group_key ] ) || ! is_array( $response[ $group_key ] ) ) {
				continue;
			}

			foreach ( $response[ $group_key ] as $option ) {
				if ( ! is_array( $option ) ) {
					continue;
				}

				foreach ( $required_keys as $key ) {
					if ( empty( $option[ $key ] ) || ! is_string( $option[ $key ] ) ) {
						throw new \RuntimeException(
							sprintf(
								/* translators: %1$s: missing field key, %2$s: option group key */
								esc_html__( 'ShipBG API returned invalid delivery option: missing or empty %1$s in %2$s.', 'shipbg-for-woocommerce' ),
								esc_html( $key ),
								esc_html( $group_key )
							)
						);
					}
				}
			}
		}
	}
}
