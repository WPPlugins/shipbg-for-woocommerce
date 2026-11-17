<?php
/**
 * Pricing Rules Admin Page Template
 *
 * Renders the ShipBG Pricing Rules management page with a sortable
 * rules table and a modal editor for creating and updating rules.
 *
 * @package ShipBG\WooCommerce\Templates
 * @since   1.0.0
 *
 * @var string $order_total_hint What the "Order total" condition is compared with in this shop.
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
		<button type="button" id="shipbg-add-rule" class="button button-primary" data-testid="shipbg-add-rule-btn">
			<?php esc_html_e( 'Add Rule', 'shipbg-for-woocommerce' ); ?>
		</button>
		<button type="button" id="shipbg-from-template" class="button" data-testid="shipbg-from-template-btn" style="margin-left:8px;">
			<?php esc_html_e( 'From template', 'shipbg-for-woocommerce' ); ?>
		</button>
	</p>

	<table class="wp-list-table widefat fixed striped shipbg-rules-table" id="shipbg-rules-table" data-testid="shipbg-rules-table">
		<thead>
			<tr>
				<th class="column-priority" style="width:110px;"><?php esc_html_e( 'Priority', 'shipbg-for-woocommerce' ); ?></th>
				<th class="column-name"><?php esc_html_e( 'Name', 'shipbg-for-woocommerce' ); ?></th>
				<th class="column-conditions"><?php esc_html_e( 'Conditions', 'shipbg-for-woocommerce' ); ?></th>
				<th class="column-action"><?php esc_html_e( 'Action', 'shipbg-for-woocommerce' ); ?></th>
				<th class="column-enabled" style="width:80px;"><?php esc_html_e( 'Enabled', 'shipbg-for-woocommerce' ); ?></th>
				<th class="column-actions" style="width:130px;"><?php esc_html_e( 'Actions', 'shipbg-for-woocommerce' ); ?></th>
			</tr>
		</thead>
		<tbody id="shipbg-rules-list" data-testid="shipbg-rules-list">
			<tr id="shipbg-rules-loading" data-testid="shipbg-rules-loading">
				<td colspan="6"><?php esc_html_e( 'Loading…', 'shipbg-for-woocommerce' ); ?></td>
			</tr>
		</tbody>
	</table>

</div><!-- .wrap -->

<!-- Rule editor modal -->
<div id="shipbg-rule-modal" data-testid="shipbg-rule-modal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;z-index:9999;">
	<div id="shipbg-rule-modal-backdrop" style="position:absolute;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.5);"></div>
	<div id="shipbg-rule-modal-inner" class="shipbg-modal-inner" style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);background:#fff;padding:24px 28px;max-width:760px;max-height:90vh;overflow-y:auto;border-radius:4px;box-shadow:0 4px 24px rgba(0,0,0,.3);">

		<h2 id="shipbg-modal-title" data-testid="shipbg-modal-title"><?php esc_html_e( 'Add Rule', 'shipbg-for-woocommerce' ); ?></h2>

		<p class="description shipbg-modal-currency" data-testid="shipbg-modal-currency" style="margin:-8px 0 12px;">
			<?php
			printf(
				/* translators: %s: store currency code (e.g. BGN, EUR) */
				esc_html__( 'Amounts in %s', 'shipbg-for-woocommerce' ),
				esc_html( get_woocommerce_currency() )
			);
			?>
		</p>

		<div id="shipbg-template-banner" data-testid="shipbg-template-banner" style="display:none;padding:8px 12px;background:#f0f6fc;border-left:4px solid #2271b1;margin-bottom:12px;">
			<?php esc_html_e( 'Started from template:', 'shipbg-for-woocommerce' ); ?>
			<strong id="shipbg-template-banner-name"></strong>
			<a href="#" id="shipbg-template-banner-clear" style="margin-left:8px;"><?php esc_html_e( 'Dismiss', 'shipbg-for-woocommerce' ); ?></a>
		</div>

		<div id="shipbg-rule-form">
			<input type="hidden" id="rule-id" value="" />

			<table class="form-table">
				<tr>
					<th scope="row">
						<label for="rule-name"><?php esc_html_e( 'Name', 'shipbg-for-woocommerce' ); ?> <span class="required">*</span></label>
					</th>
					<td>
						<input type="text" id="rule-name" class="regular-text" data-testid="shipbg-rule-name" placeholder="<?php esc_attr_e( 'e.g. Free shipping over a threshold', 'shipbg-for-woocommerce' ); ?>" />
					</td>
				</tr>
				<tr>
					<th scope="row">
						<?php esc_html_e( 'Conditions', 'shipbg-for-woocommerce' ); ?>
					</th>
					<td>
						<div id="rule-conditions-builder" data-testid="shipbg-conditions-builder"></div>
						<button type="button" id="add-condition" class="button button-small" data-testid="shipbg-add-condition-btn" style="margin-top:6px;">
							<?php esc_html_e( '+ Add Condition', 'shipbg-for-woocommerce' ); ?>
						</button>
						<p class="description"><?php esc_html_e( 'All conditions must match (AND logic). Leave empty to match all rates.', 'shipbg-for-woocommerce' ); ?></p>
						<p class="description" data-testid="shipbg-order-total-hint"><?php echo esc_html( $order_total_hint ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="rule-action-type"><?php esc_html_e( 'Action', 'shipbg-for-woocommerce' ); ?> <span class="required">*</span></label>
					</th>
					<td>
						<select id="rule-action-type" data-testid="shipbg-rule-action-type" style="min-width:200px;">
							<option value="free_shipping"><?php esc_html_e( 'Free Shipping', 'shipbg-for-woocommerce' ); ?></option>
							<option value="flat_rate"><?php esc_html_e( 'Flat Rate', 'shipbg-for-woocommerce' ); ?></option>
							<option value="percentage_discount"><?php esc_html_e( 'Percentage Discount', 'shipbg-for-woocommerce' ); ?></option>
							<option value="fixed_discount"><?php esc_html_e( 'Fixed Discount (amount off)', 'shipbg-for-woocommerce' ); ?></option>
							<option value="merchant_subsidy"><?php esc_html_e( 'Merchant Subsidy', 'shipbg-for-woocommerce' ); ?></option>
						</select>
						<div id="rule-action-params" data-testid="shipbg-rule-action-params" style="margin-top:8px;"></div>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="rule-stop-on-match"><?php esc_html_e( 'Stop on match', 'shipbg-for-woocommerce' ); ?></label>
					</th>
					<td>
						<input type="checkbox" id="rule-stop-on-match" data-testid="shipbg-rule-stop-on-match" checked />
						<span class="description"><?php esc_html_e( 'Stop evaluating further rules after this one fires. Uncheck to allow stacking rules.', 'shipbg-for-woocommerce' ); ?></span>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="rule-enabled"><?php esc_html_e( 'Enabled', 'shipbg-for-woocommerce' ); ?></label>
					</th>
					<td>
						<input type="checkbox" id="rule-enabled" data-testid="shipbg-rule-enabled" checked />
					</td>
				</tr>
				<tr class="shipbg-rule-dates-row" hidden>
					<th scope="row">
						<label for="rule-starts-on"><?php esc_html_e( 'Start date', 'shipbg-for-woocommerce' ); ?></label>
					</th>
					<td>
						<input type="date" id="rule-starts-on" data-testid="shipbg-rule-starts-on" />
						<span class="description"><?php esc_html_e( '(optional) The rule applies from 00:00 on this day.', 'shipbg-for-woocommerce' ); ?></span>
					</td>
				</tr>
				<tr class="shipbg-rule-dates-row" hidden>
					<th scope="row">
						<label for="rule-ends-on"><?php esc_html_e( 'End date', 'shipbg-for-woocommerce' ); ?></label>
					</th>
					<td>
						<input type="date" id="rule-ends-on" data-testid="shipbg-rule-ends-on" />
						<span class="description"><?php esc_html_e( '(optional, inclusive) The rule applies until 23:59 on this day.', 'shipbg-for-woocommerce' ); ?></span>
						<p class="description">
							<?php
							printf(
								/* translators: %s: store timezone from the WordPress settings (e.g. Europe/Sofia) */
								esc_html__( 'Days follow the store timezone: %s. An expired rule stays in the list and stays enabled; extend its end date or delete it.', 'shipbg-for-woocommerce' ),
								esc_html( \ShipBG\WooCommerce\Internal\TrackingDateFormatter::site_timezone_string() )
							);
							?>
						</p>
						<button type="button" id="rule-dates-clear" class="button button-small" data-testid="shipbg-rule-dates-clear">
							<?php esc_html_e( 'Clear dates', 'shipbg-for-woocommerce' ); ?>
						</button>
					</td>
				</tr>
			</table>

			<p class="submit" style="margin-top:12px;">
				<button type="submit" id="shipbg-rule-save" class="button button-primary" data-testid="shipbg-rule-save">
					<?php esc_html_e( 'Save Rule', 'shipbg-for-woocommerce' ); ?>
				</button>
				<button type="button" id="shipbg-modal-cancel" class="button" data-testid="shipbg-modal-cancel" style="margin-left:8px;">
					<?php esc_html_e( 'Cancel', 'shipbg-for-woocommerce' ); ?>
				</button>
				<span id="shipbg-save-status" style="margin-left:12px;font-style:italic;color:#646970;"></span>
			</p>
		</div><!-- #shipbg-rule-form -->

	</div><!-- #shipbg-rule-modal-inner -->
</div><!-- #shipbg-rule-modal -->

<!-- Template picker modal -->
<div id="shipbg-template-picker-modal" data-testid="shipbg-template-picker-modal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;z-index:10000;">
	<div id="shipbg-template-picker-backdrop" style="position:absolute;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.5);"></div>
	<div id="shipbg-template-picker-inner" class="shipbg-modal-inner" style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);background:#fff;padding:24px 28px;max-width:640px;width:90%;max-height:80vh;overflow-y:auto;border-radius:4px;box-shadow:0 4px 24px rgba(0,0,0,.3);">

		<h2><?php esc_html_e( 'Start from a template', 'shipbg-for-woocommerce' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Pick a template to pre-fill the rule editor. You can adjust it before saving.', 'shipbg-for-woocommerce' ); ?>
		</p>

		<ul id="shipbg-template-list" data-testid="shipbg-template-list" style="list-style:none;padding:0;margin:12px 0 0;"></ul>

		<p style="margin-top:12px;">
			<button type="button" id="shipbg-template-cancel" class="button" data-testid="shipbg-template-cancel">
				<?php esc_html_e( 'Cancel', 'shipbg-for-woocommerce' ); ?>
			</button>
		</p>

	</div><!-- #shipbg-template-picker-inner -->
</div><!-- #shipbg-template-picker-modal -->
