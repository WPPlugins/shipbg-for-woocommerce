<?php
/**
 * PickupPointService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;

/**
 * Wraps GET /pickup-points and returns the same unified item shape to every
 * consumer in the plugin (checkout picker, admin sender picker, admin order
 * metabox receiver picker). Backend's PickupPointResource is mapped to a flat
 * { id, carrier_point_id, carrier, type, name, address, city, postal_code,
 *   lat, lng, raw } shape. `raw` keeps carrier-specific fields like Sameday's
 * `alias` accessible to UIs that need them.
 *
 * @since 1.0.0
 */
class PickupPointService {

	/**
	 * API client instance.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param Client $client API client instance.
	 */
	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * Search pickup points via the ShipBG API.
	 *
	 * Calls `GET /pickup-points` with the provided parameters and returns
	 * a flat list of unified items.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $params Search parameters. Supported keys:
	 *   - carrier           (string) Carrier slug: econt, speedy, sameday, ...
	 *   - account_id        (string) Carrier account UUID (restricts to that account).
	 *   - city              (string) City name (Cyrillic or Latin).
	 *   - type              (string) office | locker | apm.
	 *   - query             (string) Free-text search.
	 *   - carrier_point_id  (string) Exact-match carrier native ID lookup.
	 *   - recipient_country_code (string) Two-letter country; points recorded in another country are left out.
	 *   - lat / lng         (float)  Geo search anchor.
	 *   - radius_km         (float)  Geo radius (requires lat+lng).
	 *   - per_page          (int)    Page size (default backend = 50, max 100).
	 *
	 * @return array<int, array<string, mixed>> List of unified pickup-point items.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function search( array $params = array() ): array {
		/**
		 * Filters pickup point search parameters before the API call.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $params Search parameters.
		 */
		$params = apply_filters( 'shipbg_pickup_point_search_params', $params );

		$query = $this->sanitize_search_params( $params );

		$response = $this->client->get( '/pickup-points', $query );

		$raw = $this->extract_items( $response );

		$items = array();
		foreach ( $raw as $point ) {
			if ( ! is_array( $point ) ) {
				continue;
			}
			$items[] = $this->transform( $point );
		}

		/**
		 * Filters pickup point search results before returning.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, array<string, mixed>> $items  Unified pickup-point items.
		 * @param array<string, mixed>             $params The search parameters used.
		 */
		return apply_filters( 'shipbg_pickup_points_results', $items, $params );
	}

	/**
	 * Get available pickup point providers (carriers with pickup points).
	 *
	 * Calls `GET /pickup-points/providers` and returns the raw response.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int|string, mixed> Provider list/map from the API.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_providers(): array {
		$response = $this->client->get( '/pickup-points/providers' );

		if ( array_key_exists( 'data', $response ) ) {
			return is_array( $response['data'] ) ? $response['data'] : array();
		}

		return is_array( $response ) ? $response : array();
	}

	/**
	 * Get a single pickup point by ID.
	 *
	 * Calls `GET /pickup-points/{id}` and returns a unified item.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id Pickup point UUID.
	 *
	 * @return array<string, mixed> Unified pickup-point item (empty array if not found).
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get( string $id ): array {
		$response = $this->client->get( '/pickup-points/' . sanitize_text_field( $id ) );

		$point = array();
		if ( array_key_exists( 'data', $response ) && is_array( $response['data'] ) ) {
			$point = $response['data'];
		} elseif ( is_array( $response ) && isset( $response['id'] ) ) {
			$point = $response;
		}

		return empty( $point ) ? array() : $this->transform( $point );
	}

	/**
	 * Extract the items array from a backend list response.
	 *
	 * The envelope middleware wraps list responses as `{data: [...]}`. Some
	 * legacy paths return the raw array directly — handle both.
	 *
	 * @param array<string, mixed> $response Backend response.
	 *
	 * @return array<int, mixed> Raw items array (may contain non-arrays; caller skips those).
	 */
	private function extract_items( array $response ): array {
		if ( array_key_exists( 'data', $response ) ) {
			return is_array( $response['data'] ) ? $response['data'] : array();
		}

		return $response;
	}

