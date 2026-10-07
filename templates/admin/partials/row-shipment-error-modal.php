<?php
/**
 * Shipment failure modal for the orders-list row actions.
 *
 * The carrier/ShipBG reason is rendered verbatim from the API response — the
 * merchant has to see why the waybill was refused, not just that it was.
 *
 * The title comes from the caller because the same modal reports both a
 * refused creation and a refused cancellation; a fixed "was not created"
 * would be false for the second, where the shipment still exists.
 *
 * @package ShipBG\WooCommerce
 *
 * @var string $modal_id WooCommerce modal template identifier.
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<script type="text/html" id="tmpl-<?php echo esc_attr( $modal_id ); ?>">
	<div class="wc-backbone-modal shipbg-row-error-modal">
		<div class="wc-backbone-modal-content">
			<section class="wc-backbone-modal-main" role="dialog" aria-modal="true" aria-labelledby="shipbg-row-error-modal-title">
				<header class="wc-backbone-modal-header">
					<h1 id="shipbg-row-error-modal-title">{{ data.title }}</h1>
					<button type="button" class="modal-close modal-close-link dashicons dashicons-no-alt">
						<span class="screen-reader-text"><?php esc_html_e( 'Close', 'shipbg-for-woocommerce' ); ?></span>
					</button>
				</header>
				<article>
					<p><strong>{{ data.order_label }}</strong></p>
					<p class="shipbg-row-error-modal__reason">{{ data.reason }}</p>
					<p class="description">{{ data.hint }}</p>
				</article>
				<footer>
					<div class="inner">
						<a href="{{ data.order_url }}" class="button button-primary button-large">{{ data.open_label }}</a>
					</div>
				</footer>
			</section>
		</div>
	</div>
	<div class="wc-backbone-modal-backdrop modal-close"></div>
</script>
