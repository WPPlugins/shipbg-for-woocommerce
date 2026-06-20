# ShipBG for WooCommerce — Plugin Root

WordPress plugin (PHP 8.1+) that bridges WooCommerce checkout/admin to the Laravel API at `https://shipbg.com/api/v1` (or the dev tunnel). Passes WordPress.org review standards.

**Read `/home/shipbg/AGENTS.md` first** for the zero-fallback policy and the never-patch policy. They apply here too.

---

## What This Plugin Does

- Registers two shipping methods: `shipbg_to_address` (door-to-door) and `shipbg_pickup_point` (locker / office).
- Fetches rates from the Laravel API at checkout (classic + blocks).
- Renders a pickup-point selector + map modal in the checkout form.
- Adds a metabox + bulk actions to the order admin page for label generation, cancel, tracking.
- Handles inbound webhooks from the backend (status updates → WC order notes / status transitions).
- Talks to the API via OAuth-like token stored encrypted in `wp_options` (`shipbg_api_token`).

---

## Architectural Role — Thin Platform Adapter

**The plugin is a thin adapter between WooCommerce and the ShipBG backend API. All shipping business logic lives in the backend.** A future Shopify, Magento, or PrestaShop adapter must be able to replicate this plugin's functionality without porting any business logic — only the platform-specific glue.

### Plugin owns

- **Platform glue:** WordPress lifecycle hooks, WooCommerce shipping-method registration, HPOS meta read/write, admin UI (metabox, settings page, bulk actions), REST proxy routes (`wp-json/shipbg/v1/*`).
- **Data extraction:** reading WC order/cart/customer/session state, projecting it onto the ShipBG API DTOs (`from_address`, `to_address`, `parcel`, `options`, `carrier_options`) without modifying or computing values.
- **Transport:** HTTP via `API\Client`, token storage + encryption in `wp_options`, response shaping for the JS layer, error → WC notice translation.
- **Idempotency-Key generation:** Stripe-convention transport concern. Lives in `API\Client` (declarative `'idempotent' => true` flag), **not** in `Services\*` callers. The Service just declares intent; the Client mints the UUID.

### Plugin does NOT own

- Carrier-specific request shape, field-name mappings, or business rules (backend `app/Modules/Carriers/Adapters/<carrier>/`).
- Rate / COD / insurance / fuel-surcharge / volumetric calculation (backend `RateService` + per-carrier mappers).
- Address geocoding, transliteration, postal-code resolution (backend `GeocodeAddressAction`, `TransliterationService`).
- Label rendering / PDF assembly / ZPL conversion (backend).
- Pickup-point sync, country nomenclature, HS-code import (backend `shipbg:sync-*` commands).
- Validation of shipment payloads (backend `ShipmentRequestData` + carrier `Options` DTOs).

### Rule of thumb

> *If the same logic would need to be ported into a Shopify or Magento plugin, it belongs in the backend.*

When a feature lands that needs new shipping behaviour: add (or extend) a backend endpoint; the plugin then just **reads → projects → POSTs**. Do not encode carrier rules, pricing formulas, or address normalization in PHP files under `woocommerce/src/`.

---

## Directory Layout

```
woocommerce/
├── shipbg-for-woocommerce.php   # Plugin entry: header, autoloader, Plugin::instance()
├── readme.txt                    # WordPress.org metadata
├── uninstall.php                 # Clean removal hook
├── composer.json                 # PSR-4 autoload + PHPCS/PHPUnit dev deps
├── package.json                  # webpack toolchain
├── phpcs.xml                     # WordPress-Extra + WordPress-Docs + PHPCompatibilityWP
├── webpack.config.js             # JS/CSS build (output → build/)
├── scripts/build-zip.sh          # Production zip builder for resubmission
├── src/                          # Plugin PHP source (PSR-4: ShipBG\WooCommerce\…)
├── assets/                       # JS/CSS sources (compiled via webpack)
├── templates/                    # PHP templates loaded via include
├── build/                        # webpack output — gitignored
├── languages/                    # .pot / .po / .mo translation files
├── tests/                        # PHPUnit (local sanity only — not enforced in CI)
└── docker/Dockerfile             # WordPress + plugin mount used by docker-compose.yml
```

See `woocommerce/src/AGENTS.md` for the per-folder layout of `src/`.

---

## Build & Release

