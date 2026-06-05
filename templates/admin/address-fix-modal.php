<?php
/**
 * Econt address-fix modal. Hidden until the metabox JS opens it after a
 * create attempt fails with an unresolved-address error. Content is populated
 * from window.shipbgMetabox.addressFix by order-metabox.js.
 *
 * @package ShipBG\WooCommerce
 */

defined( 'ABSPATH' ) || exit;
?>
<div id="shipbg-addr-modal" class="shipbg-addr-modal" style="display:none" role="dialog" aria-modal="true" aria-labelledby="shipbg-addr-modal-title">
	<div class="shipbg-addr-overlay"></div>
	<div class="shipbg-addr-container">
		<div class="shipbg-addr-header">
			<h3 id="shipbg-addr-modal-title"></h3>
			<button type="button" class="shipbg-addr-close" aria-label="<?php esc_attr_e( 'Close', 'shipbg-for-woocommerce' ); ?>">&times;</button>
		</div>

		<p class="shipbg-addr-intro"></p>
		<p class="shipbg-addr-error" data-role="econt-message"></p>

		<fieldset class="shipbg-addr-recipient">
			<legend data-role="recipient-legend"></legend>
			<div data-role="recipient-name"></div>
			<div><span data-role="recipient-phone"></span> &nbsp; <span data-role="recipient-email"></span></div>
			<div><em data-role="recipient-typed"></em></div>
		</fieldset>

		<div class="shipbg-addr-mode">
			<label><input type="radio" name="shipbg-addr-mode" value="free" checked /> <span data-role="mode-free"></span></label>
			<label><input type="radio" name="shipbg-addr-mode" value="advanced" /> <span data-role="mode-advanced"></span></label>
		</div>

		<div class="shipbg-addr-fields">
			<label><span data-role="label-line1"></span>
				<input type="text" data-field="address_1" />
			</label>
			<label><span data-role="label-line2"></span>
				<input type="text" data-field="address_2" />
			</label>
			<label><span data-role="label-city"></span>
				<input type="text" data-field="city" />
			</label>
			<label><span data-role="label-postcode"></span>
				<input type="text" data-field="postcode" />
			</label>
		</div>

		<div class="shipbg-addr-advanced" style="display:none">
			<label><span data-role="adv-city-label"></span>
				<select data-adv="city" style="width:100%"></select>
			</label>

			<div class="shipbg-addr-adv-type">
				<label><input type="radio" name="shipbg-addr-adv-type" value="street" checked /> <span data-role="adv-type-street"></span></label>
				<label><input type="radio" name="shipbg-addr-adv-type" value="quarter" /> <span data-role="adv-type-quarter"></span></label>
			</div>

			<div data-adv-block="street">
				<label><span data-role="adv-street-label"></span>
					<select data-adv="street" style="width:100%"></select>
				</label>
				<label><span data-role="adv-no-label"></span>
					<input type="text" data-adv="num" />
				</label>
				<label><span data-role="adv-other-label"></span>
					<input type="text" data-adv="other-street" />
				</label>
			</div>

			<div data-adv-block="quarter" style="display:none">
				<label><span data-role="adv-quarter-label"></span>
					<select data-adv="quarter" style="width:100%"></select>
				</label>
				<label><span data-role="adv-other-quarter-label"></span>
					<input type="text" data-adv="other-quarter" />
				</label>
			</div>
		</div>

		<div class="shipbg-addr-actions-check">
			<button type="button" class="button shipbg-addr-check"></button>
		</div>

		<div class="shipbg-addr-preview" data-role="preview" data-state="empty"></div>

		<div class="shipbg-addr-footer">
			<button type="button" class="button shipbg-addr-cancel"></button>
			<button type="button" class="button button-primary shipbg-addr-save" disabled></button>
		</div>
	</div>
</div>
