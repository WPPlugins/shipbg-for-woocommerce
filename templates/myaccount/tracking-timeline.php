<?php
/**
 * Tracking timeline template.
 *
 * This template can be overridden by copying it to yourtheme/shipbg-for-woocommerce/myaccount/tracking-timeline.php.
 *
 * @package ShipBG\WooCommerce\Templates
 *
 * @var string $tracking_code
 * @var string $carrier
 * @var array<int, array<string, mixed>> $events
 * @var int    $order_id
 * @var ShipBG\WooCommerce\Services\TrackingService $tracking_service
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$events          = is_array( $events ) ? $events : array();
$reversed_events = array_reverse( $events );
$lang            = substr( get_locale(), 0, 2 );

?>
<div class="shipbg-tracking-timeline" id="shipbg-tracking-<?php echo esc_attr( (string) $order_id ); ?>">
	<div class="shipbg-tracking-header">
		<h3 class="shipbg-tracking-title">
			<?php
			if ( $carrier ) {
				/* translators: %s: Carrier name */
				printf( esc_html__( 'Shipment via %s', 'shipbg-for-woocommerce' ), esc_html( $carrier ) );
			} else {
				esc_html_e( 'Shipment Tracking', 'shipbg-for-woocommerce' );
			}
			?>
			<span class="shipbg-tracking-code"><?php echo esc_html( $tracking_code ); ?></span>
		</h3>
		
		<a href="#" class="shipbg-refresh-button" data-order-id="<?php echo esc_attr( (string) $order_id ); ?>" data-order-key="<?php echo esc_attr( isset( $order_key ) ? $order_key : '' ); ?>">
			<span class="shipbg-refresh-spinner"></span>
			<?php esc_html_e( 'Refresh', 'shipbg-for-woocommerce' ); ?>
		</a>
	</div>

	<?php if ( empty( $events ) ) : ?>
		<p><?php esc_html_e( 'No tracking events available yet.', 'shipbg-for-woocommerce' ); ?></p>
	<?php else : ?>
		<div class="shipbg-timeline">
			<?php
			$first = true;
			foreach ( $reversed_events as $event ) :
				$event_status = $event['status'] ?? '';
				$ts           = $event['timestamp'] ?? '';
				$desc         = $event['description'] ?? '';
				$location     = $event['location'] ?? '';

				// Format date.
				$date_formatted = $ts ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $ts ) ) : '';

				// Status Label.
				$status_label = $event_status;
				if ( $tracking_service ) {
					$status_label = $tracking_service->get_status_label( $event_status, $lang );
				}

				$classes = array( 'shipbg-timeline-item' );
				if ( $first ) {
					$classes[] = 'current';
					$first     = false;
				}

				// Add status class for coloring.
				$classes[] = 'shipbg-status-' . sanitize_html_class( $event_status );

				?>
				<div class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>">
					<div class="shipbg-timeline-marker"></div>
					<div class="shipbg-timeline-content">
						<span class="shipbg-event-status"><?php echo esc_html( $status_label ); ?></span>
						<div class="shipbg-event-meta">
							<?php if ( $date_formatted ) : ?>
								<span class="shipbg-event-time">
									<?php echo esc_html( $date_formatted ); ?>
								</span>
							<?php endif; ?>
							
							<?php if ( $location ) : ?>
								<span class="shipbg-event-location">
									<?php echo esc_html( $location ); ?>
								</span>
							<?php endif; ?>
						</div>
						<?php if ( $desc && $desc !== $status_label ) : ?>
							<p class="shipbg-event-description"><?php echo esc_html( $desc ); ?></p>
						<?php endif; ?>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
</div>