```bash
cd woocommerce

# Dev build (sourcemaps, no minify)
npm run dev

# Production build (minified, deterministic)
npm run build

# WordPress.org submission zip (strips dev deps, vendor/, build/.cache/, .git, tests/)
bash scripts/build-zip.sh
# → woocommerce/shipbg-for-woocommerce.zip (also copied to backend/public/ for tunnel download)
```

After every PHP change run PHPCS:

```bash
composer run phpcs        # check
composer run phpcbf       # auto-fix
```

CI must report `0 errors / 0 warnings`. The standard is `WordPress-Extra + WordPress-Docs + PHPCompatibilityWP` configured in `phpcs.xml`. A few security exceptions are scoped via `phpcs:ignore` comments — keep those comments on the line immediately preceding the offending call, with a short justification.

---

## Authentication With the Backend

- `shipbg_api_url` (option): backend base URL. Defaults to `https://shipbg.com/api/v1` via `SetupWizard::PRODUCTION_API_URL`.
- `shipbg_api_token` (option): encrypted Sanctum token. Acquired through the email-OTP **Connect** flow on the settings page.
- **Token self-heal:** if the option ever contains a plaintext Sanctum token (`<id>|<hex>`), `AuthService::get_token()` re-encrypts it transparently. This handles cases where a developer wrote the option manually via `wp option update`.
- Plugin never sends raw credentials — only the bearer token.

The Connect callback uses an unguessable bearer token in the CSRF `state` parameter. **Do not** use `current_user_can()` in a REST `permission_callback` reached via a top-level GET (popup/redirect) — those navigations cannot carry `_wpnonce`. See `ConnectCallbackEndpoint::check_callback_permission()` for the reference implementation.

---

## Backend Wire Contract — Hard Cut, No Legacy Translators

The new Laravel API has a clean shape. **The plugin consumes the new shape directly.** Field-name translation layers in `RateService` have been removed. If the backend ships a different field name, fix it on the **wire** (rename on both sides) — do not reintroduce a translator.

Examples of fields that flow through unchanged:

| Field | Source | Notes |
|---|---|---|
| `options.customer_coordinates.{latitude,longitude}` | `/checkout/options` response | NOT `customer_latitude`/`customer_longitude`. JS reads the nested object. |
| `pickup_options[].coordinates.{latitude,longitude}` | same | NOT flat top-level lat/lng. |
| `price.amount` / `price.currency` | `/checkout/options`, `/rates:quote` | Backend returns `{amount, currency}`. Plugin reads `option.price.amount` directly. |
| `currency` (request body) | sent by plugin in `/checkout/options` and `/rates:quote` | Used to be `display_currency`. Hard-renamed. |
| `pickup_id` (saved on order session) | format `carrier:service:type:pointid` | Validated by `strpos(':')`, not `_`. |

---

## REST Endpoints (the WP→backend proxy)

The plugin registers `wp-json/shipbg/v1/*` endpoints that proxy or shape requests for the frontend:

- `POST /shipbg/v1/checkout/options` → proxies to backend `/api/v1/checkout/options`
- `POST /shipbg/v1/rates:quote` → proxies to backend
- `GET /shipbg/v1/pickup-points?lat&lng&radius_km` (spatial) / `?query=…` (text)
- `POST /shipbg/v1/geocode` → wraps backend `/api/v1/geocode` and returns a Photon-style FeatureCollection so the existing JS map can read `features[]`
- `POST /shipbg/v1/cancel/{shipmentId}` → cancels a shipment
- `GET /shipbg/v1/label/{shipmentId}` → fetches the label binary
- `GET /shipbg/v1/connect/callback` → OAuth-like Connect callback

The list above is illustrative — see `src/API/Endpoints/` for the full set (Health, Return, OrderShipments, OrderAddress, AddressNormalize, ShippingZone, Provision, Wizard, CheckoutFields, Tracking, TrackingRefresh, ConnectStart, Disconnect, …). Definitions live under `src/API/Endpoints/*` (namespace `ShipBG\WooCommerce\API\Endpoints`). Schemas are documented in the backend's OpenAPI snapshot (`backend/docs/api/openapi.snapshot.json`) and the live `/docs/api.json` endpoint.

---

## Order Meta Keys (HPOS compatible)

| Key | Purpose |
|---|---|
| `_shipbg_shipment_id` | ShipBG shipment UUID |
| `_shipbg_tracking_number` / `_shipbg_tracking_code` | Carrier tracking code |
| `_shipbg_carrier` | Carrier slug (`speedy`, `econt`, …) |
| `_shipbg_service_type` / `_shipbg_delivery_type` | `door_to_door` / `door_to_office` / `door_to_locker` |
| `_shipbg_carrier_account_id` | Which courier_account was used |
| `_shipbg_label_url` | Generated label PDF/ZPL URL |
| `_shipbg_pickup_point_id` | Selected office/locker (when applicable) |

