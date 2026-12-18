# Webficial Launcher Advanced — 2.2.0

Vendor: **Webficial Technologies**.

Standalone Magento Admin command palette with menu and configuration navigation, entity search and personal favorites/recent searches. MIT licensed; based on Jaimin Sutariya's original Launcher module.

## Requirements and installation

**Magento Open Source and Adobe Commerce (including Adobe Commerce on cloud infrastructure).** Target Magento 2.4 installations with the native Magento OpenSearch module and a PHP version supported by the installed Magento release. RMA is optional and requires the Adobe Commerce `Magento_Rma` module. No additional OpenSearch service or standalone client is installed. Third-party search engines such as ElasticSuite do not use this catalog backend. This release ports the Mage-OS launcher improvements but uses Magento's module identity, native Commerce RMA, and Commerce-aware catalog/CMS reads.

**Upgrading from Advanced 2.2.2:** Version 2.2.0 is intentional, but Composer treats it as older than 2.2.2; explicitly select `2.2.0` and review the lock-file changes if deploying through Composer. Back up the database and current module first. Retain existing `js_launcher_advanced` settings, ACL assignments, preferences and optional sales lookup data. The old custom MySQL catalog-name indexes are retired. Their two derived tables are no longer declared; the compatibility whitelist allows Magento declarative schema to remove them during setup:upgrade. Review schema changes in a staging clone (including `bin/magento setup:upgrade --dry-run=1`) before production. Existing index state for retired catalog providers is ignored. No data is migrated from a separate Mage-OS or Basic module.

For manual installation, replace the entire old `app/code/Webficial/LauncherAdvanced/` directory with the archive's `LauncherAdvanced/` directory, so `registration.php` is directly inside. Do not overlay the new files on old source; remove obsolete PHP classes and layout files by replacing the directory. Install only one launcher edition at a time. Composer package: `webficial/launcher-advanced`, version `2.2.0`.

```sh
bin/magento module:enable Webficial_LauncherAdvanced
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
bin/magento cache:clean
```

Use the normal deployment account and back up existing tables/configuration. Magento may remove tables owned by disabled modules on schema upgrades; use a staging clone and database backup. Re-login after granting or changing ACL resources. Settings are under Stores > Configuration > General > Webficial Launcher Advanced.

## Configure OpenSearch catalog search (default)

OpenSearch and both catalog name providers are ON by default for a fresh installation. Optional sales lookup tables remain OFF by default. Menu/configuration, native identifier lookup, favorites and recent searches work independently. An initial index build is required.

1. Confirm Magento's catalog search engine is OpenSearch and cron is healthy.
2. Open the **OpenSearch Catalog Search (Default)** configuration group. Enter a unique namespace such as `local-dev` (must be unique across installations using the same cluster). OpenSearch and Products/Categories default to Yes; disable unwanted entities. A blank namespace is deliberately rejected rather than risking a shared index collision. Ensure they are not Disabled under Search Settings.
3. Save and run `bin/magento cache:clean config`.
4. Set only the enabled indexers to Update by Schedule and populate them. Example: both enabled (omit the indexer you did not enable).

```sh
# Optional CLI alternative to the Admin namespace field; replace with YOUR unique environment name:
# bin/magento config:set js_launcher_advanced/opensearch/namespace my-store-staging
# bin/magento cache:clean config
bin/magento indexer:set-mode schedule webficial_launcher_products webficial_launcher_categories
bin/magento indexer:reindex webficial_launcher_products webficial_launcher_categories
bin/magento webficial:launcher:opensearch:status
bin/magento indexer:status webficial_launcher_products webficial_launcher_categories
```

If the products-only option is selected, omit categories. The native Index Management page displays both indexers. Keep Magento cron running. Use scheduled mode only; we intentionally do not call OpenSearch from product/category save events. On re-enable or namespace change, run a full rebuild before relying on search results. Leaving disabled indexers in scheduled mode can still produce Magento MView changelog rows; set their mode back to realtime (Update on Save) when disabled to remove subscriptions, e.g. `bin/magento indexer:set-mode realtime webficial_launcher_categories`. On Adobe Commerce Content Staging, also follow the versioned-catalog validation steps below.

