=== NordicSearch ===
Contributors: fluen
Tags: woocommerce, search, product search, polylang, multilingual
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 9.0
WC tested up to: 11.3
Stable tag: 1.3.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Product search for Danish, German, Swedish, Dutch, French, Norwegian, Spanish and Italian WooCommerce stores, with language search for Polylang.

== Description ==

NordicSearch replaces the default WooCommerce product search with a search engine that is built for Danish and German. It finds "sofabord" when a customer types "bord sofa", finds products despite typos, and handles the long compound words that are typical for both languages.

**What you get**

* Ranking tuned for Danish (da) and German (de, including AT, CH and formal variants). Swedish (sv), Dutch (nl, including nl_BE), French (fr, including fr_BE and fr_CH), Norwegian (nb, also nn_NO and no), Spanish (es, including es_MX and es_AR) and Italian (it) are also supported. Other store languages are not touched: WooCommerce keeps its normal search and the admin page tells you so.
* Autocomplete (REST based, keyboard and screen reader friendly), a block, the shortcode `[nordicsearch]` and the PHP function `nordicsearch_form()`. Replacing the theme search field is optional and off by default.
* The product results page keeps your theme layout: NordicSearch only changes which products are shown and in which order.
* Index status (indexed products, last update, language pack, pending changes, errors), "Rebuild now", "Rebuild from start" and "Copy support info" under WooCommerce > NordicSearch. An interrupted rebuild resumes where it stopped.
* A search check that runs the same searches in your current search (FiboSearch, Advanced Woo Search or WooCommerce) and in NordicSearch, side by side, without any change for your visitors. Searches that look like personal data are skipped.
* A guarded switch from FiboSearch: preview, whitelisted settings import, a self-test of the front page and a one-click switch back. FiboSearch is deactivated, never deleted, and its data is never changed.
* Category and brand suggestions above the products, an Elementor widget and support for the header search of Astra, Hello Elementor and Storefront.
* No account, no licence key, no quotas, no external requests, no tracking and no "powered by" link. The whole engine is free.

**Multilingual stores (Polylang)**

* Language-specific product search with Polylang. Tested with Polylang Free. Polylang Pro and Polylang for WooCommerce have not yet been verified. WPML integration is planned.
* Each language supported by NordicSearch (Danish, German, Swedish, Dutch, French, Norwegian, Spanish and Italian) gets its own search index, built with that language's rules. A search in one language only returns products in that language. Products without a translation are found only in their own language.
* Languages without a NordicSearch language pack use language-specific WooCommerce search: WooCommerce's search, limited to products in that language.
* Stores without Polylang, or where products are not translatable in Polylang, work as before.

**How it works**

* The index lives in your own database (InnoDB tables with your table prefix). A new index is built in the background with Action Scheduler (bundled with WooCommerce) in short batches and then switched on atomically. The previous index normally keeps serving visitors until the new one is complete (not during a recovery after an interruption).
* Price, stock and image changes, and edits that only use words already in your catalog, update just the affected product. Only a new product word triggers a full rebuild, which is delayed (10 minutes debounce, at most 60 minutes, at least 60 minutes between automatic rebuilds) and limited to a CPU budget per hour.
* If the index is missing, still being built for the first time, or the store language is not one of the supported languages, WooCommerce's own search is used.
* Visibility, status, catalog visibility, price and stock are checked again when results are displayed.
* No product limit: NordicSearch has no cap on the number of products or languages and no locked features. Very large catalogs take longer to index, because the index is built in the background in short batches and uses your own database and server capacity.
* Password protected products are never indexed. Products hidden by WooCommerce (catalog visibility, "hide out of stock items", membership plugins) are not shown.
* Public search is rate limited per visitor (default 600 autocomplete requests and 120 result pages per minute; filter `nordicsearch_rate_limit`). Behind a CDN or proxy, tell the plugin which header carries the visitor address with the filter `nordicsearch_trusted_proxy_headers` (off by default).
* Price filters in the search text ("under 500 kr") use the indexed prices. If your store hides prices from visitors, visitors can still narrow a price down by trial and error; do not use the plugin if prices are confidential.

**Search quality**

The ranking was tuned on real Danish and German store catalogs and then evaluated on separate held-out stores that were not used for tuning, with relevance judged per query. Results depend on your catalog and on what your customers search for, so use "Test your search" to compare with the default search on your own products.

