<?php
/**
 * Shared, click-to-load checkout recording.
 *
 * @var array  $clips     Recording files and translated names.
 * @var string $media_url Local asset directory URL.
 * @package ShipBG\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

$first_clip = $clips[0];
?>
<div class="shipbg-recording" data-shipbg-recording>
	<?php if ( count( $clips ) > 1 ) { ?>
		<div class="shipbg-recording-switch" role="group" aria-label="<?php esc_attr_e( 'Checkout recordings', 'shipbg-for-woocommerce' ); ?>">
			<?php foreach ( $clips as $index => $clip ) { ?>
				<button type="button" aria-pressed="<?php echo 0 === $index ? 'true' : 'false'; ?>" data-recording-src="<?php echo esc_url( $media_url . $clip['file'] . '.mp4' ); ?>" data-recording-poster="<?php echo esc_url( $media_url . $clip['file'] . '.webp' ); ?>" data-recording-name="<?php echo esc_attr( $clip['name'] ); ?>"><?php echo esc_html( $clip['label'] ); ?></button>
			<?php } ?>
		</div>
	<?php } ?>
	<div class="shipbg-recording-frame">
		<video width="680" height="800" preload="none" muted playsinline tabindex="-1" poster="<?php echo esc_url( $media_url . $first_clip['file'] . '.webp' ); ?>" data-recording-src="<?php echo esc_url( $media_url . $first_clip['file'] . '.mp4' ); ?>" aria-label="<?php echo esc_attr( $first_clip['name'] ); ?>"></video>
		<button type="button" class="shipbg-recording-play" aria-label="<?php echo esc_attr( __( 'Play', 'shipbg-for-woocommerce' ) . ': ' . $first_clip['name'] ); ?>">
			<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
			<span data-recording-action><?php esc_html_e( 'Play', 'shipbg-for-woocommerce' ); ?></span>
		</button>
	</div>
	<p class="shipbg-recording-status" role="status" aria-live="polite" hidden></p>
</div>