- **Fuzzy matching**: on by default when OpenSearch is enabled; controlled independently.
- **Safe database fallback**: on by default. A missing/unavailable index, timeout or unsupported engine falls back to the existing bounded native lookup. Empty successful searches do not trigger fallback. A 15-second cache flag avoids repeated failing requests.
- **Optional Sales Lookup Indexes**: separately controlled, off by default. Only order email and shipment tracking remain. No MySQL product/category lookup tables are created.
- Exact product SKU/ID, category ID, order/invoice/shipment/credit memo IDs and guest order email remain database searches. No customer or sales data is copied to OpenSearch.
- Product name and partial SKU matches include disabled/invisible products with default-store names. Category name and full path matching use store ID 0, omitting the invisible global category root. This release does not display indexed status or visibility badges.
- ACL is checked before search and again by the catalog provider. Only bounded IDs and matching current values are accepted; deleted or renamed stale documents are suppressed. Magento generates the admin URL.

### Index maintenance and safety

The native indexers read primary-key batches of 500, track entity changes with MView, process individual bulk responses and retry through Magento's own failed batch handling. Category ancestor changes also refresh descendants. Full rebuilds create new physical generations, validate document counts, replay recorded changes made while building, and atomically publish the alias; concurrent changes after the replay are covered by subsequent scheduled indexing. The old alias remains live on build failure. Changes appear after scheduled indexing and OpenSearch refresh; no fixed freshness or latency is claimed.

All names use `webficial_launcher_<namespace>_products` or `..._categories` aliases; physical names include a timestamp and random suffix. Previous/failed generations are retained intentionally for review; they use disk space. Inspect alias targets and cluster storage via approved OpenSearch administration tools. Remove only verified inactive Launcher Advanced generations under your own namespace, during an approved maintenance operation; never delete a currently active alias target or storefront indexes. There is no automated cleanup or rollback of physical generations in this release. Rebuild rather than swapping to a potentially stale generation.

### Adobe Commerce Content Staging

The catalog and CMS reads use native Magento collections when `Magento_Staging` is active. The collections join versioned EAV records on the platform's link field and select the current live interval, while documents and links keep the stable entity ID. Future versions are not included just because an update was scheduled. Website-restricted roles remain blocked from entity search on Commerce installations with AdminGws; this module does not implement record-level authorization for them.

Launcher reuses a native CatalogStaging subscription when its configuration provides the correct business-ID mapping. If a compatible EAV subscription is unavailable, it omits only that attribute-table subscription rather than installing an invalid trigger. A Commerce-only cron job reconciles up to 500 logical IDs per enabled catalog provider per minute using a saved cursor. This also detects campaign start/end even when no entity write occurs. A large catalog may take a long time to sweep (one million active/logical IDs take at least about 2,000 minutes at this bound); stale hits are still live-verified and suppressed. For immediate campaign-wide discovery, run the enabled Launcher indexers after activation or expiry. This does not affect storefront indexers. Validate the installed Commerce release's staging collections, trigger subscriptions, and actual campaign activation/expiry before production.

### Current compatibility boundaries

- OpenSearch native client only; Elasticsearch and Smile ElasticSuite adapters are deferred.
- Repeat the local audit checks on staging with your own ACLs, MView schedule and catalog size.
- Authorized product/category lookups share one bounded multi-search request with independent group results. Separate cluster credentials are a future improvement.
- Fuzzy matching is limited to names; no fuzzy sales identifiers. Product/category search uses spelling tolerance plus prefix matching, not unrestricted substring scans.
- No code was copied from Vasileuski Admin Search; its publicly reviewed architecture inspired the native client resolver, indexers and compact documents. MIT license retained for the original Launcher.