== Installation ==

1. Install and activate WooCommerce, then NordicSearch.
2. Open WooCommerce > NordicSearch. The first index is built in the background; the status changes to "Up to date" when it is ready.
3. Add the NordicSearch block, the `[nordicsearch]` shortcode or `<?php nordicsearch_form(); ?>` where you want a search field, or enable "Replace the theme search field" in the settings.
4. Use "Test your search" to compare the results with WooCommerce's default search.

To go back at any time, deactivate the plugin: the default WooCommerce search is restored immediately. Deleting the plugin removes its tables, options and scheduled jobs.

== Frequently Asked Questions ==

= Which languages are supported? =

Danish, German, Swedish, Dutch, French, Norwegian (bokmål), Spanish and Italian. The language follows the store language and can be changed in the settings. For any other language WooCommerce's default search stays in charge. With Polylang this applies to each supported language of the store separately: a language without a NordicSearch language pack is served by WooCommerce's search, limited to products in that language.

= Which multilingual plugins are supported? =

Polylang. Tested with Polylang Free. Polylang Pro and Polylang for WooCommerce have not yet been verified: the same safety rules apply, but there is no special handling for them and the admin page marks the combination as unverified. WPML integration is planned. Until then a store with WPML behaves as in version 1.2, with one index.

= What happens if something goes wrong in a language? =

If the index of a language is unavailable, NordicSearch falls back to WooCommerce search restricted to that language, when the language can be determined. Other language indexes can continue serving searches. If the language plugin does not answer or cannot reliably establish the language of a search, NordicSearch does not show results from another language, and the search may return no results until the language plugin answers again. After an extended interruption, affected indexes may need to be rebuilt.

= Is there a product limit? =

No. There is no limit on the number of products or languages. Large catalogs take longer to index and need more database space and memory, so choose hosting accordingly.

Deactivating the plugin always restores the default search.

= What about products that are not translated? =

A product is searchable only in the language it is saved in. A Danish product without an English translation is not found when searching in English; the English search shows English products only.

= Does it send data anywhere? =

No. There are no external requests, accounts or telemetry. Everything stays in your database. The optional search statistics are off by default; when you switch them on, submitted searches are counted per day in your own database (no IP addresses, cookies or user ids) and deleted after at most 90 days.

= How long does indexing take? =

The first build runs in the background in short steps so the store stays responsive; large catalogs need some minutes up to a few hours depending on your hosting. Search uses WooCommerce's default until the first index is ready. You can follow the progress on the admin page.

= Does it work with variable products? =

Yes. Variable products are indexed as one entry; the SKUs of their variations are searchable and lead to the parent product.

= Will a price or stock change rebuild the index? =

No. Only the affected product is updated. A full rebuild is only scheduled when a new product word appears (or the last use of a word disappears), and then with a delay.

= Can I run it on a very large catalog? =

Yes. There is no product limit. The index is built in the background in short batches, so a big catalog only takes longer to index. Your database and hosting must be able to hold the index.

= Can customers search by barcode (GTIN/EAN)? =

Yes. Enter a full GTIN (8 to 14 digits, spaces and hyphens are ignored) from the WooCommerce "GTIN, UPC, EAN, or ISBN" field, on the product or on a variation, and that product is shown first. An existing SKU match always comes first. The lookup is exact: a GTIN with a wrong digit finds nothing. If several products share a GTIN, the first visible one is shown and the admin page warns about the duplicates.

Known limitation: the results page shows at most 1,000 products before WooCommerce filters such as price are applied, as for every search. If more than 1,000 visible products share the same GTIN (a faulty import) and a filter removes the first 1,000, the results page can be empty.

Known limitation: if your site uses a persistent object cache (Redis, Memcached) that cannot empty its in-memory layer, a GTIN shared by more than 1,000 products is not promoted to the top for that search; the ordinary search result is shown instead. The admin page tells you when this applies.

== Screenshots ==

1. Autocomplete finds the right products despite a spelling variant ("cykelhjælm" for "cykelhjelm").
2. Full-screen overlay on mobile with live results.
3. Index status and settings under WooCommerce > NordicSearch.
4. "Test your search" compares NordicSearch with the default WooCommerce search side by side.

== Third party libraries ==

