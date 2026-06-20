# Plugin Source (`src/`)

PSR-4 namespaced `ShipBG\WooCommerce\…`. Read `/home/shipbg/woocommerce/AGENTS.md` first for build, PHPCS, wire-contract, and anti-patterns. This file describes the per-folder responsibilities only.

---

## Folder Map

```
src/
├── API/           # HTTP client (Client.php) + REST endpoints under Endpoints/ (wp-json/shipbg/v1/*)
├── Admin/         # WP admin UI — settings, order metabox, bulk actions, carrier config, SetupWizard
├── Blocks/        # WooCommerce Blocks (Cart/Checkout) integration + extension
├── Core/          # Plugin bootstrap — Plugin.php (DI/registration), Container, Activator, Logger
├── Emails/        # WC email customizations (tracking email)
├── Frontend/      # My Account tracking widget + customer-facing display
├── Privacy/       # GDPR exporter/eraser hooks
├── Services/      # AuthService, RateService, Shipment/Label/Tracking/Return/PickupPoint services, CarrierService
├── Settings/      # Standalone setting objects (checkout mode)
├── Shipping/      # ShippingMethod registration, ClassicCheckoutHandler, COD + order-integration hooks
└── Webhooks/      # Inbound carrier webhooks → WC order updates
```

---

## Key Entry Points

| File | Role |
|---|---|
| `../shipbg-for-woocommerce.php` | WP plugin header. Loads composer autoloader. Calls `Plugin::instance()`. |
| `Core/Plugin.php` | Bootstraps everything. Registers hooks, REST endpoints, shipping methods, enqueues assets, exposes `get_api_url()` + `get_api_client()`. |
| `Shipping/ShipBGShippingMethod.php` | Registers WC shipping methods. Builds `carrier_options` payload, fetches rates, packs them into WC rate objects. |
| `Shipping/ClassicCheckoutHandler.php` | jQuery-driven classic checkout integration. Enqueues `assets/js/checkout/classic-checkout.js`. Passes a script-localised `params` bag (geocode URL, pickup-points URL, currency symbol, customer coords, …). |
| `API/Client.php` | The only place that does HTTP to the Laravel backend. Reads token from `AuthService`. Returns parsed JSON or throws typed exception. |
| `Services/AuthService.php` | Encrypted token storage in `wp_options`. Self-heals plaintext Sanctum tokens. |
| `Services/RateService.php` | Builds the `/checkout/options` payload and fans the response shape directly into WC. **No legacy translators** — backend shape is consumed as-is. |
| `API/Endpoints/CarriersEndpoint.php` | REST proxy for `/carriers` and `/carrier-accounts`. Performs flat→nested field transformation on save (`saturday_delivery` → `settings.econt_defaults.saturday_delivery`). |
| `API/Endpoints/GeocodeEndpoint.php` | Proxies geocoding to the backend, wraps single-point response into a 1-feature Photon FeatureCollection for the existing JS map. |
| `API/Endpoints/ConnectCallbackEndpoint.php` | Email OTP callback. Uses a bearer state token (NOT `current_user_can()`) for authentication. |
| `Admin/CarrierSettings.php` | Per-carrier credential + defaults UI. Gates the "Sandbox" badge on the backend manifest's `supports_sandbox` (NOT hardcoded). |

---

## Order Meta (HPOS Compatible)

| Meta Key | Purpose |
|---|---|
| `_shipbg_shipment_id` | ShipBG shipment UUID |
| `_shipbg_tracking_number` / `_shipbg_tracking_code` | Carrier tracking code |
| `_shipbg_carrier` | Carrier slug (`speedy`, `econt`, …) |
| `_shipbg_service_type` / `_shipbg_delivery_type` | `door_to_door` / `door_to_office` / `door_to_locker` |
| `_shipbg_carrier_account_id` | Which courier_account was used |
| `_shipbg_label_url` | Generated label PDF/ZPL URL |
| `_shipbg_pickup_point_id` | Selected office/locker (when applicable) |

**Use `$order->get_meta('_shipbg_xxx')` / `$order->update_meta_data($key, $value); $order->save();`** — never `update_post_meta()` / `get_post_meta()`. The plugin runs against HPOS.

---

## Wire Contract — Direct, No Translators