## Navigation and UI

Open the launcher using Ctrl+M (configurable) or the header button. Type a name, order number, SKU, email, menu or configuration label. Menu/configuration results appear immediately once the navigation metadata has loaded. Entity results appear automatically after the configured typing delay (300 ms by default). Use Up/Down and Enter to open a result; Ctrl/Command+Enter opens a new tab. Escape closes. No search button is required. The optional filter narrows results and automatically reruns the current query. Reopening resets the filter to All entities. Results are grouped, ranked and deduplicated by entity group and ID; selection is preserved when remote results arrive if that record is still in the list. The header button does not overlap bottom-of-page Admin action buttons.

### Configure search scope

Stores > Configuration > General > Webficial Launcher Advanced > Search Settings. The settings apply to the entire installation, not an individual store view. The configuration section is `js_launcher_advanced`.

| Setting | Default / meaning |
|---|---|
| Automatic Entity Search | Yes. If No, All entities searches navigation only; explicit filters and prefixes still search records automatically. |
| Orders, Customers, Products, Categories, CMS Pages, Returns (RMA) | Automatic |
| Invoices, Shipments, Credit Memos, CMS Blocks | On demand |
| B2B Companies | Automatic when available |
| Include related Invoices, Shipments, Credit Memos, Returns | Yes, independently configurable; only a unique exact order can expand. |
| Search Delay (ms) | 300; bounded to 200–1000 |
| Minimum Text Length | 3; bounded to 3–8 |

**Automatic:** eligible providers participate in All entities search. **On demand:** search with a specific filter or prefix; related order lookup can still include this entity when enabled. **Disabled:** not shown in filters, not searched even via a manually submitted request, not returned as a related record. The RMA and optional company settings appear only when their respective modules are enabled. ACL and Commerce restrictions are checked server-side before data retrieval. The system configuration cannot grant access to records. An orders-only user never queries customer, product or other denied providers. The existing restricted-role opt-in is still required.

Examples: type `John Smith`, `Shoes` or `shipping` without a filter. `customer:John` searches the customer group, `product:ABC` the product group, `category:Shoes` the category group, `email:guest@example.com` orders by exact email, `invoice:123456` invoices (even on demand). Group aliases include `o:`, `p:`, `c:`, `cfg:`. Specific search modes remain available in the filter and by prefix; `customer-name:` and `customer-id:` still work. A complete email in All entities searches eligible automatic order/customer email providers. Numeric input prioritizes identifiers and IDs. General text prioritizes name/title providers and tries eligible exact identifiers. Unavailable modes remain safely skipped; All entities is not a promise of exhaustive results. A request has a soft 1.5-second provider scheduling budget, at most 20 remote results and 25 combined results; a slow query can exceed the budget, and later groups may be omitted. Narrow the filter when necessary. The browser invalidates stale requests and does not persist order or customer records.

Favorites and recent destinations are saved per Admin user. In the empty search view, compact Favorites and Recent panels scroll independently within the same 640px maximum-width popup. Alt+F toggles a favorite, Manage reorders favorites, and Clear history removes recent destinations. Left/Right moves between panels, Up/Down selects a row, Enter opens it. Enable, disable and set visible item counts independently in Launcher Preferences; default visible counts are five each and recent retention is 30 days. The stored destination is resolved again with current ACL, not a previously saved admin URL.

Menu and config section/group/field search uses stable IDs and default-scope deep links. Search a full or partial configuration path such as `web/secure/base_url`, including explicit config_path overrides, to open the relevant section and highlight the field. Standard group/field highlighting is best effort for Magento's standard form DOM; hidden/cloned/custom-rendered fields may land at the section. Website/store-view-only settings are not indexed.

## Search capabilities and index requirements

