<?php
/**
 * Pricing Rules Admin Page Template
 *
 * @package ShipBG\WooCommerce\Templates
 * @since   1.0.0
 *
 * @var string                $order_total_hint What the order-total condition compares with.
 * @var array<string, string> $i18n             Pricing-rule interface translations.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap" id="shipbg-pricing-rules-wrap">
	<h1><?php esc_html_e( 'ShipBG Pricing Rules', 'shipbg-for-woocommerce' ); ?></h1>
	<p class="description">
		<?php esc_html_e( 'Use pricing rules to change the shipping price shown to customers: fixed prices, free shipping, discounts, or merchant subsidies. Rules are evaluated in priority order (highest number first).', 'shipbg-for-woocommerce' ); ?>
	</p>
	<div id="shipbg-rules-notices" data-testid="shipbg-rules-notices"></div>
	<p class="shipbg-rules-actions">
		<button type="button" id="shipbg-add-rule" class="button button-primary" data-testid="shipbg-add-rule-btn"><?php esc_html_e( 'Add Rule', 'shipbg-for-woocommerce' ); ?></button>
		<button type="button" id="shipbg-from-template" class="button" data-testid="shipbg-from-template-btn"><?php esc_html_e( 'From template', 'shipbg-for-woocommerce' ); ?></button>
	</p>
	<table class="wp-list-table widefat fixed striped shipbg-rules-table" id="shipbg-rules-table" data-testid="shipbg-rules-table">
		<thead>
			<tr>
				<th class="column-priority"><?php esc_html_e( 'Priority', 'shipbg-for-woocommerce' ); ?></th>
				<th class="column-name column-conditions"><?php echo esc_html( $i18n['ruleAndConditions'] ); ?></th>
				<th class="column-action"><?php esc_html_e( 'Action', 'shipbg-for-woocommerce' ); ?></th>
				<th class="column-enabled"><?php esc_html_e( 'Enabled', 'shipbg-for-woocommerce' ); ?></th>
				<th class="column-actions"><?php esc_html_e( 'Actions', 'shipbg-for-woocommerce' ); ?></th>
			</tr>
		</thead>
		<tbody id="shipbg-rules-list" data-testid="shipbg-rules-list">
			<tr id="shipbg-rules-loading" data-testid="shipbg-rules-loading">
				<td colspan="5"><?php esc_html_e( 'Loading…', 'shipbg-for-woocommerce' ); ?></td>
			</tr>
		</tbody>
	</table>
</div>

<div id="shipbg-rule-modal" data-testid="shipbg-rule-modal">
	<div id="shipbg-rule-modal-backdrop"></div>
	<div id="shipbg-rule-modal-inner" class="shipbg-modal-inner" role="dialog" aria-modal="true" aria-labelledby="shipbg-modal-title" tabindex="-1">
		<div class="shipbg-rule-header">
			<div>
				<h2 id="shipbg-modal-title" data-testid="shipbg-modal-title"><?php esc_html_e( 'Add Rule', 'shipbg-for-woocommerce' ); ?></h2>
				<p class="description shipbg-modal-currency" data-testid="shipbg-modal-currency">
					<?php
					printf(
						/* translators: %s: store currency code (e.g. BGN, EUR) */
						esc_html__( 'Amounts in %s', 'shipbg-for-woocommerce' ),
						esc_html( get_woocommerce_currency() )
					);
					?>
				</p>
			</div>
			<button type="button" id="shipbg-modal-close" class="button-link" aria-label="<?php echo esc_attr( $i18n['closeEditor'] ); ?>">&times;</button>
		</div>
		<div id="shipbg-rule-form">
			<input type="hidden" id="rule-id" value="" />
			<div class="shipbg-rule-body">
				<div id="shipbg-template-banner" data-testid="shipbg-template-banner">
					<?php esc_html_e( 'Started from template:', 'shipbg-for-woocommerce' ); ?>
					<strong id="shipbg-template-banner-name"></strong>
					<a href="#" id="shipbg-template-banner-clear"><?php esc_html_e( 'Dismiss', 'shipbg-for-woocommerce' ); ?></a>
				</div>
				<div class="shipbg-rule-name-field">
					<label for="rule-name"><?php esc_html_e( 'Name', 'shipbg-for-woocommerce' ); ?> <span class="required">*</span></label>
					<input type="text" id="rule-name" class="regular-text" data-testid="shipbg-rule-name" placeholder="<?php esc_attr_e( 'e.g. Free shipping over a threshold', 'shipbg-for-woocommerce' ); ?>" />
				</div>
				<div class="shipbg-rule-columns">
					<section class="shipbg-rule-conditions" aria-labelledby="shipbg-conditions-heading">
						<h3 id="shipbg-conditions-heading"><?php esc_html_e( 'Conditions', 'shipbg-for-woocommerce' ); ?></h3>
						<p class="description"><?php esc_html_e( 'All conditions must match (AND logic). Leave empty to match all rates.', 'shipbg-for-woocommerce' ); ?></p>
						<div class="shipbg-condition-head" aria-hidden="true">
							<span><?php echo esc_html( $i18n['conditionField'] ); ?></span>
							<span><?php echo esc_html( $i18n['conditionComparison'] ); ?></span>
							<span><?php echo esc_html( $i18n['conditionValue'] ); ?></span>
						</div>
						<div id="rule-conditions-builder" data-testid="shipbg-conditions-builder"></div>
						<button type="button" id="add-condition" class="button button-small" data-testid="shipbg-add-condition-btn"><?php esc_html_e( '+ Add Condition', 'shipbg-for-woocommerce' ); ?></button>
						<p class="description shipbg-order-total-hint" data-testid="shipbg-order-total-hint"><?php echo esc_html( $order_total_hint ); ?></p>
					</section>
					<section class="shipbg-rule-price" aria-labelledby="shipbg-price-heading">
						<h3 id="shipbg-price-heading"><?php echo esc_html( $i18n['sectionPrice'] ); ?></h3>
						<label for="rule-action-type"><?php esc_html_e( 'Action', 'shipbg-for-woocommerce' ); ?> <span class="required">*</span></label>
						<select id="rule-action-type" data-testid="shipbg-rule-action-type">
							<option value="free_shipping"><?php esc_html_e( 'Free Shipping', 'shipbg-for-woocommerce' ); ?></option>
							<option value="flat_rate"><?php esc_html_e( 'Flat Rate', 'shipbg-for-woocommerce' ); ?></option>
							<option value="percentage_discount"><?php esc_html_e( 'Percentage Discount', 'shipbg-for-woocommerce' ); ?></option>
							<option value="fixed_discount"><?php esc_html_e( 'Fixed Discount (amount off)', 'shipbg-for-woocommerce' ); ?></option>
							<option value="merchant_subsidy"><?php esc_html_e( 'Merchant Subsidy', 'shipbg-for-woocommerce' ); ?></option>
						</select>
						<div id="rule-action-params" data-testid="shipbg-rule-action-params"></div>
						<p id="shipbg-action-explanation" class="description"></p>
					</section>
					<section class="shipbg-rule-settings" aria-labelledby="shipbg-settings-heading">
						<h3 id="shipbg-settings-heading"><?php echo esc_html( $i18n['sectionSettings'] ); ?></h3>
						<label class="shipbg-rule-check" for="rule-enabled">
							<input type="checkbox" id="rule-enabled" data-testid="shipbg-rule-enabled" checked />
							<?php esc_html_e( 'Enabled', 'shipbg-for-woocommerce' ); ?>
						</label>
						<label class="shipbg-rule-check" for="rule-stop-on-match">
							<input type="checkbox" id="rule-stop-on-match" data-testid="shipbg-rule-stop-on-match" checked />
							<?php esc_html_e( 'Stop on match', 'shipbg-for-woocommerce' ); ?>
						</label>
						<p class="description shipbg-stop-help"><?php esc_html_e( 'Stop evaluating further rules after this one fires. Uncheck to allow stacking rules.', 'shipbg-for-woocommerce' ); ?></p>
						<div id="shipbg-rule-dates" class="shipbg-rule-dates-row" hidden>
							<h4><?php echo esc_html( $i18n['activePeriod'] ); ?></h4>
							<div class="shipbg-rule-date-fields">
								<div>
									<label for="rule-starts-on"><?php esc_html_e( 'Start date', 'shipbg-for-woocommerce' ); ?></label>
									<input type="date" id="rule-starts-on" data-testid="shipbg-rule-starts-on" />
									<p class="description"><?php esc_html_e( '(optional) The rule applies from 00:00 on this day.', 'shipbg-for-woocommerce' ); ?></p>
								</div>
								<div>
									<label for="rule-ends-on"><?php esc_html_e( 'End date', 'shipbg-for-woocommerce' ); ?></label>
									<input type="date" id="rule-ends-on" data-testid="shipbg-rule-ends-on" />
									<p class="description"><?php esc_html_e( '(optional, inclusive) The rule applies until 23:59 on this day.', 'shipbg-for-woocommerce' ); ?></p>
								</div>
							</div>
							<p class="description">
								<?php
								printf(
									/* translators: %s: store timezone from the WordPress settings (e.g. Europe/Sofia) */
									esc_html__( 'Days follow the store timezone: %s. An expired rule stays in the list and stays enabled; extend its end date or delete it.', 'shipbg-for-woocommerce' ),
									esc_html( \ShipBG\WooCommerce\Internal\TrackingDateFormatter::site_timezone_string() )
								);
								?>
							</p>
							<button type="button" id="rule-dates-clear" class="button button-small" data-testid="shipbg-rule-dates-clear"><?php esc_html_e( 'Clear dates', 'shipbg-for-woocommerce' ); ?></button>
						</div>
					</section>
				</div>
				<div class="shipbg-rule-summary">
					<strong><?php echo esc_html( $i18n['summaryHeading'] ); ?></strong>
					<p id="shipbg-rule-summary-text"></p>
				</div>
			</div>
			<div class="submit shipbg-rule-footer">
				<span id="shipbg-save-status" role="status"></span>
				<button type="button" id="shipbg-modal-cancel" class="button" data-testid="shipbg-modal-cancel"><?php esc_html_e( 'Cancel', 'shipbg-for-woocommerce' ); ?></button>
				<button type="submit" id="shipbg-rule-save" class="button button-primary" data-testid="shipbg-rule-save"><?php esc_html_e( 'Save Rule', 'shipbg-for-woocommerce' ); ?></button>
			</div>
		</div>
	</div>
</div>

<div id="shipbg-template-picker-modal" data-testid="shipbg-template-picker-modal">
	<div id="shipbg-template-picker-backdrop"></div>
	<div id="shipbg-template-picker-inner" class="shipbg-modal-inner" role="dialog" aria-modal="true" aria-labelledby="shipbg-template-picker-title" tabindex="-1">
		<h2 id="shipbg-template-picker-title"><?php esc_html_e( 'Start from a template', 'shipbg-for-woocommerce' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Pick a template to pre-fill the rule editor. You can adjust it before saving.', 'shipbg-for-woocommerce' ); ?></p>
		<ul id="shipbg-template-list" data-testid="shipbg-template-list"></ul>
		<p><button type="button" id="shipbg-template-cancel" class="button" data-testid="shipbg-template-cancel"><?php esc_html_e( 'Cancel', 'shipbg-for-woocommerce' ); ?></button></p>
	</div>
</div>