The plugin consumes the backend's new shape **directly**. There is no `adapt_*` translator method in `RateService` anymore. If the backend renames a field, rename it on the plugin side too — do not bridge.

| Field | Where read |
|---|---|
| `options.customer_coordinates.{latitude,longitude}` | `classic-checkout.js` MapModal init (`initLeaflet`) |
| `pickup_options[].coordinates.{latitude,longitude}` | `classic-checkout.js` marker plotting |
| `option.price.amount` (int cents) / `option.price.currency` | `RateService` → WC rate object cost field |
| `pickup_id` format `carrier:service:type:pointid` | `ClassicCheckoutHandler` save handler (validates with `strpos(':')`) |
| Request body field `currency` (NOT `display_currency`) | `RateService::quote()` and `BuildCheckoutOptionsAction` callers |

---

## REST Endpoints (registered under `wp-json/shipbg/v1/*`)

All endpoint classes live under `src/API/Endpoints/` (namespace `ShipBG\WooCommerce\API\Endpoints`):

| Path | File | Auth |
|---|---|---|
| `POST /checkout/options` | `API/Endpoints/CheckoutOptionsEndpoint.php` | WC checkout nonce |
| `POST /rates:quote` | `API/Endpoints/RatesEndpoint.php` | WC checkout nonce |
| `GET /pickup-points` | `API/Endpoints/PickupPointsEndpoint.php` | WC nonce |
| `POST /geocode` | `API/Endpoints/GeocodeEndpoint.php` | WC nonce |
| `POST /cancel/{shipmentId}` | `API/Endpoints/CancelEndpoint.php` | `edit_shop_orders` |
| `GET /label/{shipmentId}` | `API/Endpoints/LabelEndpoint.php` | `edit_shop_orders` |
| `GET /carriers` | `API/Endpoints/CarriersEndpoint.php` | `manage_woocommerce` |
| `POST /carrier-accounts` | `API/Endpoints/CarriersEndpoint.php` (save) | `manage_woocommerce` |
| `GET /connect/callback` | `API/Endpoints/ConnectCallbackEndpoint.php` | **bearer state token** (not `current_user_can`) |
| `POST /webhooks/<carrier>` | `Webhooks/*` | signature verification |

The list above is illustrative, not exhaustive — see `src/API/Endpoints/` for the full set (Health, Return, OrderShipments, OrderAddress, AddressNormalize, ShippingZone, Provision, Wizard, CheckoutFields, Tracking, TrackingRefresh, ConnectStart, Disconnect, …). Always register endpoints from `Core/Plugin.php` so they're discoverable in one place. Use `permission_callback` correctly — see the bearer-token caveat for top-level GET endpoints.

---

## Anti-Patterns (specific to `src/`)

- **NEVER** guess or invent fallbacks for missing data. Surface the error.
- **NEVER** read `option.latitude` / `option.longitude` flat — they're nested under `coordinates`. The plugin is on the new shape.
- **NEVER** reintroduce `adapt_*` translator methods. The contract is direct.
- **NEVER** use `current_user_can()` in a REST `permission_callback` reached via popup/redirect. Use a CSRF state bearer.
- **NEVER** access `postmeta` directly — use `$order->get_meta()` / `update_meta_data()` (HPOS).
- **NEVER** load static options from PHP into a Select/Repeater without verifying they match the backend manifest. The "Sandbox" badge mistake (showing sandbox tab for carriers without sandbox capability) was caused by exactly this.

---

## Where to Look

| Task | Start here |
|---|---|
| Add a REST proxy endpoint | `API/Endpoints/<Name>Endpoint.php` + register in `Core/Plugin.php` |
| Change classic checkout behaviour | `Shipping/ClassicCheckoutHandler.php` + `assets/js/checkout/classic-checkout.js` |
| Add to the order admin metabox | `Admin/OrderMetaBox.php` + `assets/js/admin/order-metabox.js` |
| Settings page | `Admin/Settings.php`, `Admin/CarrierSettings.php` + `templates/admin/*` |
| Webhook handler for a new carrier | `Webhooks/<Carrier>WebhookHandler.php` |
| Tracking widget on My Account | `Frontend/TrackingDisplay.php` |
| First-time setup wizard | `Admin/SetupWizard.php`, `API/Endpoints/ConnectCallbackEndpoint.php` |