| Prefix/type | Lookup | Availability |
| --- | --- | --- |
| `order:000012345` | Source sales order increment ID | Standard index |
| `invoice:000012345` | Source invoice increment ID | Standard index |
| `shipment:000012345` | Source shipment increment ID | Standard index |
| `creditmemo:000012345` | Source credit memo increment ID | Standard index |
| `sku:ABC-123` | Product SKU | Standard index |
| `product-id:123` | Product entity ID | Primary key |
| `customer:john@example.com` (or Customers filter) | Exact customer email | Requires email-leading index (standard Magento normally has one) |
| `customer-id:123` | Customer entity ID | Primary key |
| `email:john@example.com` | Order customer email (guest or registered), highest ID first | Email-only or (customer_email, entity_id) B-tree index |
| `track:AWB123456` | Exact tracking number, links to shipment | Optional index on sales_shipment_track.track_number |
| `external-order:ERP123` | External order ID | Standard index on sales_order.ext_order_id |
| `category:12` | Category entity ID | Primary key |
| `page:shipping-returns` | CMS page identifier | Index required |
| `block:footer` | CMS block identifier | Index required |
| `page-id:12`, `block-id:12` | CMS entity IDs | Primary key |
| `page-title:Shipping Returns`, `block-title:Footer` | Indexed title prefix or native full-text search | Existing matching index required |
| `customer-name:John Smith` | Customer grid name prefix or native full-text search | Existing matching index required |
| `product-name:Classic Shirt` | Default-scope name and partial SKU search | OpenSearch by default; bounded native fallback |
| `category-name:Shoes` | Default-scope name and full path search | OpenSearch by default; bounded native fallback |
| `rma:RMA00089` | Magento return increment ID | Native unique index |
| `rma-id:89` | Magento return entity ID | Native primary key |

With OpenSearch enabled, the catalog providers use its ranked, fuzzy and prefix search first. The following describes the optional database fallback on non-versioned Magento. On Adobe Commerce with Content Staging, the fallback uses native live-version collections and caps name search at 500 logical product IDs or 250 categories; larger groups require OpenSearch. It does not read the raw versioned EAV table via the Open Source join. Text modes run automatically after the typing delay when their group is enabled. Native CMS/customer full-text indexes can include other fields, so a hit may match CMS content or another indexed field; stopwords/token length/language affect recall. Product and category name search matches words anywhere in the default admin store (store ID 0) name, including `Running short` → `Erika Running Short`. A single-column FULLTEXT(value) index is preferred when available; all query terms are required as word prefixes, subject to database tokenization and stopwords. Otherwise native unique (entity_id, attribute_id, store_id) keys are used to retrieve at most 5,000 product or 1,000 category names, after checking the entity count using a bounded primary-key query (cap + 1). All words must match at word starts, in any order; exact names and contiguous phrases rank higher. Larger catalogs retain indexed prefix-only search if available, with a visible limitation notice, or skip the provider if no suitable index exists. No unrestricted wildcard scan is used. This fallback reads names per search and should be benchmarked on staging. Optional FULLTEXT indexes cover all values in the EAV varchar table, not only names, so they may be expensive to build and maintain. No search-source schema changes are automatic. Customer-grid name search may lag the source table. No arbitrary substring search is included in the database provider. The default OpenSearch catalog integration is described above.

## Search architecture and scaling

