=== ZipTax Sales Tax ===
Contributors: ziptax
Tags: tax, sales tax, tax calculation, woocommerce tax, ziptax
Requires at least: 6.0
Tested up to: 6.9
Stable tag: 3.3.13
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 9.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automated, real-time sales tax calculation for WooCommerce powered by the Zip Tax API.

== Description ==

[Zip Tax](https://zip.tax) provides automated, real-time sales tax calculation for WooCommerce stores. Install the plugin, enter your API key, and tax rates are determined automatically for every order based on your customer's precise location.

Powered by the **Zip Tax API v60**, the plugin uses address-level geocoding to deliver the most accurate tax rates for every US and Canadian jurisdiction. Rates are updated in real time — no more manual tax tables.

= Features =

* **Address-level geocoding** — full street address lookup for the most accurate rates possible.
* **US and Canada** — supports all US states, counties, cities, and special taxing districts, plus Canadian GST / PST / HST by province.
* **Product taxability codes (TIC)** — assign a Taxability Information Code to individual products and variations for product-specific tax rules (e.g. clothing, food, digital goods).
* **Shipping taxability** — automatically determines whether shipping is taxable based on the destination jurisdiction, or lets you override.
* **Session caching** — minimises API calls by caching rates for the same address within a session.
* **WooCommerce HPOS compatible** — fully compatible with High-Performance Order Storage.
* **Debug logging** — optional debug logs viewable in WooCommerce > Status > Logs.

== Installation ==

1. Upload the `ziptax-sales-tax` folder to `wp-content/plugins/`, or install directly from the WordPress plugin directory.
2. Activate the plugin through the **Plugins** menu.
3. Go to **WooCommerce > Settings > Integration > Zip Tax** and enter your API key.
4. That's it — tax rates are now calculated automatically at checkout.

To obtain an API key, visit [https://zip.tax](https://zip.tax).

== Frequently Asked Questions ==

= Where do I get an API key? =

Visit [https://zip.tax](https://zip.tax) to create an account and obtain your API key.

= What API version does this plugin use? =

Version 3.0 uses the Zip Tax API v60, which provides address-level geocoded tax lookups, product taxability codes, and Canadian tax support.

= Does this plugin support Canadian taxes? =

Yes. When a customer's shipping address is in Canada, the plugin automatically requests Canadian tax rates (GST, PST, HST) from the API. Your API key must have Canadian rate access enabled.

= What are Taxability Information Codes (TIC)? =

TIC codes allow you to specify the type of product being sold so that product-specific tax rules can be applied. For example, clothing may be taxed differently than electronics in some jurisdictions. You can assign a TIC code on each product's edit screen under the General tab.

= Is this plugin compatible with WooCommerce HPOS? =

Yes. The plugin declares full compatibility with WooCommerce High-Performance Order Storage.

== Screenshots ==

== Changelog ==

= 3.3.13 =
* Fix: Orders recalculated outside the cart (the admin "Recalculate" button, orders created through the REST API, and orders recalculated by other plugins) now get the Zip Tax rate. Previously these recalculations got no Zip Tax rate, only merchant-defined rates (often 0%). The rate is looked up for the order's shipping address, the same address the cart uses (the billing address when the order has no shipping address). For these recalculations, orders WooCommerce taxes at the store base address (base setting or local pickup) are left unchanged. Merchant Reduced rate / Zero rate / custom-class rows keep the same precedence as in the cart, shipping taxability follows the plugin setting, and products with a TIC code get their product-specific rate.
* Fix: Block checkout orders already got the cart's Zip Tax rate; TIC product rates now carry through to the order as well (except local pickup orders).
* Fix: With "Round tax at subtotal level" on, the cart now shows the same TIC-adjusted tax and total as the order (except local pickup orders), including when prices are entered inclusive of tax, and classic checkout orders with TIC products now store the cart tax at the TIC rate instead of the general rate. Previously the cart could be off by a few cents when it contained products with TIC codes, and the gap grew with the number of TIC products.
* Change: When the admin "Recalculate" button is used on an order whose address is incomplete or not saved yet, the plugin skips the Zip Tax rate, logs a warning, and adds a private order note asking to save the order address and click Recalculate.
* Fix: Plugin-managed tax rate rows now store a ZIP+4 postcode returned by the API as `92618-1234` instead of `926181234`, and a 5-digit postcode as `92618`. Existing rows stored in the old 9-digit format are no longer reused and are removed by the daily cleanup once no order references them.
* Fix: Coupons applied, removed or recalculated on orders (in the admin, through the REST API or by other plugins) now remove tax at the Zip Tax rate, or the TIC rate for products with a TIC code, when prices are entered inclusive of tax. On all stores, the coupon line's discount tax is now recorded at the Zip Tax rate. WooCommerce works out a coupon's tax before it recalculates the order's taxes, so both used the cart's rate or merchant-defined rates (often 0%) instead.
* Fix: With High-Performance Order Storage on, the daily cleanup (and plugin deactivation) no longer removes plugin-managed tax rate rows that an order still references but WooCommerce Analytics hasn't synced yet, such as pending, draft, or admin-created orders.

= 3.3.12 =
* Fix: Merchant override rows stored with WooCommerce's postcode range syntax (e.g. `90210...90220`) now match the customer's location. Previously only exact and wildcard postcode entries matched during the override lookup.
* Fix: The customer-facing "Sales Tax" label rewrite now applies only to the merchant row used as the current request's location-based override. Products genuinely assigned to a Reduced rate / Zero rate / custom tax class keep the merchant's configured label (e.g. "GST").

= 3.3.11 =
* Maintenance release. Version bump only; no functional changes since 3.3.10.

= 3.3.10 =
* Change: The customer-facing tax label now reads "Sales Tax" for both the plugin's API rate and any merchant Reduced rate / Zero rate / custom-class row applied as a location-based override. Admin screens (Tax settings, tax reports, order edit) keep the merchant's chosen rate name so the configuration UI is unchanged.

= 3.3.9 =
* Fix: Reduced rate and Zero rate rows now correctly override the API rate on the standard tax line when their Country/State/Postcode/City matches the customer's address — even when the cart product is in the Standard tax class. Previously these merchant rows only applied to products explicitly assigned to their class, because `WC_Tax::find_rates(tax_class='standard')` does not return rows whose `tax_rate_class` is non-empty.
* Improvement: Plugin now performs a dedicated lookup for non-standard merchant rows during `prefetch_rate()` and stores the match for the request. Match granularity is identical to `WC_Tax::find_rates()`: country and state with `''` wildcards, postcode via `wc_get_wildcard_postcodes()` (so stored entries like `9021*`, `902**`, ranges like `90210...90220` all work), and city against `wc_tax_rate_locations`.

= 3.3.8 =
* Confirmed: Reduced rate and Zero rate rows match the customer's location at the same four levels Standard rates use — Country, State, Postcode (with WooCommerce's full wildcard and range support, e.g. `9021*`, `902**`, `90210...90220`), and City. Matching is delegated to `WC_Tax::find_rates()` so coverage is identical across every tax class.
* Improvement: Debug log now records, for every non-standard-class lookup, whether a merchant rate matched and at which Country/State/Postcode/City — visible under WooCommerce > Status > Logs when **Debug logging** is enabled in the Zip Tax integration settings.

= 3.3.7 =
* Change: Tax-rate precedence is now per-class instead of a broad backoff:
    - **Standard rates**: the API rate always wins. The plugin upserts the API value into a Standard rates row keyed by Country + State + Postcode + City; merchant-added Standard rate rows are not used at runtime.
    - **Reduced rate rates**: when a merchant Reduced rate row matches the customer's Country/State/Postcode/City, that row's rate is used. When no Reduced rate row matches, the API rate is used as the fallback.
    - **Zero rate rates / custom classes**: same pattern as Reduced rate — merchant row when matched, API rate when not.
* Fix: Reduced rate rates now consistently override the API rate the same way Zero rate rates do.

= 3.3.6 =
* Fix: Sales Tax line is restored on cart and checkout. The 3.3.5 change that invalidated WooCommerce's "taxes" cache on every rate-row update broke rate-id continuity inside `calculate_totals()` and caused the tax line to disappear. Reverted that change; the freshness it was protecting against is already handled because `inject_tax_rate()` overrides the rate value with the latest API result regardless of WC's cached rate value.

= 3.3.5 =
* Fix: Cart and checkout pages built with the WooCommerce Cart and Checkout blocks now also trigger a forced tax recalculation on page load, not just pages set as the WC cart/checkout page in the WooCommerce page settings.
* Fix: Forced recalculation is also hooked on `template_redirect` (in addition to `wp`), so it runs reliably under themes whose template loading skips one or the other.
* Fix: WooCommerce's `taxes` cache group is now invalidated whenever the plugin's existing rate row is updated with a new API value — previously it was only invalidated on row insert, so changes to an existing row's rate were not picked up by `WC_Tax::find_rates()` until the cache expired.

= 3.3.4 =
* Change: The cart and checkout tax line for plugin-managed rates now reads "Sales Tax" instead of the internal "ZipTax Sales Tax" marker. The DB row name is unchanged so the precedence logic that distinguishes plugin rows from merchant rows still works.

= 3.3.3 =
* Fix: Sales tax is now recalculated on every cart and checkout page load, not just when the cart contents change. WooCommerce was serving session-cached totals on plain page revisits without firing the tax pipeline, which left the tax line stale.
* Fix: Sales tax is recalculated immediately after the customer saves a new shipping or billing address from the My Account > Addresses form.
* Confirmed: Reduced rate rates configured under WooCommerce > Settings > Tax > Reduced rate rates take precedence over the Zip Tax rate for matching locations, matching the existing behavior for Zero rate rates and Standard rates.

= 3.3.2 =
* Change: The plugin's Standard Rate row is now refreshed on every API lookup so its stored rate stays in sync with the latest API result. The row is still ignored at runtime whenever the merchant has configured their own rate for the location, so this never overrides merchant settings — it just keeps the fallback row current.
* Fix: Zero rate rates (and Reduced rate / custom-class rates) now correctly suppress the Zip Tax rate for any location they cover. Any merchant-configured rate row that matches the customer's country/state/postcode/city causes Zip Tax to back off, regardless of the cart product's tax class.
* Fix: Plugin-managed rate rows are now unique by Country + State + Postcode + City. Previously two concurrent carts in different ZIPs of the same city could overwrite each other's rate row.
* Improvement: Postcode is now stored in `wc_tax_rate_locations` alongside city for plugin-created rate rows.

= 3.3.1 =
* Fix: Stale Zip Tax rate rows persisted in `wc_tax_rates` (kept for order reporting) could be matched by WooCommerce on their own and apply an outdated rate — for example, taxing a location covered by a Zero Rate Rates entry. Zip Tax-managed rows are now always stripped from WooCommerce's matched rates and only apply when the plugin actively injects a freshly calculated rate.
* Improvement: API lookups now request `addressDetailExtended`, so the geocoded city, county, state, and postal code returned by the API are used to key rate rows to the exact jurisdiction matched. Previously the extended address block was never returned, and rate rows could be created without state or city location data, causing them to match unrelated locations.

= 3.3.0 =
* Fix: Merchant-configured tax rates now take precedence over Zip Tax. Standard Rates, Reduced Rate Rates, Zero Rate Rates, and any other rates configured under WooCommerce > Settings > Tax are no longer overwritten by the API rate.
* Change: The plugin no longer modifies WooCommerce tax options (Enable taxes, Calculate tax based on, Display, Rounding, etc.). Merchants fully own those settings.
* Change: A `wc_tax_rates` row for the Zip Tax rate is only created when no merchant rate covers the customer's location, instead of on every calculation.
* Change: TIC product adjustments are no longer applied to items in non-standard tax classes (Zero Rate, Reduced Rate, custom classes), or to items whose tax was calculated against a merchant-defined rate.

= 3.2.1 =
* Fix: Tax now recalculates correctly when the shipping address is edited or the "Ship to a different address" checkbox is toggled during checkout.

= 3.2.0 =
* Improvement: API lookups always use the full `address` parameter — postal code, city, and state are never sent as separate parameters, ensuring address-level geocoding is used in every case.
* Improvement: Address string is now comma-formatted (e.g. "200 Spectrum Center Drive, Irvine, CA 92618") for consistent geocoding.
* Improvement: Tax is always calculated against the shipping address. The "Calculate tax based on" setting (billing vs. shipping) has been removed.
* Improvement: Tax is only calculated once the complete shipping address is entered (street, city, state, and postcode are all required). Partial addresses no longer trigger API calls.

= 3.1.1 =
* Fix: Added missing translators comment for WordPress i18n compliance.
* Fix: Corrected PHPCS annotations for nonce verification and direct database queries.
* Fix: Reduced readme tags to comply with WordPress Plugin Directory limit.

= 3.0.1 =
* Fix: TIC-exempt products (0% rate) now correctly exempt instead of taxed at the general rate.
* Fix: WooCommerce tax reports now show accurate per-jurisdiction breakdowns.
* Fix: Cleanup queries use correct column names and support HPOS stores.
* Fix: Respect WooCommerce tax classes (Zero Rate, Reduced Rate) for non-TIC products.
* Fix: Improved exception safety and cache consistency for TIC lookups.

= 3.0.0 =
* Complete rewrite using Zip Tax API v60.
* Address-level geocoding for precise tax rates.
* US and Canada support.
* Product taxability codes (TIC) with per-product and per-variation fields.
* Shipping taxability determined by API or manual override.
* WooCommerce HPOS compatibility.
* WooCommerce logger integration (replaces custom log file).
* Session and transient caching for rate lookups.
* Requires PHP 7.4+, WordPress 6.0+, WooCommerce 8.0+.

= 2.0.0 =
* Internal development version.

= 1.0.0 (2016-03-01) =
* Initial release.

== Upgrade Notice ==

= 3.3.13 =
Bug fixes: orders recalculated outside the cart (admin "Recalculate", REST or plugin-recalculated orders) now get the Zip Tax rate for the order's shipping address instead of only merchant-defined rates, TIC product rates now carry through to block checkout orders (except local pickup orders), the cart shows the same TIC-adjusted tax as the order with "Round tax at subtotal level" on (except local pickup orders), and ZIP+4 postcodes on plugin-managed rate rows are stored as `92618-1234`. Admin recalculations on an order with an incomplete or unsaved address add a private order note instead of silently skipping the Zip Tax rate.

= 3.3.12 =
Bug fixes: postcode ranges (e.g. 90210...90220) now match in the merchant override lookup, and the "Sales Tax" label rewrite is scoped to override rows only — products in a Reduced/Zero/custom tax class keep the merchant's configured label.

= 3.3.11 =
Maintenance release with no functional changes.

= 3.3.10 =
Cart, checkout, order, and email tax lines now read "Sales Tax" regardless of whether the rate came from the API or from a merchant Reduced/Zero/custom rate row used as an override. Admin screens still show the merchant's chosen rate names.

= 3.3.9 =
Reduced rate and Zero rate rows now override the API rate for matching locations even when the cart product is in the Standard tax class. A Zero rate row for US/TX zero-rates the standard tax line in TX; a Reduced rate row for US/CA/92694 applies that rate to the standard tax line at that ZIP.

= 3.3.8 =
Reduced rate and Zero rate now confirmed to match at the same four levels Standard rate uses: Country, State, Postcode (with wildcard/range support), and City. Adds debug logging that records each non-standard-class match decision.

= 3.3.7 =
Tax-rate precedence is now per-class. Standard rates always come from the API. Reduced rate and Zero rate rows configured under Tax settings override the API for products in those classes when they match the customer's location, and fall back to the API when they do not.

= 3.3.6 =
Restores the Sales Tax line on cart and checkout — fixes a 3.3.5 regression where invalidating WooCommerce's "taxes" cache mid-calculation caused the tax line to disappear.

= 3.3.5 =
Tax recalculation reliability: block-based cart and checkout pages now refresh on load, the recalc trigger is hooked at both `wp` and `template_redirect`, and updates to an existing plugin rate row now invalidate WooCommerce's tax cache.

= 3.3.4 =
The cart tax label for plugin-managed rates now displays "Sales Tax" instead of the internal "ZipTax Sales Tax" marker.

= 3.3.3 =
Tax recalculation fixes: tax now refreshes on every cart and checkout page load, and immediately after the customer saves a new address. Reduced rate rates are confirmed to take precedence the same way Zero rate rates and Standard rates do.

= 3.3.2 =
The plugin's Standard Rate row is now refreshed on every API lookup, keeping its stored rate in sync with the latest API result. Zero rate / Reduced rate / custom-class rates now suppress Zip Tax for any location they cover, and plugin-managed rate rows are unique by Country + State + Postcode + City to prevent concurrent-cart collisions.

= 3.3.1 =
Bug fix: stale Zip Tax rate rows can no longer apply on their own, which could show sales tax for locations covered by merchant-configured Zero Rate Rates.

= 3.3.0 =
Merchant-configured WooCommerce tax rates (Standard, Reduced, Zero, etc.) now take precedence over Zip Tax. The plugin no longer modifies WooCommerce tax options or overwrites manually configured rate tables.

= 3.2.1 =
Bug fix: tax now recalculates correctly when the shipping address is changed during checkout.

= 3.2.0 =
Geocoding accuracy improvements: API now always uses full address lookup. Tax is calculated from the shipping address only and requires a complete address before displaying. The "Calculate tax based on" setting has been removed.

= 3.0.1 =
Bug fixes for TIC-exempt products, tax reporting accuracy, WooCommerce tax class support, and HPOS cleanup compatibility.

= 3.0.0 =
Major upgrade: now uses Zip Tax API v60 with address geocoding, Canada support, and product taxability codes. Requires PHP 7.4+, WordPress 6.0+, WooCommerce 8.0+.

== How It Works ==

The Zip Tax plugin sends your customer's full shipping address to the Zip Tax API at checkout. The API geocodes the address and returns the exact combined sales tax rate for that location, broken down by jurisdiction (state, county, city, district). The rate is applied to the cart total and displayed as a single "Sales Tax" line item.

If a product has a Taxability Information Code (TIC) assigned, the API applies product-specific tax rules for that jurisdiction — for example, reduced rates or exemptions on clothing, food, or digital goods.

For Canadian addresses, the plugin requests GST, PST, and HST rates by province.

Shipping charges are taxed according to the API's jurisdiction-level freight taxability rules, or you can override this in the plugin settings.
