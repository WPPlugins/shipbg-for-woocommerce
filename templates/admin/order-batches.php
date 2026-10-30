<?php
/**
 * Bookmarkable batch history.
 *
 * @package ShipBG\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\Internal\TrackingDateFormatter;
use ShipBG\WooCommerce\Services\OrderBatchService;
?>
<div class="wrap shipbg-order-batches">
	<h1><?php esc_html_e( 'ShipBG batches', 'shipbg-for-woocommerce' ); ?></h1>
	<p><a href="<?php echo esc_url( $orders_url ); ?>"><?php esc_html_e( 'Orders', 'shipbg-for-woocommerce' ); ?></a></p>
	<?php if ( 'batch' === $view ) : ?>
		<p><a href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( 'All history', 'shipbg-for-woocommerce' ); ?></a></p>
		<section class="shipbg-batch" data-batch-id="<?php echo esc_attr( $batch_id ); ?>">
			<p><?php esc_html_e( 'Checking shipments…', 'shipbg-for-woocommerce' ); ?></p>
		</section>
	<?php elseif ( '' !== $list_error ) : ?>
		<p role="alert"><?php echo esc_html( $list_error ); ?></p>
	<?php elseif ( empty( $batches ) ) : ?>
		<p><?php esc_html_e( 'No batches yet. Select orders and choose “ShipBG: Create shipments”.', 'shipbg-for-woocommerce' ); ?></p>
	<?php else : ?>
		<table class="widefat shipbg-batch-table">
			<thead><tr>
				<th><?php esc_html_e( 'Started', 'shipbg-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Orders', 'shipbg-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Result', 'shipbg-for-woocommerce' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $batches as $shipbg_batch ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( add_query_arg( 'batch', $shipbg_batch['id'], $list_url ) ); ?>"><?php echo esc_html( TrackingDateFormatter::format( $shipbg_batch['created_at'] ) ); ?></a></td>
					<td><?php echo esc_html( $shipbg_batch['finished'] . ' / ' . $shipbg_batch['total'] ); ?></td>
					<td>
					<?php
						echo esc_html(
							sprintf(
							/* translators: 1: ready, 2: needing a fix, 3: failed. */
								__( '✓ %1$d ready · ⚠ %2$d to fix · ✕ %3$d failed', 'shipbg-for-woocommerce' ),
								$shipbg_batch['counts']['ready'],
								$shipbg_batch['counts']['needs_fix'],
								$shipbg_batch['counts']['failed']
							)
						);
					?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