- Direct bounded queries select only result metadata from native tables; no sales repository hydration, total counts, deep offsets or independent copy of all sales records. Source sales tables allow immediately saved records to be found without waiting for asynchronous grid refresh.
- Exact match first; optional literal, escaped prefix fallback only for selected entity types. Identifier strings keep leading zeros. Table names use ResourceConnection (table prefixes supported), columns/routes are allowlisted, user values are bound parameters.
- Magento adapter index metadata is checked before searching. A leading BTREE index is required for identifiers, or an appropriate native FULLTEXT/composite index for text modes. The chosen BTREE is forced. Index inspection uses Magento's native DDL metadata cache when available. The code requests MySQL optimizer statement limits (750 ms identifier / 1000 ms text); these hints are not guaranteed to apply on MariaDB or all configurations. `LIMIT` bounds returned rows, not necessarily rows examined, so verify with EXPLAIN and load tests.
- All entities selects automatic groups only, then routes numeric, email and general text queries to relevant authorized providers. Name/title searches are now included in general-text routing. Each exact provider returns at most 5 rows (Orders by email: 10); selected prefix/text search at most 10. A single exact order match expands up to 3 invoices, 3 shipments, 3 credit memos and, when eligible, 3 RMAs using the indexed internal order ID. Ambiguous orders across stores are not expanded automatically. Results are intentionally capped, not exhaustive.
- Search is a read-only Admin POST endpoint with form key and non-cacheable responses. Current-session Admin URLs are generated on demand. Per-provider failures are isolated. No external AI, Redis or customer-data export; OpenSearch contains catalog metadata only. Keep debug SQL/request-body logging disabled or appropriately redacted.

## Optional database indexes

The module does not alter Magento's core search-source tables or install additional indexes on them. It checks available indexes before running a lookup and skips unsupported expensive searches. The module's own preferences and optional lookup tables are created by `setup:upgrade`.

If investigating a missing or slow lookup, inspect existing indexes with MySQL/MariaDB `SHOW INDEX` and inspect the query execution plan with `EXPLAIN` on staging, using representative data. Review table prefixes, collations, key lengths, write overhead, disk space and replication before introducing separately managed indexes. Clean the relevant Magento database metadata cache after any externally deployed index changes. Never add duplicate indexes or run unreviewed schema changes on large production tables.

For large catalogs use the default OpenSearch backend rather than adding full-text (FULLTEXT) indexes to Magento entity-attribute-value (EAV) tables. Sales IDs and RMA remain native, immediately current lookups.

## Optional sales lookup indexes

### Configure and build the indexes

Go to **Stores > Configuration > General > Webficial Launcher Advanced > Optional Sales Lookup Indexes**.

- All custom sales indexing switches default to No. Set Enable Custom Indexing to Yes, then enable only the providers you need: order email or shipment tracking.
- Keep the matching entity in Search Settings on Automatic or On demand. The launcher and entity search must also be enabled.
- Save configuration and clean the configuration cache. The tables are created at installation but remain empty until their providers are enabled.
- Build only enabled providers. Example for order email alone:

```sh
bin/magento cache:clean config
bin/magento webficial:launcher:index --rebuild --type=email
bin/magento webficial:launcher:index --status
```

Expected when email is ready and tracking is disabled:

```text
email: ready, cursor 0
track: disabled
```

Rebuild all enabled providers with `bin/magento webficial:launcher:index --rebuild`. Resume an interrupted pass without `--rebuild`. Inspect a single provider with `bin/magento webficial:launcher:index --status --type=email`. Valid types are `email` and `track`. Explicitly requesting a disabled provider is skipped with a nonzero exit status.

Once ready, the custom table is used automatically. Before readiness or when disabled, the module uses the guarded native lookup if a suitable index exists; it does not perform expensive table scans. The master switch off stops population by both the command line and scheduled jobs.

### Why use separate tables?

In the reviewed native Magento schema, order email and shipment tracking number lack dedicated leading indexes. Two module-owned lookup tables and one synchronization state table provide optional fast lookups without changing the core sales tables. Shipment tracking resolves the live shipment using its tracking row ID. Live source-record predicates validate matches and prevent stale deleted or renamed rows from appearing. Existing access-control checks still apply. Catalog names are indexed separately in OpenSearch, with no custom SQL product/category name lookup tables.

### Synchronization, freshness and privacy

The `webficial_launcher_sync` job runs every minute and processes at most five batches of 1,000 IDs per enabled provider. It walks primary-key ranges, reconciles deleted rows and updates only changed values, committing data and progress together. Manual and scheduled builds share a lock to prevent overlap.