The word stemmers (Danish, German, Swedish, Dutch, French, Norwegian, Spanish and Italian) are the Snowball stemmers from the `wamania/php-stemmer` library (MIT licence, copyright Wamania), vendored in `vendor-stemmer/` together with its licence text. Local changes are listed in `vendor-stemmer/PATCHES.txt`. The MIT licence is compatible with GPLv2 or later.

== Changelog ==

= 1.3.4 =
* New: the texts shoppers see in the search field are now built in for Danish, German, Norwegian, Swedish, French, Spanish, Italian and Dutch. A translation from WordPress still comes first.

= 1.3.3 =
* New: developer filter nordicsearch_extra_index_text (for add-ons; no change without a listener).

= 1.3.2 =
* Change: removed the 20,000-product and index-size limits. NordicSearch no longer switches itself off for large catalogs.
* Fix: the admin pages and the FiboSearch widget hiding now load their CSS through the WordPress style API; inline style attributes were moved to the admin stylesheet.
* Fix: switching from and back to FiboSearch checks the capability to deactivate or activate that specific plugin, and only on an explicit, nonce-protected request.
* Fix: all database queries use prepared statements, including dynamic ID lists and table names.
* Fix: a language that an earlier version had switched to the standard search because of a limit is reset and rebuilt on upgrade.

= 1.3.1 =
* New: Swedish and Dutch can be selected as search language and are detected from the store locale. The language packs were already part of the engine.
* Change: translation files are no longer bundled; translations are delivered through translate.wordpress.org. The plugin loads them automatically.

= 1.3.0 =
* New: language-specific product search with Polylang. Each language has its own index; searches, autocomplete, the results page and the search form stay in the visitor's language.
* New: per-language status and rebuild, and `wp nordicsearch rebuild --lang=<slug>`.
* New: if a language cannot be served by NordicSearch, WooCommerce's search is used for that language only, when the language can be determined.
* New: search statistics (if enabled) are counted per language. Existing statistics are kept without a language.
* Note: tested with Polylang Free. Polylang Pro and Polylang for WooCommerce are not verified. WPML is not supported yet; a WPML store works as in 1.2.
* Note: upgrading updates the database schema. Clear your page cache after upgrading to 1.3.

= 1.2.0 =
* New: GTIN lookup. Search by GTIN, EAN, UPC or ISBN; products with duplicate GTINs are flagged in the diagnostics.
* Note: with a persistent object cache that cannot flush its runtime layer (no `wp_cache_flush_runtime`), a GTIN is looked up only when at most 1,000 products share it; such GTINs are flagged in the diagnostics.
* New: migration from FiboSearch with an alias for existing FiboSearch fields (shortcodes, blocks, widgets, menu items), a settings import and a report of what was and was not transferred.
* New: 8 verified themes (Astra, Hello Elementor, Storefront, Kadence, GeneratePress, OceanWP, Neve, Blocksy).
* Fix: Escape key and focus handling in the search field.
* Known limitation: the number of results a single search can return is capped at 1000 (RESULT_CAP).

= 1.1.0 =
* New: index diagnostics, resumable rebuilds, stuck-job release and "Rebuild from start".
* New: search check against the active search engine, with a personal-data filter.
* New: safe switch from FiboSearch with a switch-back.
* New: category and brand suggestions, Elementor widget, theme integrations.

= 0.2.0 =
* New: optional local search statistics (off by default) with the list "Submitted searches without results".
* New: filters nordicsearch_query, nordicsearch_result_ids and nordicsearch_extra_k for add-ons; price and "without" clauses are always taken from the original query.

= 0.1.0 =
* First release.

== Upgrade Notice ==

= 1.3.4 =
Shoppers see the search field in the language of the shop.

= 1.3.3 =
Adds a developer filter for add-ons. No change for stores without an add-on that uses it.

= 1.3.2 =
Removes the 20,000-product limit and tightens security checks. Recommended for all stores.

= 1.3.0 =
Adds language-specific search for Polylang (tested with Polylang Free) with one index per language. Stores without Polylang work as before. Clear your page cache after upgrading.

= 1.2.0 =
GTIN lookup, migration from FiboSearch with alias and report, 8 verified themes, Escape and focus fixes.

= 1.1.0 =
Search check, safe switch from FiboSearch, index diagnostics and integrations.

= 0.2.0 =
Optional search statistics (off by default) and filters for add-ons.

= 0.1.0 =
First release.
