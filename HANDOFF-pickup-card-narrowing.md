# Handoff: pickup cards collapse to the chosen delivery type on point selection

**Reporter:** Odonata staging integration (custom theme checkout, ShipBG optimized mode).
**Date:** 2026-06-30
**Severity:** UX bug — customer can't switch office↔locker for a carrier after picking a point.

---

## Symptom

In **optimized** checkout mode, ShipBG emits one WC rate ("card") per
`(carrier × delivery_type)` — `shipbg_speedy_office`, `shipbg_speedy_locker`,
`shipbg_econt_office`, … When the customer selects a **specific pickup point**
for a carrier, that carrier's *other* delivery-type card disappears:

- Pick a **Speedy office** point → the **Speedy locker** card vanishes.
- Pick a **Speedy locker** point → the **Speedy office** card vanishes.
- Only the **selected carrier** narrows; other carriers' cards are unaffected.

Net effect: once a point is chosen you can no longer switch that carrier between
office and locker without resetting the whole selection.

## Evidence (Playwright trace, Odonata staging)

Available `shipping_method` radios before/after selecting a Speedy office (point id 357):

```
before (Speedy office card clicked, no point yet):
  [local_pickup:6, shipbg_sameday_home_delivery, shipbg_speedy_home_delivery,
   shipbg_econt_home_delivery, shipbg_boxnow_locker, shipbg_speedy_locker,   ← present
   shipbg_sameday_locker, shipbg_speedy_office, shipbg_econt_locker, shipbg_econt_office]

after (office point 357 selected, AJAX done):
  [local_pickup:6, shipbg_sameday_home_delivery, shipbg_speedy_home_delivery,
   shipbg_econt_home_delivery, shipbg_boxnow_locker, shipbg_sameday_locker,
   shipbg_speedy_office, shipbg_econt_locker, shipbg_econt_office]
                                              ↑ shipbg_speedy_locker dropped
```

POST that triggered it (decoded): `shipping_method[0]=shipbg_speedy_office`,
`shipbg_carrier_point_id=357`, `shipbg_selected_option_id=shipbg_speedy_office:357`,
`shipbg_delivery_type=pickup`.

## Root cause

The card set is **not** filtered in the emitter. `ShipBGShippingMethod::emit_granular_rates()`
(`src/Shipping/ShipBGShippingMethod.php` ~L546–610) iterates **all**
`$delivery_options['pickup_options']` and emits one rate per unseen
`carrier:delivery_type`. It does NOT consult `shipbg_selected_option_id` /
`shipbg_carrier_point_id`.

So the narrowing happens **upstream, in the quote response**: when a point is
selected, the re-run `/checkout/options` quote
(`RateService::get_delivery_options()`, `src/Services/RateService.php` L148–198)
returns a **narrowed `pickup_options`** for the selected carrier (only the chosen
delivery_type). The request payload (L151–178) carries recipient lat/lng + a
`$context` array; the selected point enters the request via the caller and the
backend responds with fewer options for that carrier.

**Hypothesis to confirm:** the selected point is being sent into the
`/checkout/options` request (recipient becomes the point location, and/or a
carrier/point filter is added in `$context`), so the backend treats it as
"quote for this specific point" and returns only that carrier's matching
delivery_type. Confirm by logging the request payload diff (filter
`shipbg_rate_request_args` covers `/rates:quote`; add equivalent logging for the
`/checkout/options` payload in `get_delivery_options`) for no-point vs point.

## Suggested fix (your call)

Decouple the **option menu** from the **selected point**:

- The card menu should be quoted **independent of** the selected point — i.e. the
  full `(carrier × delivery_type)` set stays stable across point picks. The
  selected point should only (a) price/lock the chosen rate and (b) be persisted
  for the order. It should NOT shrink the menu.
- Options: quote the menu without the point filter and apply the point only to
  the selected rate's price/meta; or have the backend `/checkout/options` return
  the full `pickup_options` regardless of a passed point; or, in
  `emit_granular_rates`, merge the freshly-quoted (possibly narrowed) options
  with the last full menu so sibling cards persist.

## Related (already worked around downstream — context for you)

WooCommerce core *also* resets `chosen_shipping_methods` to the package default
whenever the available-rate **set** changes
(`wc_get_chosen_shipping_method_for_package()` → `wc_shipping_methods_have_changed()`).
Because the menu narrows on point pick, WC was bouncing the whole selection back
to the cheapest method (store pickup). The Odonata theme patched that with a
`woocommerce_shipping_chosen_method` filter (re-assert the chosen `shipbg_*` rate
when still present). **If you fix the menu narrowing at the source, that theme
workaround becomes unnecessary** — worth noting so the two don't fight.

## Tests to add

- **Unit/integration:** given a `delivery_options` fixture with multiple
  `carrier × delivery_type` entries, `emit_granular_rates()` emits the full card
  set regardless of `shipbg_selected_option_id` / `shipbg_carrier_point_id` in
  session.
- **Quote layer:** `get_delivery_options()` returns the same `pickup_options`
  cardinality with and without a selected point (menu is point-independent).
- **E2E (Playwright):** select a Speedy office → assert the Speedy *locker* card
  is still in the DOM; select a Speedy locker → assert the Speedy *office* card
  is still present; assert chosen method + total stay correct.

## Repro (Odonata staging)

Driver script: `scratchpad/checkout-test.js` (Playwright, drives the PIN-gated
`https://oc.netbird.sk-soft.net` checkout: add product 2009 → Speedy office card
→ select office "железкова" → snapshots `allRadios` + selected card + payments).
Manual: add to cart → checkout → pick Speedy "Офис" → pick an office in the
select2 → observe the Speedy locker card disappear after the AJAX.