This is a bounded periodic reconciliation, not instant event-driven indexing. At the maximum scheduled throughput, a pass over one million source rows takes at least about 200 minutes; ten million takes at least about 2,000 minutes. Actual durations may be longer. Run a full rebuild off peak after large imports or re-enabling a provider. A ready status indicates a completed initial pass, not guaranteed freshness of every record; a nonzero cursor can be normal during later reconciliation. The rebuild option resets readiness and progress without truncating the lookup table.

Disabling a provider stops new searches and population through that index; existing rows are not automatically deleted. Rebuild when re-enabling to avoid missing records. Guest and registered order emails are copied only into the opted-in email table; include that table in your access, backup, retention and deletion procedures. Deleted source data is reconciled on a later scheduled pass. Disabling indexing does not erase retained values.

Do not remove native Magento indexes. Any separately installed indexes must be managed independently; disabling these optional providers restores guarded native search and leaves bookmarks and recent history intact.

## Security and compatibility limitations

Entity search defaults to full-access Admin roles only. Restricted roles can be explicitly enabled in settings on Magento, but must also have `Webficial_LauncherAdvanced::use`, `Webficial_LauncherAdvanced::entity_search` and each target entity ACL. CMS page searches require the native CMS page edit permission. Direct SQL bypasses repository/collection plugins. Do not enable restricted-role search if any third-party record-level or store restrictions apply unless a suitable authorization adapter has been implemented and validated. Commerce GWS-restricted roles are blocked even if the opt-in is enabled. When Magento_Staging is active, catalog and CMS searches use native current-version collections instead of assuming entity_id is the EAV link field. The full access requirement on AdminGws installations remains intentionally conservative. Commerce-specific archives and custom storage adapters are not covered. Basic navigation remains available to authorized users. Test role behavior independently before production.

## Tests included

```sh
node Test/search.test.cjs
node Test/preferences.test.cjs
php Test/indexed-lookup.test.php
php Test/custom-index.test.php
php Test/preferences.test.php
php Test/opensearch.test.php
php Test/versioned-read.test.php
```

The JavaScript tests cover navigation ranking, deduplication, preferences and keyboard behavior. PHP CLI tests use isolated doubles and cover native/catalog lookup, ACL, custom indexes, rebuild alias safety, incremental batch deletion, multi-search permissions, fallback and descendant-path refresh. Run these files directly from CLI only. PHP syntax and standalone tests do not establish live Magento/OpenSearch compatibility. Check Admin AJAX, browser behavior, database query plans, MView triggers/changelogs, and search performance on staging.

## Staging acceptance checklist

1. Install and compile. Verify both normal navigation and config deep links; ensure only one edition is enabled.
2. Test the module enable flag and restricted-role options, distinct sales ACLs, custom admin routes and secret keys. A denied provider must not return data.
3. Search a newly created order before asynchronous grid update. Test same increment ID across stores, exact SKU, related records and entity routes.
4. Test literal `%`, `_`, `!`, alphanumeric increment IDs, short queries, pasted values, malformed request params, rapid typing and closing during requests. Verify no stale response or unintended save.
5. Inspect SQL using EXPLAIN on production-like data; confirm leading indexes and bounded rows examined, especially miss and prefix cases. Test unavailable indexes, full-text searches and DB timeouts. Verify no slow-query regression to storefront/checkout.
6. Benchmark p50/p95/p99 under realistic concurrency at representative table sizes (1M and 10M records), with cold/warm caches and simultaneous order placement. Measure entire Magento request latency, not just SQL.

### Catalog and optional index acceptance