**Use `$order->get_meta('_shipbg_xxx')` / `$order->update_meta_data()`** — never touch `postmeta` directly. The plugin must stay HPOS-compatible.

---

## Conventions

- **PSR-4** under `ShipBG\WooCommerce\…` namespace, mapped via `composer.json`.
- **PHPCS strict:** WordPress-Extra + WordPress-Docs + PHPCompatibilityWP. `composer run phpcs` must report 0 issues.
- **Text domain:** `shipbg-for-woocommerce` (every i18n call must use this exact string).
- **Output escaping:** every echo passes through `esc_html` / `esc_attr` / `wp_kses_post`. Binary label payloads from `LabelService::download` are the documented exception (commented with `phpcs:ignore`).
- **Inline JS:** only via `wp_add_inline_script('handle', …)`. No raw `<script>` tags. No `onclick=` / `onload=` handlers in HTML.
- **Inline CSS:** prefer enqueued stylesheets in `assets/css/`. Inline `style=""` attributes are a polish item — acceptable for admin micro-tweaks but not for new code.
- **No backwards compatibility shims.** The plugin is versioned alongside the backend; field renames happen on both sides together.

---

## Anti-Patterns (CRITICAL — do not ship these)

- **NEVER put backend business logic in the plugin.** See "Architectural Role — Thin Platform Adapter". Carrier-specific shaping, rate computation, address normalization, idempotency-key generation policy — all belong in their proper home (backend or `API\Client`). The plugin is platform glue + data extraction + transport. Nothing more.
- **NEVER make guesses or invent fallbacks.** If a value is missing, surface the error. Hardcoded `?? 'default'` and `! empty($x) ? $x : 'fallback'` are code smells — every one must be justified.
- **NEVER add a translator layer to bridge old/new API shapes.** The contract is the contract. Rename fields once.
- **NEVER** call `current_user_can()` in a REST `permission_callback` for a flow that arrives via top-level GET. See `ConnectCallbackEndpoint`.
- **NEVER** trigger WordPress fatal errors on a fresh install. The plugin must boot cleanly with no API URL configured — e.g. `Plugin::get_api_url()` returns the default rather than throwing.
- **NEVER** commit secrets to `readme.txt`, screenshots, or fixtures.

---

## WP_DEBUG Cleanliness (WordPress.org review gate)

WP_DEBUG is enabled in dev (`docker-compose.yml` sets `WORDPRESS_DEBUG=true`). The plugin must produce **zero notices / warnings / errors** in `wp-content/debug.log` on:

1. Fresh activation (no settings configured).
2. Activation + cart/checkout pages with no chosen shipping method.
3. Settings → Connect flow.
4. Order admin page.

Periodically re-verify with:

```bash
docker exec shipbg-wordpress-1 wp eval 'do_action("plugins_loaded"); do_action("init"); do_action("wp_loaded");' --allow-root
docker exec shipbg-wordpress-1 tail -50 /var/www/html/wp-content/debug.log
```

---

## Skills

- `wordpress-plugin-core` — when adding hooks, REST endpoints, settings API, or fixing security findings.
- `woocommerce-backend-dev` — when touching shipping methods, order lifecycle, HPOS-sensitive code.
- `woocommerce` — REST API patterns (products, orders, customers, webhooks).
- `playwright-best-practices` — when writing checkout E2E tests in `qa-playwright/`.

---

## Where to Look

| Task | Start here |
|---|---|
| Add/change a checkout flow | `src/Shipping/ClassicCheckoutHandler.php` + `assets/js/checkout/classic-checkout.js` (classic) and `assets/js/blocks/checkout-block.js` (blocks) |
| Add a REST endpoint | `src/API/Endpoints/<Name>Endpoint.php`; register in `src/Core/Plugin.php` |
| Modify the order admin metabox | `src/Admin/OrderMetaBox.php` + `assets/js/admin/order-metabox.js` |
| Settings UI | `src/Admin/CarrierSettings.php`, `src/Admin/Settings.php`; templates under `templates/admin/` |
| Webhook handling | `src/Webhooks/` (signature verification + event processor) |
| Map modal / pickup picker | `assets/js/checkout/classic-checkout.js` (`MapModal` class) |
| Build a release zip | `scripts/build-zip.sh` → `shipbg-for-woocommerce.zip` |