	/**
	 * Transform one raw backend pickup point into the unified item shape.
	 *
	 * Backend resource shape (PickupPointResource):
	 *   { id, carrier, carrier_point_id, name: {bg, en?}, type,
	 *     address, city, postal_code, coordinates: {latitude, longitude}, is_active }
	 *
	 * Unified shape:
	 *   { id, carrier_point_id, carrier, type,
	 *     name, address, city, postal_code,
	 *     lat, lng,
	 *     raw }
	 *
	 * `raw` preserves any fields not promoted to the top level so carrier-specific
	 * UIs (e.g. Sameday `alias`) can still read them.
	 *
	 * @param array<string, mixed> $point Raw backend pickup point.
	 *
	 * @return array<string, mixed> Unified item.
	 */
	private function transform( array $point ): array {
		$coords = isset( $point['coordinates'] ) && is_array( $point['coordinates'] ) ? $point['coordinates'] : array();
		$name   = $this->resolve_name( $point );

		return array(
			'id'               => isset( $point['id'] ) ? (string) $point['id'] : '',
			'carrier_point_id' => isset( $point['carrier_point_id'] ) ? (string) $point['carrier_point_id'] : '',
			'carrier'          => isset( $point['carrier'] ) ? (string) $point['carrier'] : '',
			'type'             => isset( $point['type'] ) ? (string) $point['type'] : '',
			'name'             => $name,
			'address'          => isset( $point['address'] ) ? (string) $point['address'] : '',
			'city'             => isset( $point['city'] ) ? (string) $point['city'] : '',
			'postal_code'      => isset( $point['postal_code'] ) ? (string) $point['postal_code'] : '',
			'lat'              => isset( $coords['latitude'] ) ? (float) $coords['latitude'] : null,
			'lng'              => isset( $coords['longitude'] ) ? (float) $coords['longitude'] : null,
			'in_bias_city'     => isset( $point['in_bias_city'] ) && is_bool( $point['in_bias_city'] ) ? $point['in_bias_city'] : null,
			'strong_match'     => isset( $point['strong_match'] ) && is_bool( $point['strong_match'] ) ? $point['strong_match'] : null,
			'raw'              => $point,
		);
	}

	/**
	 * Resolve a single display name from the backend's i18n name object.
	 *
	 * Prefers English when available, falls back to Bulgarian. Returns empty string
	 * if neither is present rather than guessing a placeholder.
	 *
	 * @param array<string, mixed> $point Raw backend pickup point.
	 *
	 * @return string Resolved name (possibly empty).
	 */
	private function resolve_name( array $point ): string {
		if ( isset( $point['name'] ) && is_array( $point['name'] ) ) {
			if ( ! empty( $point['name']['en'] ) ) {
				return (string) $point['name']['en'];
			}
			if ( ! empty( $point['name']['bg'] ) ) {
				return (string) $point['name']['bg'];
			}
		}

		if ( ! empty( $point['name'] ) && is_string( $point['name'] ) ) {
			return $point['name'];
		}

		return '';
	}

	/**
	 * Sanitize and validate search parameters.
	 *
	 * Only allow-listed keys pass through, each sanitized for its type.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $params Raw search parameters.
	 *
	 * @return array<string, mixed> Sanitized parameters safe to forward to the backend.
	 */
	private function sanitize_search_params( array $params ): array {
		$sanitized = array();

		$string_keys = array( 'carrier', 'account_id', 'city', 'type', 'query', 'carrier_point_id', 'recipient_country_code', 'bias_city' );

		foreach ( $string_keys as $key ) {
			if ( isset( $params[ $key ] ) && '' !== (string) $params[ $key ] ) {
				$sanitized[ $key ] = sanitize_text_field( (string) $params[ $key ] );
			}
		}

		$float_keys = array( 'lat', 'lng', 'radius_km' );

		foreach ( $float_keys as $key ) {
			if ( isset( $params[ $key ] ) && is_numeric( $params[ $key ] ) ) {
				$sanitized[ $key ] = (float) $params[ $key ];
			}
		}

		if ( isset( $params['per_page'] ) ) {
			$sanitized['per_page'] = absint( $params['per_page'] );

			if ( 0 === $sanitized['per_page'] ) {
				unset( $sanitized['per_page'] );
			}
		}

		return $sanitized;
	}
}
