=== ShipBG for WooCommerce ===
Contributors: sksoft
Tags: shipping, woocommerce, speedy, econt, pigeon
Requires at least: 5.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.10.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WooCommerce shipping for Bulgaria: live rates, pickup map, labels and tracking for Speedy, Econt, Pigeon, BoxNow, Sameday, PostOne and Direx.

== Description ==

ShipBG connects your WooCommerce store to the Bulgarian courier accounts you already use.

You connect your own carrier accounts, and the plugin brings live delivery prices, pickup-point selection, waybill creation, label printing and tracking into WooCommerce.

Supported carriers:

* Speedy
* Econt
* Pigeon
* BoxNow
* Sameday
* PostOne
* Direx

**Main features:**

* **Live rates in checkout** — show delivery prices from your connected carriers for address, office or locker delivery.
* **Pickup-point map and search** — customers choose offices and lockers directly in checkout, with typo-tolerant search.
* **No extra checkout clutter** — ShipBG works with the normal WooCommerce address flow and suggests nearby pickup points when possible.
* **Waybills from the order screen** — create shipments without copying order data into carrier portals.
* **PDF and ZPL labels** — print one label or generate labels in bulk for many orders.
* **COD support** — send cash-on-delivery details to supported carriers while payouts stay under your own carrier contract.
* **Tracking updates** — sync shipment statuses back to WooCommerce and show customers a tracking timeline.
* **Returns and cancellation** — start returns or cancel shipments from WooCommerce where the carrier supports it.
* **Flexible delivery pricing** — set free-shipping thresholds, fixed prices or merchant subsidies by carrier, delivery type, order value or weight.
* **Checkout resilience** — optional merchant-configured fallback rates can keep checkout available during temporary API or carrier outages.
* **Classic and Blocks checkout** — supports both WooCommerce checkout experiences.
* **HPOS compatible** — uses WooCommerce order APIs, not direct postmeta writes.

**Requirements:**

* WordPress 5.0 or higher
* WooCommerce 8.0 or higher
* PHP 7.4 or higher
* A ShipBG account
* Your own account or contract with each carrier you want to enable

**External Service Usage:**

This plugin relies on the following external services:

