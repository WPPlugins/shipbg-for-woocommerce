<?php
/**
 * Local activity index. An empty inbox never needs a ShipBG request.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Internal;

defined( 'ABSPATH' ) || exit;

/** Local batch visibility and per-user acknowledgements. */
class OrderBatchActivity {

	private const OPTION    = 'shipbg_batch_activity';
	private const SEEN      = 'shipbg_batch_seen';
	private const DISMISSED = 'shipbg_batch_dismissed';

	/**
	 * Cache only the facts needed to decide whether to load the corner.
	 *
	 * @param array<string, mixed> $batch Backend batch.
	 * @return void
	 */
	public static function remember( array $batch ): void {
		$index = self::latest();
		$id    = array_key_first( $index );
		if ( null !== $id && strcmp( $id, $batch['id'] ) > 0 ) {
			return;
		}
		$running = 'running' === $batch['status'] || 'ready' !== $batch['documents_status'];
		if ( $id === $batch['id'] && ! ( $index[ $id ]['running'] && ! $running ) ) {
			$revision = $index[ $id ]['revision'];
		} else {
			$revision = wp_generate_uuid4();
		}
		$index                 = array();
		$index[ $batch['id'] ] = array(
			'running'  => $running,
			'problems' => $batch['counts']['needs_fix'] + $batch['counts']['failed'],
			'revision' => $revision,
		);
		update_option( self::OPTION, $index, false );
	}

	/**
	 * The visible latest batch for this user, without network I/O.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function pending(): ?array {
		$index = self::latest();
		$id    = array_key_first( $index );
		if ( null === $id ) {
			return null;
		}
		$dismissed = get_user_meta( get_current_user_id(), self::DISMISSED, true );
		if ( is_array( $dismissed ) && isset( $dismissed[ $id ] ) ) {
			return null;
		}
		$seen          = get_user_meta( get_current_user_id(), self::SEEN, true );
		$entry         = $index[ $id ];
		$entry['seen'] = is_array( $seen ) && isset( $seen[ $id ] ) && $seen[ $id ] === $entry['revision'];
		if ( ! $entry['running'] && ! $entry['problems'] && $entry['seen'] ) {
			return null;
		}
		$entry['id'] = $id;
		return $entry;
	}

	/**
	 * UUIDv7 batch IDs sort by creation time; older history reads cannot replace the latest run.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function latest(): array {
		$index = get_option( self::OPTION, array() );
		krsort( $index, SORT_STRING );
		$latest = array_slice( $index, 0, 1, true );
		if ( count( $index ) > 1 ) {
			update_option( self::OPTION, $latest, false );
		}
		return $latest;
	}

	/**
	 * Hide a run for this user without changing its orders or other users' visibility.
	 *
	 * @param string $id Batch UUID.
	 * @return bool Whether the dismissal is stored.
	 */
	public static function dismiss( string $id ): bool {
		$dismissed = get_user_meta( get_current_user_id(), self::DISMISSED, true );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = array();
		}
		if ( isset( $dismissed[ $id ] ) ) {
			return true;
		}
		$dismissed[ $id ] = true;
		return false !== update_user_meta( get_current_user_id(), self::DISMISSED, $dismissed );
	}

	/**
	 * Acknowledge the cached completed revision, not a browser-supplied status.
	 *
	 * @param string $id Batch UUID.
	 * @return void
	 */
	public static function seen( string $id ): void {
		$index = self::latest();
		if ( ! isset( $index[ $id ] ) || $index[ $id ]['running'] ) {
			return;
		}
		update_user_meta( get_current_user_id(), self::SEEN, array( $id => $index[ $id ]['revision'] ) );
	}
}
