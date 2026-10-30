<?php
/**
 * Account summary or connect action, using ConnectionPanelData variables.
 *
 * @package ShipBG\WooCommerce
 */

defined( 'ABSPATH' ) || exit;
?>
<div id="shipbg-connection" class="<?php echo esc_attr( $is_connected ? 'shipbg-account-summary' : 'shipbg-connection-panel' ); ?> <?php echo esc_attr( $status_class ); ?>">
	<?php if ( $is_connected ) { ?>
		<div class="shipbg-account-summary__identity">
			<span class="shipbg-status-indicator" title="<?php echo esc_attr( $status_label ); ?>" aria-hidden="true"></span>
			<span class="screen-reader-text"><?php echo esc_html( $status_label ); ?>: </span>
			<strong><?php echo esc_html( $account_email ); ?></strong>
		</div>
		<button type="button" id="shipbg-disconnect" class="button-link button-link-delete shipbg-account-summary__disconnect"><?php esc_html_e( 'Disconnect', 'shipbg-for-woocommerce' ); ?></button>
		<div class="shipbg-account-summary__details">
			<?php if ( '' !== $domain_value ) { ?>
				<span><span class="screen-reader-text"><?php esc_html_e( 'Domain', 'shipbg-for-woocommerce' ); ?>: </span><?php echo esc_html( $domain_value ); ?></span>
			<?php } ?>
			<?php if ( '' !== $plan_slug ) { ?>
				<span><?php esc_html_e( 'Plan', 'shipbg-for-woocommerce' ); ?>: <strong><?php echo esc_html( $plan_label ); ?></strong></span>
			<?php } ?>
			<?php if ( ! empty( $show_api_rollout_badge ) && in_array( $integration_pilot_badge, array( 'enabled', 'hotfix' ), true ) ) { ?>
				<span class="shipbg-api-rollout-badge shipbg-api-rollout-badge--<?php echo esc_attr( $integration_pilot_badge ); ?>">
					<?php
					if ( 'hotfix' === $integration_pilot_badge ) {
						esc_html_e( 'API rollout hotfix active', 'shipbg-for-woocommerce' );
					} else {
						esc_html_e( 'API rollout pilot active', 'shipbg-for-woocommerce' );
					}
					?>
				</span>
			<?php } ?>
		</div>
		<?php if ( $show_usage || 'pro' === $plan_slug ) { ?>
			<div class="shipbg-usage shipbg-account-summary__usage">
				<span class="screen-reader-text"><?php esc_html_e( 'Shipments', 'shipbg-for-woocommerce' ); ?>: </span>
				<?php if ( $show_usage ) { ?>
					<div class="shipbg-usage__bar" role="progressbar" aria-label="<?php esc_attr_e( 'Shipments', 'shipbg-for-woocommerce' ); ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) $usage_percent ); ?>" aria-valuetext="<?php echo esc_attr( $usage_text ); ?>">
						<div class="shipbg-usage__fill<?php echo esc_attr( $usage_class ); ?>" style="width: <?php echo esc_attr( (string) $usage_percent ); ?>%"></div>
					</div>
				<?php } ?>
				<span class="shipbg-usage__text"><?php echo esc_html( $usage_text ); ?></span>
			</div>
		<?php } ?>
		<div class="shipbg-account-summary__links">
			<?php if ( ! empty( $show_rerun_cta ) ) { ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . \ShipBG\WooCommerce\Admin\SetupWizard::MENU_SLUG ) ); ?>"><?php esc_html_e( 'Re-run setup wizard', 'shipbg-for-woocommerce' ); ?></a>
			<?php } ?>
			<?php if ( '' !== $manage_url ) { ?>
				<a href="<?php echo esc_url( $manage_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Manage Subscription', 'shipbg-for-woocommerce' ); ?></a>
			<?php } ?>
		</div>
		<?php if ( $show_upgrade_notice ) { ?>
			<p class="shipbg-account-summary__warning"><?php echo esc_html( $upgrade_notice_text ); ?></p>
		<?php } ?>
		<?php if ( ! empty( $show_webhook_warning ) ) { ?>
			<div class="shipbg-account-summary__warning">
				<p class="shipbg-account-summary__warning-title"><strong><?php echo esc_html( $webhook_warning['title'] ); ?></strong></p>
				<p><?php echo esc_html( $webhook_warning['impact'] ); ?></p>
				<p><?php echo esc_html( $webhook_warning['detail'] ); ?></p>
				<?php if ( ! empty( $webhook_warning['steps'] ) ) { ?>
					<ul>
						<?php foreach ( $webhook_warning['steps'] as $shipbg_webhook_step ) { ?>
							<li><?php echo esc_html( $shipbg_webhook_step ); ?></li>
						<?php } ?>
					</ul>
				<?php } ?>
			</div>
		<?php } ?>
		<dialog id="shipbg-disconnect-dialog" class="shipbg-account-dialog" aria-labelledby="shipbg-disconnect-title" aria-describedby="shipbg-disconnect-description">
			<h2 id="shipbg-disconnect-title"><?php esc_html_e( 'Disconnect from ShipBG?', 'shipbg-for-woocommerce' ); ?></h2>
			<p id="shipbg-disconnect-description"><?php esc_html_e( 'You will need to reconnect your store to use ShipBG settings and shipping.', 'shipbg-for-woocommerce' ); ?></p>
			<div id="shipbg-disconnect-notice" role="alert" hidden></div>
			<div class="shipbg-account-dialog__actions">
				<button type="button" class="button" id="shipbg-cancel-disconnect"><?php esc_html_e( 'Cancel', 'shipbg-for-woocommerce' ); ?></button>
				<button type="button" class="button shipbg-account-dialog__confirm" id="shipbg-confirm-disconnect"><?php esc_html_e( 'Disconnect', 'shipbg-for-woocommerce' ); ?></button>
			</div>
		</dialog>
	<?php } else { ?>
		<h3 class="shipbg-connection-panel__title"><?php esc_html_e( 'Connection Status', 'shipbg-for-woocommerce' ); ?></h3>
		<div class="shipbg-connection-panel__status">
			<span class="shipbg-status-indicator" aria-hidden="true"></span>
			<strong id="shipbg-status-text"><?php echo esc_html( $status_label ); ?></strong>
		</div>
		<p class="shipbg-connection-panel__actions">
			<button type="button" id="shipbg-connect" class="button button-primary"><?php esc_html_e( 'Connect to ShipBG', 'shipbg-for-woocommerce' ); ?></button>
			<span id="shipbg-connect-status" class="shipbg-connect-status"></span>
		</p>
	<?php } ?>
	<div id="shipbg-connection-notice" class="notice inline" hidden></div>
</div>