- Confirm a fresh installation has empty favorites/history (existing Advanced preferences should be retained on an upgrade) and empty optional sales lookup tables; OpenSearch and its product/category groups default to enabled, but require a unique namespace and initial build. Verify independent aliases and that only the four module-owned tables are declared.
- Enable only Products and build the product index; Categories must remain disabled. Enable and build Categories separately. Test `Running short`, `run sho` and `Runing Short`, exact SKU, disabled and non-visible products, and category breadcrumbs. Verify that only authorized groups are searched.
- Create, rename and delete products/categories; run the normal index cron group, not just full reindex. Rename or move a parent category and check descendant paths. Import more than 6,000 changed products and verify coverage rather than only the first page.
- Rebuild while searching and changing catalog records. Confirm the prior active alias stays usable until a complete generation is published. Compare document counts against eligible source records. On disposable staging, simulate connection and individual bulk-item failures; confirm retries, retained active generation and sanitized errors.
- Disable one catalog provider and return its indexer to Update on Save; ensure the other provider continues working independently. Rebuild when re-enabling.
- Test the optional sales indexes separately and together. Check initial build, interruption/resume, bulk imports, updates, deletions, disabled providers and ready status; confirm disabled providers do not populate. Verify guest email and tracking results against live source records.
- On Commerce, create scheduled product/category/CMS changes; test live versions before activation, after activation and after expiry, run the Launcher indexer and check bounded reconciliation. Verify only compatible MView subscriptions and stable IDs appear in changelogs.
- Test RMA number, internal ID and related order; test order-only, return-only and combined permissions. Disable the native RMA module or search group and verify the filter, results and saved destinations disappear. Verify leading indexes for increment ID, entity ID and order ID.
- Measure index build/update duration, database and search engine memory, disk, CPU (central processing unit), shard allocation, storefront response times, checkout latency and index backlog under representative load. One primary shard is configured per physical OpenSearch index; tune only after measurement. Keep namespaces isolated between installations, and never delete an active alias target or storefront index.

## Disable or remove the module

Disable Webficial_LauncherAdvanced and follow your normal deployment process. Back up the database and review the declarative-schema changes before running setup:upgrade, since removal can drop the module-owned tables. Optional indexes installed separately must be managed separately.

## Adobe Commerce RMA support (Enterprise / Cloud)

The optional native module `Magento_Rma` is supplied by `magento/module-rma`. When enabled, Launcher reads the native edit controller's declared `ADMIN_RESOURCE` from the installed `Magento_Rma` module in addition to both launcher permissions and the configured search mode. Returns appears in the dropdown only for authorized users. The global role gates still apply. On installations with Magento_AdminGws, entity search remains full-access-only; on other installations, opt in for restricted roles only after verifying custom row-level restrictions. Access to orders alone does not imply RMA access. Access to RMA alone allows direct RMA lookup, not orders.

- Type a return number such as `RMA00089` in All entities or pick Returns (RMA). The explicit prefix `rma:RMA00089` supports exact and indexed prefix matches.
- Use `rma-id:89` for the internal numeric ID. Both go to the native Admin action `adminhtml/rma/edit/id/89` using Magento's signed URL builder.
- With orders and returns permissions, a unique exact order match can include up to three related RMAs when Include related Returns is enabled. On demand mode permits related expansion; Disabled mode does not.
- Source: `magento_rma`, its unique `increment_id`, primary `entity_id` and B-tree `order_id`. No RMA copying or additional indexes. Order entity ID, status and store ID are shown when present. No customer information is fetched from the RMA table.
- Missing or disabled Magento_Rma, unexpected controller ACL or missing lookup index fails closed. Magento Open Source installations without the native Commerce module hide all RMA controls and queries. Mage-OS RMA tables and routes are not used.

Confirm the installed RMA destination and permissions in a signed-in Admin session before deployment.

## Module identifiers and upgrade data

- Magento module: `Webficial_LauncherAdvanced`.
- Composer package: `webficial/launcher-advanced`, version 2.2.0.
- Configuration section: `js_launcher_advanced`. New installations use defaults in `etc/config.xml`; existing Advanced settings remain in place.
- Admin request route: `jslauncheradvanced`.
- Preference and lookup tables, cron job, lock, native catalog indexer and materialized view identifiers, and OpenSearch aliases use the `webficial_launcher_` prefix.
- Module-specific Admin access-control resources: `Webficial_LauncherAdvanced::use`, `Webficial_LauncherAdvanced::entity_search`, and `Webficial_LauncherAdvanced::system_config`.

