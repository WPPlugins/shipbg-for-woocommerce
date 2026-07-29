<?php
/**
 * Plugin data cleaner.
 *
 * @package ShipBG\WooCommerce
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Core;

use ShipBG\WooCommerce\Services\AuthService;

defined( 'ABSPATH' ) || exit;

/**
 * Removes data owned by the ShipBG WooCommerce plugin from WordPress.
 */
final class PluginDataCleaner {

	/**
	 * Delete all local ShipBG settings and metadata.
	 *
	 * @throws PluginDataCleanupException When the cleanup cannot be completed.
	 */
	public static function delete_all(): void {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			throw new PluginDataCleanupException( 'WordPress database access is unavailable.' );
		}

		try {
			if ( ! ( new AuthService() )->disconnect() ) {
				throw new PluginDataCleanupException( 'The ShipBG API token could not be revoked.' );
			}
		} catch ( \Throwable $exception ) {
			throw new PluginDataCleanupException(
				'ShipBG credentials could not be revoked and cleared.',
				0,
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous throwable is chained, never rendered.
				$exception
			);
		}

		self::delete_options( $wpdb );
		self::delete_prefixed_meta( $wpdb, $wpdb->postmeta );
		self::delete_prefixed_meta( $wpdb, $wpdb->usermeta );
		// The prefixed `_shipbg_carrier` item marker is needed to identify
		// ShipBG-owned metadata on orders that retained another method_id.
		self::delete_shipping_item_meta( $wpdb );
		self::delete_prefixed_meta( $wpdb, $wpdb->prefix . 'woocommerce_order_itemmeta' );
		self::delete_prefixed_meta( $wpdb, $wpdb->prefix . 'wc_orders_meta' );
		self::delete_shipping_zone_methods( $wpdb );
	}

	/**
	 * Delete ShipBG-owned WordPress and WooCommerce options.
	 *
	 * @param \wpdb $wpdb WordPress database access.
	 * @throws PluginDataCleanupException When an option cannot be deleted.
	 */
	private static function delete_options( \wpdb $wpdb ): void {
		$prefixes = array(
			'shipbg_',
			'_transient_shipbg_',
			'_transient_timeout_shipbg_',
			'_site_transient_shipbg_',
			'_site_transient_timeout_shipbg_',
			'woocommerce_shipbg_',
		);

		foreach ( $prefixes as $prefix ) {
			$option_names = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( $prefix ) . '%'
				)
			);

			if ( ! is_array( $option_names ) ) {
				throw new PluginDataCleanupException( 'Database error while reading plugin options.' );
			}
			self::assert_database_has_no_error( $wpdb );

			foreach ( $option_names as $option_name ) {
				$option_name = (string) $option_name;
				if ( delete_option( $option_name ) ) {
					continue;
				}

				$missing = new \stdClass();
				$stored  = get_option( $option_name, $missing );
				if ( $missing !== $stored ) {
					throw new PluginDataCleanupException( 'A plugin option could not be deleted.' );
				}
			}
		}
	}

	/**
	 * Delete ShipBG metadata from an existing metadata table.
	 *
	 * @param \wpdb  $wpdb  WordPress database access.
	 * @param string $table Metadata table name.
	 */
	private static function delete_prefixed_meta( \wpdb $wpdb, string $table ): void {
		if ( ! self::table_exists( $wpdb, $table ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is assembled from trusted wpdb properties.
		self::run_database_query(
			$wpdb,
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is assembled from trusted wpdb properties.
				"DELETE FROM {$table} WHERE meta_key LIKE %s",
				$wpdb->esc_like( '_shipbg_' ) . '%'
			)
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is assembled from trusted wpdb properties.
		$remaining = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is assembled from trusted wpdb properties.
				"SELECT COUNT(*) FROM {$table} WHERE meta_key LIKE %s",
				$wpdb->esc_like( '_shipbg_' ) . '%'
			)
		);
		self::assert_nothing_remains( $wpdb, $remaining );
	}

	/**
	 * Delete legacy unprefixed ShipBG metadata only from ShipBG shipping items.
	 *
	 * @param \wpdb $wpdb WordPress database access.
	 */
	private static function delete_shipping_item_meta( \wpdb $wpdb ): void {
		$itemmeta_table = $wpdb->prefix . 'woocommerce_order_itemmeta';
		$items_table    = $wpdb->prefix . 'woocommerce_order_items';

		if (
			! self::table_exists( $wpdb, $itemmeta_table )
			|| ! self::table_exists( $wpdb, $items_table )
		) {
			return;
		}

		$join = "
			FROM {$itemmeta_table} AS plugin_meta
			INNER JOIN {$items_table} AS shipping_item
				ON shipping_item.order_item_id = plugin_meta.order_item_id
			LEFT JOIN {$itemmeta_table} AS method_meta
				ON method_meta.order_item_id = plugin_meta.order_item_id
				AND method_meta.meta_key = %s
			LEFT JOIN {$itemmeta_table} AS shipbg_marker
				ON shipbg_marker.order_item_id = plugin_meta.order_item_id
				AND shipbg_marker.meta_key = %s
			WHERE shipping_item.order_item_type = %s
				AND (
					method_meta.meta_value IN ( %s, %s, %s )
					OR shipbg_marker.meta_id IS NOT NULL
				)
				AND plugin_meta.meta_key IN ( %s, %s, %s, %s, %s, %s, %s, %s )
		";
		$args = array(
			'method_id',
			'_shipbg_carrier',
			'shipping',
			'shipbg',
			'shipbg_to_address',
			'shipbg_pickup_point',
			'carrier',
			'carrier_account_id',
			'service_type',
			'service_code',
			'estimated_days',
			'currency',
			'pickup_point_id',
			'pickup_point_name',
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Both table names come from the trusted wpdb prefix.
		self::run_database_query(
			$wpdb,
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The table names are trusted and every value uses a placeholder.
			$wpdb->prepare( 'DELETE plugin_meta ' . $join, ...$args ),
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Both table names come from the trusted wpdb prefix.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The table names are trusted and every value uses a placeholder.
		$remaining = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) ' . $join, ...$args ) );
		self::assert_nothing_remains( $wpdb, $remaining );
	}

	/**
	 * Delete ShipBG shipping methods from WooCommerce zones.
	 *
	 * @param \wpdb $wpdb WordPress database access.
	 */
	private static function delete_shipping_zone_methods( \wpdb $wpdb ): void {
		$table = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
		if ( ! self::table_exists( $wpdb, $table ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is assembled from the trusted wpdb prefix.
		self::run_database_query(
			$wpdb,
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is assembled from the trusted wpdb prefix.
				"DELETE FROM {$table} WHERE method_id IN ( %s, %s, %s )",
				'shipbg',
				'shipbg_to_address',
				'shipbg_pickup_point'
			)
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is assembled from the trusted wpdb prefix.
		$remaining = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is assembled from the trusted wpdb prefix.
				"SELECT COUNT(*) FROM {$table} WHERE method_id IN ( %s, %s, %s )",
				'shipbg',
				'shipbg_to_address',
				'shipbg_pickup_point'
			)
		);
		self::assert_nothing_remains( $wpdb, $remaining );
	}

	/**
	 * Check whether a database table exists.
	 *
	 * @param \wpdb  $wpdb  WordPress database access.
	 * @param string $table Table name.
	 */
	private static function table_exists( \wpdb $wpdb, string $table ): bool {
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$wpdb->esc_like( $table )
			)
		);
		self::assert_database_has_no_error( $wpdb );

		return $table === $found;
	}

	/**
	 * Run a mutating database query and fail if WordPress reports an error.
	 *
	 * @param \wpdb  $wpdb  WordPress database access.
	 * @param string $query Prepared SQL query.
	 * @throws PluginDataCleanupException When the query fails.
	 */
	private static function run_database_query( \wpdb $wpdb, string $query ): void {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Queries are prepared by the caller after trusted table names are selected.
		if ( false === $wpdb->query( $query ) ) {
			throw new PluginDataCleanupException( 'A plugin data cleanup query failed.' );
		}
	}

	/**
	 * Ensure a database read did not fail.
	 *
	 * @param \wpdb $wpdb WordPress database access.
	 * @throws PluginDataCleanupException When the database reports an error.
	 */
	private static function assert_database_has_no_error( \wpdb $wpdb ): void {
		if ( '' !== (string) $wpdb->last_error ) {
			throw new PluginDataCleanupException( 'A plugin data cleanup database read failed.' );
		}
	}

	/**
	 * Verify that a cleanup query removed every matching row.
	 *
	 * @param \wpdb $wpdb      WordPress database access.
	 * @param mixed $remaining Remaining-row count.
	 * @throws PluginDataCleanupException When rows remain or verification fails.
	 */
	private static function assert_nothing_remains( \wpdb $wpdb, $remaining ): void {
		self::assert_database_has_no_error( $wpdb );

		if ( null === $remaining ) {
			throw new PluginDataCleanupException( 'Plugin data cleanup verification failed.' );
		}

		if ( 0 !== (int) $remaining ) {
			throw new PluginDataCleanupException( 'Plugin data cleanup left matching rows.' );
		}
	}
}