1. ShipBG API (https://shipbg.com/api/v1) — Required. This is the core backend the plugin is an integration for.

What it's used for: real-time shipping rate calculation, shipment creation, label generation, shipment tracking, pickup-point search, address autocomplete/geocoding, returns, cancellation and account connection.

What data is sent, and when:
* Order details, customer shipping address (name, street, city, postcode, country, phone, email), and parcel dimensions/weight are sent whenever the merchant calculates rates at checkout or creates a shipment from the admin order screen.
* Free-text address queries are sent when a customer uses the pickup-point map or address autocomplete at checkout.
* Shipment IDs are sent when the merchant refreshes tracking status, downloads a label, cancels a shipment or starts a return.
* A store-identifying OAuth token is sent with every request (configured once during setup).

Terms of Service: https://shipbg.com/terms-and-conditions
Privacy Policy: https://shipbg.com/privacy-policy

A ShipBG account is required for the plugin to function.

2. OpenStreetMap tile server (https://{s}.tile.openstreetmap.org/) — Browser-side only.

What it's used for: Rendering the pickup-point selection map on the classic WooCommerce checkout page (via Leaflet).

What data is sent, and when: Only the customer's browser requests map tiles. Each request contains the tile coordinates (z/x/y) the map needs to render the visible area. No personal data, order data, or plugin-specific data is sent.

Terms of Service: https://operations.osmfoundation.org/policies/tiles/
Privacy Policy: https://wiki.osmfoundation.org/wiki/Privacy_Policy

== Installation ==

1. Upload the `shipbg-for-woocommerce` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Open the ShipBG setup wizard and connect your store to your ShipBG account.
4. Add the carrier accounts you want to use.
5. ShipBG adds its shipping method to your WooCommerce shipping zones on the first connection. Check the zones if you changed them later.

Step-by-step setup instructions, also written for AI assistants: https://shipbg.com/agents.md

== Frequently Asked Questions ==

= Do I need a ShipBG account? =

Yes. The plugin connects WooCommerce to the ShipBG API, so an active ShipBG account is required.

= Do I need my own carrier contracts? =

Yes. ShipBG connects your existing carrier accounts. You keep your own Speedy, Econt, Pigeon, BoxNow, Sameday, PostOne or Direx account/contract, and the carrier invoices or pays you directly under that relationship.

= Which carriers are supported? =

ShipBG currently supports Speedy, Econt, Pigeon, BoxNow, Sameday, PostOne and Direx. The exact carriers available in checkout depend on which accounts you connect and enable.

= Does this plugin support WooCommerce Blocks checkout? =

Yes. ShipBG supports both classic checkout and WooCommerce Blocks checkout.

= Does ShipBG handle COD payouts? =

No. COD is sent to the supported carrier as part of the shipment request. The carrier pays you directly according to your own carrier contract.

= Can my AI assistant set up ShipBG for me? =

Yes. Point it to https://shipbg.com/agents.md. It explains how to connect the store, where each carrier's credentials come from, every carrier setting, pricing rules and the order screen. Type passwords and API keys into the ShipBG screens yourself; never paste them into a chat.

= What happens if a carrier or API is temporarily unavailable? =

The plugin can show an optional fallback delivery rate configured by the merchant, so customers can still complete checkout. Fallback rates are clearly separate from live carrier quotes.

== Screenshots ==

1. Live address-delivery rates in WooCommerce Blocks checkout.
2. Smart office and locker selection directly in checkout.
3. Carrier routing by delivery type.
4. Shipment creation from the WooCommerce order screen.
5. Tracking status and events after a shipment is created.
6. Pricing rules and ready-made templates.

== Changelog ==

= 1.10.7 =
* Pricing rules screen in Bulgarian for Bulgarian users, with one line per condition and a plain sentence per rule.

= 1.10.6 =
* New hooks let themes add a pickup point line inside each rate, rebuild rate labels and restyle the finder.
* The order box can show the cash on delivery amount the carrier will collect, once ShipBG enables it.
* The Blocks checkout map falls back to city or on-screen points, has "My location" and no longer opens the classic map.
* A chosen pickup point stays unless the new address rules it out; names and addresses show as plain text, in emails too.

= 1.10.5 =
* Offices and lockers of one carrier are separate pickup options; an order must use the quoted point.
* Bundle containers that are not shipped no longer add weight, size or customs goods to the parcel.
* The shipping step keeps its height while delivery prices reload, so clicks below it are not lost.
* ShipBG bulk actions are offered on the legacy orders list.

= 1.10.4 =
* Pricing rules compare the order total the customer sees: with VAT when the cart shows prices with VAT.
* Choosing an office or locker at checkout no longer shows a notice about missing city and street fields.

= 1.10.3 =
* Orders with another shipping method can move to ShipBG in the order box, keeping their status, once ShipBG enables it.
* Checkout accepts only the delivery options it offered; bulk label print and cancel accept only ShipBG shipment IDs.
* The connection check no longer contacts addresses sent with the request.

= 1.10.2 =
* Stops charging VAT twice on shipping; a cheaper rate's refund or credit keeps the paid total and includes its VAT.
* Checkout keeps the right office, locker and price; orders with another shipping method get no ShipBG courier.
* Shipments use the shipping phone, keep free shipping, size parcels like checkout, clear the service on courier change.
* Fixes block checkout on PHP 7.4 and refunds with Bulgarisation. Removes Request pickup and shipbg_after_pickup_button.

= 1.10.1 =
* Fixes the block checkout on WooCommerce 11 jumping back from pickup point or locker to address delivery.

= 1.10.0 =
* New setup wizard connects carriers step by step. The Carriers page reuses it; the connection card moved to General.
* Creates shipments for many orders at once in the background, replacing the old bulk Create Shipments action.
* Per-carrier fallback prices when live rates fail. Shipping lines name the carrier; amounts accept a decimal comma.
* Removes the pickup-countries setting and the carrier-account hooks and credential-fields filter.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