Do not run another Launcher edition simultaneously. Advanced's existing preferences, sales lookup tables and configuration keys remain in place. Old SQL catalog lookup configuration values have no effect; the compatibility whitelist allows removal of the old derived catalog tables (see the upgrade note). Build the new OpenSearch indexes; they are independent of all storefront indexes. No sales/customer data is exported to OpenSearch.

### Troubleshooting

- If Ctrl+M does nothing, check the global enable flag, Use Launcher permission, shortcut key codes, modal state and deployed RequireJS files. The supported modifiers are Ctrl, Alt and Command with a letter. Header visibility is independent.
- For missing groups check Search Entities, destination ACLs and the group mode. Automatic search starts after 300 ms by default. The minimum counts Unicode characters. Numeric IDs can be submitted explicitly. Queries are limited to 128 UTF-8 bytes.
- For missing email and tracking matches run the sales status command first. Without suitable native keys or ready optional tables, these lookups decline to scan. Review the synchronization and privacy guidance in Optional sales lookup indexes above before enabling either copy.
- For missing catalog text results check scheduled mode, namespace, active generation, cluster health, disk and heap. Inspect sanitized exception classes in the application log. A failing provider may stay in cooldown for 15 seconds. SQL fallback has different ranking and coverage. After a failed replay, check changelog retention and retry a full build off peak. Keep every active alias target.
- Recent history stores selected references. Expired entries disappear from reads and are pruned during later preference writes. Disabling history does not immediately purge data. Keep restricted roles disabled if store or row restrictions are enforced outside native ACL.
- Debounce and query limits do not enforce a per-user request quota. Monitor the Admin routes, restrict access and size request limits for normal keyboard use.

### Additional checks

From the application root run the following in a development checkout. The DOM test uses isolated development packages.

```sh
module=app/code/Webficial/LauncherAdvanced
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/bootstrap.php "$module/Test/Unit"
vendor/bin/phpcs --standard=Magento2 "$module"
tools=$(mktemp -d)
npm install --prefix "$tools" --ignore-scripts --no-audit --no-fund jsdom@26 jquery@3
NODE_PATH="$tools/node_modules" node "$module/Test/launcher.dom.cjs"
# Optional browser-based corner regression check (isolated fixture).
npm install --prefix "$tools" --ignore-scripts --no-audit --no-fund less@4 playwright
"$tools/node_modules/.bin/playwright" install chromium --only-shell
NODE_PATH="$tools/node_modules" node "$module/Test/modal-corners.browser.cjs"
```

Keep diagnostic artifacts outside publicly served directories. Capture a fresh technical audit and performance baseline for this release in your Magento environment.

### Verify coverage after imports or downtime

A Ready indexer and zero backlog describe the scheduler. They do not establish catalog coverage. Run both status commands above. Compare the active product document count with live products having a nonblank store 0 name. Check a sample of recently imported SKUs by name and by exact SKU. A working SQL identifier lookup can hide a stale name index. For categories exclude the invisible root and malformed paths. Check that changelog capture was active during imports and that failed batches were retried.

If coverage differs, preserve the old alias target and check available disk for another complete generation. Schedule the affected Launcher rebuild off peak using the commands above, then repeat the counts and probes. Review cluster CPU and replica allocation before increasing throughput. Previous generations remain on disk. Do not remove a target while investigating. After processing resumes, allow for both the cron interval and the engine refresh interval.

The search action rejects NUL bytes and enforces the byte limit before trimming. Bulk writes require the expected item ID, generation and integer status in every receipt. An incomplete receipt fails the batch. Check adapter compatibility if the failure repeats. A malformed multi-search entry affects only its own provider.
