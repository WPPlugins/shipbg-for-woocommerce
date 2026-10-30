<?php
/**
 * Non-interactive reserved rows while onboarding data is in flight.
 *
 * @package ShipBG\WooCommerce
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="shipbg-onboarding-skeleton" aria-hidden="true">
	<?php for ( $row = 0; $row < 9; $row++ ) : ?>
		<div class="shipbg-skeleton-row">
			<span class="shipbg-skeleton-icon"></span>
			<span class="shipbg-skeleton-copy"><span></span><span></span></span>
		</div>
	<?php endfor; ?>
</div>
