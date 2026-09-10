<?php
/**
 * Connection panel partial — shared between Settings page (wc-settings&tab=shipbg)
 * and Setup Wizard step 1 so both surfaces show identical account info.
 *
 * Required variables (provided via Settings::prepare_connection_data() + caller):
 *   $is_connected, $status_label, $status_class
 *   $account_email, $domain_value, $plan_slug, $plan_label
 *   $usage_text, $usage_percent, $usage_class, $show_usage
 *   $manage_url, $show_upgrade_notice, $upgrade_notice_text
 *   $show_webhook_warning, $webhook_warning_text
 *   $integration_pilot_badge (null|'enabled'|'hotfix')
 *   $show_api_rollout_badge (bool)
 *   $show_rerun_cta (bool — hidden inside the wizard itself)
 *
 * @package ShipBG
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div id="shipbg-connection" class="shipbg-connection-panel <?php echo esc_attr( $status_class ); ?>">
	<h3 class="shipbg-connection-panel__title">
		<?php esc_html_e( 'Connection Status', 'shipbg-for-woocommerce' ); ?>
	</h3>

	<div class="shipbg-connection-panel__status">
		<span class="shipbg-status-indicator"></span>
		<strong id="shipbg-status-text"><?php echo esc_html( $status_label ); ?></strong>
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

	<?php if ( $is_connected ) { ?>
		<div class="shipbg-account-details">
			<div class="shipbg-account-row">
				<span class="shipbg-account-label"><?php esc_html_e( 'Account', 'shipbg-for-woocommerce' ); ?></span>
				<span class="shipbg-account-value">
					<?php if ( '' !== $account_email ) { ?>
						<code><?php echo esc_html( $account_email ); ?></code>
					<?php } else { ?>
						&mdash;
					<?php } ?>
				</span>
			</div>
			<div class="shipbg-account-row">
				<span class="shipbg-account-label"><?php esc_html_e( 'Domain', 'shipbg-for-woocommerce' ); ?></span>
				<span class="shipbg-account-value">
					<?php if ( '' !== $domain_value ) { ?>
						<code><?php echo esc_html( $domain_value ); ?></code>
					<?php } else { ?>
						&mdash;
					<?php } ?>
				</span>
			</div>
			<div class="shipbg-account-row">
				<span class="shipbg-account-label"><?php esc_html_e( 'Plan', 'shipbg-for-woocommerce' ); ?></span>
				<span class="shipbg-account-value">
					<?php if ( '' !== $plan_slug ) { ?>
						<span class="shipbg-plan-badge shipbg-plan-badge--<?php echo esc_attr( $plan_slug ); ?>"><?php echo esc_html( $plan_label ); ?></span>
					<?php } else { ?>
						&mdash;
					<?php } ?>
				</span>
			</div>
			<div class="shipbg-account-row">
				<span class="shipbg-account-label"><?php esc_html_e( 'Shipments', 'shipbg-for-woocommerce' ); ?></span>
				<span class="shipbg-account-value">
					<div class="shipbg-usage">
						<?php if ( $show_usage ) { ?>
							<div class="shipbg-usage__bar">
								<div class="shipbg-usage__fill<?php echo esc_attr( $usage_class ); ?>" style="width: <?php echo esc_attr( (string) $usage_percent ); ?>%"></div>
							</div>
						<?php } ?>
						<span class="shipbg-usage__text"><?php echo esc_html( $usage_text ); ?></span>
					</div>
				</span>
			</div>
			<?php if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { ?>
				<div class="shipbg-account-row shipbg-account-row--meta">
					<span class="shipbg-account-label"><?php esc_html_e( 'API endpoint', 'shipbg-for-woocommerce' ); ?></span>
					<span class="shipbg-account-value">
						<code><?php echo esc_html( \ShipBG\WooCommerce\Core\Plugin::get_api_url() ); ?></code>
						<small class="shipbg-endpoint-source">
							<?php
							$api_source = \ShipBG\WooCommerce\Core\Plugin::get_api_url_source();
							if ( 'constant' === $api_source ) {
								esc_html_e( 'via SHIPBG_API_URL constant', 'shipbg-for-woocommerce' );
							} elseif ( 'filter' === $api_source ) {
								esc_html_e( 'via shipbg_api_url filter', 'shipbg-for-woocommerce' );
							} else {
								esc_html_e( 'production default', 'shipbg-for-woocommerce' );
							}
							?>
						</small>
					</span>
				</div>
			<?php } ?>
			<?php if ( $show_upgrade_notice ) { ?>
				<div class="shipbg-upgrade-notice">
					<svg class="shipbg-upgrade-notice__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
						<path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a.75.75 0 000 1.5h.253a.25.25 0 01.244.304l-.459 2.066A1.75 1.75 0 0010.747 15H11a.75.75 0 000-1.5h-.253a.25.25 0 01-.244-.304l.459-2.066A1.75 1.75 0 009.253 9H9z" clip-rule="evenodd"/>
					</svg>
					<div class="shipbg-upgrade-notice__body">
						<p class="shipbg-upgrade-notice__text"><?php echo esc_html( $upgrade_notice_text ); ?></p>
						<?php if ( '' !== $manage_url ) { ?>
							<a href="<?php echo esc_url( $manage_url ); ?>" target="_blank" rel="noopener noreferrer" class="shipbg-upgrade-notice__cta">
								<?php esc_html_e( 'Upgrade to Growth', 'shipbg-for-woocommerce' ); ?> &rarr;
							</a>
						<?php } ?>
					</div>
				</div>
			<?php } ?>
			<?php if ( ! empty( $show_webhook_warning ) ) { ?>
				<div class="shipbg-upgrade-notice">
					<svg class="shipbg-upgrade-notice__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
						<path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a.75.75 0 000 1.5h.253a.25.25 0 01.244.304l-.459 2.066A1.75 1.75 0 0010.747 15H11a.75.75 0 000-1.5h-.253a.25.25 0 01-.244-.304l.459-2.066A1.75 1.75 0 009.253 9H9z" clip-rule="evenodd"/>
					</svg>
					<div class="shipbg-upgrade-notice__body">
						<p class="shipbg-upgrade-notice__text"><?php echo esc_html( $webhook_warning_text ); ?></p>
					</div>
				</div>
			<?php } ?>
			<div class="shipbg-account-actions">
				<?php if ( '' !== $manage_url ) { ?>
					<a href="<?php echo esc_url( $manage_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e( 'Manage Subscription', 'shipbg-for-woocommerce' ); ?> &nearr;</a>
				<?php } ?>
				<button type="button" id="shipbg-disconnect" class="button button-link-delete">
					<?php esc_html_e( 'Disconnect', 'shipbg-for-woocommerce' ); ?>
				</button>
			</div>
		</div>
	<?php } else { ?>
		<p class="shipbg-connection-panel__actions">
			<button type="button" id="shipbg-connect" class="button button-primary">
				<?php esc_html_e( 'Connect to ShipBG', 'shipbg-for-woocommerce' ); ?>
			</button>
			<span id="shipbg-connect-status" class="shipbg-connect-status"></span>
		</p>
	<?php } ?>

	<?php if ( ! empty( $show_rerun_cta ) ) { ?>
		<div class="shipbg-wizard-cta">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . \ShipBG\WooCommerce\Admin\SetupWizard::MENU_SLUG ) ); ?>" class="button">
				<?php esc_html_e( 'Re-run setup wizard', 'shipbg-for-woocommerce' ); ?>
			</a>
		</div>
	<?php } ?>

	<div id="shipbg-connection-notice" class="notice inline" style="display:none;"></div>
</div>
