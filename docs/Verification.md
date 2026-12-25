# Verification and operating limits

## 4.0.0 verification

The local matrix used disposable Magento Open Source installations, MySQL 8.4, native inventory and en_US. Each row passed the counted Magento acceptance checks plus the separate catalog smoke test and SOAP authorization and encrypted token rotation checks.

| Magento | PHP | Installation | Counted checks |
| --- | --- | --- | ---: |
| 2.4.8-p5 | 8.4.18 | Fresh, without companion modules | 445 |
| 2.4.9 | 8.4.18 | Upgrade from 3.3.0, Product Feed and PDF Studio present | 447 |
| 2.4.9 | 8.5.3 | Same upgraded test store | 447 |

The upgrade preserved a saved price profile byte for byte. Both stores passed schema status, dependency injection compilation and Admin static content deployment. Schema validation covered 30 configuration files. Each PHP version passed 1,555 standalone checks, a separate companion routing test and 33 PHPUnit tests with 164 assertions. Rendered Magento templates covered the dashboard, profile, workflow, audit, fulfillment and supplier response forms. DOM tests exercised step ordering, file selection and changed-header suggestions. Repeat browser sign-in, role checks, web API authentication and form submission on staging.

An additional 2.4.9 check dispatched REST requests through Magento's local HTTP application with a disposable admin token. A guest received HTTP 401. A signed-in operator created a price profile, cancelled a queued job, staged a CSV delivery, previewed it and applied it via the queue handler. The report and committed database value agreed. A two-row request after position 200 returned cursor 202 on the million-record run. This check used a simulated HTTPS request environment. Verify TLS and forwarding on the target web server.

The exchange and delivery suites used local fixtures and doubles for external systems. Provider certification, live email, messaging, supplier transports and Adobe Commerce Shared Catalog runtime checks remain open. Product Feed and PDF Studio checks used local companion code. No orders were sent to real suppliers.

### Four-worker measurements

One compiled 2.4.9 trial per workload used PHP 8.4.18, scheduled indexing, one coordinator and three queue consumers. CLI validation can start additional child processes. The coordinator and queue consumers ran with a 128 MiB PHP limit. The table reports the coordinator's peak allocation during apply. Validation subprocesses used the local CLI default in these initial trials. The packaged launcher passes the coordinator's PHP memory limit to them. Fixture generation, startup, external transport and later indexing are excluded. Apply includes its own validation. Each run verified the committed database values.

| Workload | Batch | Preview | Apply | Peak |
| --- | ---: | ---: | ---: | ---: |
| 100,000 prices | 1,000 | 3.433 s | 8.110 s | 100.50 MiB |
| 100,000 stock quantities | 1,000 | 6.427 s | 10.878 s | 102.50 MiB |
| 100,000 SKUs across 10 sources | 2,000 | 21.248 s | 59.303 s | 116.50 MiB |

A second pass on the same SKUs used the packaged launcher with 128 MiB per PHP process, including the validation subprocesses. It set all target values to 20 with the same source layout, batch sizes and worker counts. One price had also been changed to 15.25 in the REST check. The harness verified all committed values again.

| Workload | Preview | Apply | Coordinator peak on apply |
| --- | ---: | ---: | ---: |
| 100,000 prices | 3.957 s | 6.757 s | 100.50 MiB |
| 100,000 stock quantities | 4.217 s | 8.370 s | 100.50 MiB |
| 100,000 SKUs across 10 sources | 21.558 s | 55.002 s | 108.50 MiB |

Both passes exceeded the 4.0 timing targets for apply and the million-row preview. Each observation reflects local machine load and database state. Include the impact of custom observers, concurrent storefront traffic, normal indexing and actual supplier distributions when sizing production. Test rollback and verify salable inventory after indexing.

## 3.3.0 verification

An isolated Magento Open Source 2.4.9 installation with PHP 8.4.18, MySQL 8.4, Inventory and en_US Admin was upgraded from the 3.0.1 ZIP. The saved price profile retained all its original settings. Magento schema status, dependency injection compilation, Admin static deployment and strict Composer validation passed. The local development installation with other modules enabled also loaded the runner and all 150 templates, with 26 declared and installed Product Import tables and no schema differences for this module.

- On each of PHP 8.4.18 and 8.5.3, 1,459 standalone checks passed, plus companion routing checks and 33 PHPUnit tests with 164 assertions. The standalone count includes validation of 150 distinct templates and sample generation for each profile.
- The Magento acceptance suites passed 354 checks across integrations, supplier sourcing, workflow, profile recovery, automation and fulfillment. The authorization and advanced catalog smoke scripts also passed.
- New scenarios covered encrypted connection storage and resolution, partial correction with an unchanged inbox, nested filters, two linked warehouses, per-offer expiry, composite matching, protected manual edits, website attachment and removal, reactivation after reversal, inventory overrides, duplicate adjustments, newer sales, gallery visibility and conflict-aware reversal.
- Magento rendered the profile, connections, supplier policy, library and quarantine screens. DOM tests exercised their JavaScript, including the template search, sample response and inline correction payload. External supplier calls used local fixtures or doubles. Live provider certification, real-browser acceptance on merchant themes and the onboarding pilot remain open.

### Single-worker measurements

One run per mode used 100,000 existing items, batch size 1,000, one worker, scheduled indexing and a 128 MiB PHP limit. The harness checked committed values in the database. Apply includes revalidation. Fixture creation, network transfer, later indexing and storefront cache warmup are outside these timings.

| Mode | Preview | Apply | Peak PHP memory on apply |
| --- | ---: | ---: | ---: |
| Prices | 3.963 s | 17.646 s | 98.50 MiB |
| Absolute stock | 4.211 s | 20.377 s | 102.00 MiB |

These measurements describe the standard bulk path. Run a representative trial with the intended store configuration before sizing workflows with per-product settings, sale checks, forecasting, ownership or grouped Catalog records.

## Historical test environment

Version 3.0 was exercised on local Magento Open Source 2.4.9 with PHP 8.4.18, MySQL 8.4.8, Magento Inventory and en_US Admin. An isolated installation without KramKit Core was upgraded from 2.0 with an existing price profile. Its settings survived. Magento schema status, dependency injection compilation and Admin static content deployment passed. A local store with other modules enabled loaded the updated module, its 24 tables and 38 templates. The Composer compatibility range is broader than this integration test matrix.

## 3.0.1 performance

Each timing is a local observation on a shared development machine. Scheduled indexers were enabled. The timer starts inside Magento and includes report staging. Apply performs its own validation before writing. File generation, Magento startup and asynchronous index catch-up are separate. Each trial used a coordinator and three PHP consumers of the native Magento database queue. Only writes are partitioned. The table uses the bundled launcher with a 128 MiB limit for the coordinator and each consumer. Peak figures reflect PHP allocation since process startup.

| Workload | Batch | Preview | Apply | Main PHP peak | Highest consumer peak |
| --- | ---: | ---: | ---: | ---: | ---: |
| 100,000 prices | 1,000 | 3.461 s | 6.181 s | 94.5 MiB | 90.5 MiB |
| 100,000 stock records | 1,000 | 3.793 s | 8.166 s | 94.5 MiB | 90.5 MiB |
| 1,000,000 stock records | 2,000 | 22.690 s | 55.862 s | 100.5 MiB | 96.5 MiB |

A compiled Magento installation used minimal simple products, global base prices and enabled non-default inventory sources. The 100,000-row trials changed 10 to 15. For the million-row trial, 100,000 SKUs each had ten source records together in the file. Repeated trials used the same warehouse fixtures with successive new quantities. The final trial changed 25 to 30. Direct database checks matched all expected price records, quantities and stock flags. Sampled price and inventory changes appeared in the scheduled index changelogs. A separate preview selecting positions 1 and 1,000,000 for reversal took 0.010 seconds. That measurement covers planning only.

With the standard Magento CLI launcher and 256 MiB per consumer, the same compiled installation recorded 149.6 MiB per worker on prices and stock and 155.6 MiB on the million-row feed. The million-row preview took 21.205 seconds and apply took 57.599 seconds. The bundled launcher runs Magento’s consumer command directly. Both use the same broker and handlers. Memory totals exclude database and filesystem cache. A development run on the previous release exhausted 128 MiB in native queue consumers. A later test after changing PHP method signatures required regenerating a stale proxy and restarting consumers. The coordinator could continue work in both cases. The table uses fresh, uninterrupted runs after compilation.

The trials above met the earlier 3.0.1 timing targets. A 128 MiB allowance covered each process with the bundled launcher. Measure memory and indexing on the actual store. Default-source synchronization, new product creation, bundle checks, changes to varied values, plugins and real storefront load can change throughput. Rehearse a representative mixed delivery and a rollback before activating automatic imports.

## Earlier measurements

During 3.0.0 development, 100,000 price updates took 22.641 seconds and 100,000 stock updates took 36.828 seconds including revalidation. The million-row stock fixture took 49.313 seconds to preview and 311.148 seconds to validate and apply. Additional workers called the partition handler directly in those trials. The worker launch method, host load and database state differed from the 3.0.1 trials, so these observations are indicative only.

A separate 3.0.0 preview planned 100,000 catalog products in 47.095 seconds with 82.5 MiB allocated. It included simple, virtual, grouped and bundle products with options, HTML and metadata. Writes at that catalog complexity and volume remain unmeasured. Index catch-up across the earlier accumulated fixtures took 8.348 seconds for inventory, 29.727 seconds for prices and 33.910 seconds for catalog stock, with a peak of 160.56 MiB in a separate indexer process.

## Historical 3.0 acceptance coverage

- On each of PHP 8.4.18 and 8.5.3, standalone scripts passed 62 reader, 65 mapping, 49 onboarding, 44 supplier, 68 ingestion, 47 provider and template, and 14 fulfillment checks. Companion routing passed with test doubles. PHPUnit passed 32 tests and 160 assertions per PHP version.
- Magento acceptance scripts passed 29 product, 43 supplier, 61 workflow, 58 fulfillment and 53 profile and recovery checks. Coverage included replay protection, changed inputs, identity and stock conflicts, shared supply, shortage handling, partial shipments, rerouting, cancellation, joins, quarantine repair and reviewed activation. All 61 workflow checks were also run with batched persistence disabled. The comparison period used simulated history. Grouped stock reports were checked for cross-batch duplicates, page boundaries, CSV output, SKU history and sparse rollbacks.
- A clean installation from the 3.0 archive created two disabled products through the [CLI walkthrough](Integration.md). The native database queue consumer blocked two excessive price changes, then previewed and applied a corrected delivery. Magento returned the expected prices and unchanged quantities. CSV reporting and SKU tracing also passed.
- Catalog smoke checks covered six product types, generated variants, scoped text, relationships, custom options, sanitized content, gallery changes, reversal and conflicts.
- All 21 module XML files passed schema checks. Admin controllers instantiated and the four operations views rendered with fixture permissions. Magento registered the secure trigger route with its dedicated permission. The service was exercised locally.
- A browser fixture exercised the rendered profile wizard with the module script and sample service. Checks included a semicolon-delimited price file, ambiguous price headers, explicit selection, branching, validation and safeguards. Repeat sign-in, role restrictions, form submission and HTTPS authentication on staging.
- External transports, credential refresh and supplier replies used test doubles or local files. Token rotation used Magento encryption and a disposable database. No live supplier orders or external account credentials were used.

## Repeat the checks

Use a disposable Magento installation from its root with this module enabled. Stop other writers and isolate outbound integrations. The catalog smoke test and benchmarks create persistent fixtures. Discard the installation afterward.

~~~sh
module=app/code/KramKit/ProductImport
for test in Unit/FeedReaderStandalone Unit/MappingStandalone Onboarding/SampleStandalone Onboarding/ProfileSampleStandalone Supplier/EngineStandalone Ingestion/Providers Fulfillment/Standalone Integration/Companions Automation/Standalone Exchange/Standalone Reliability/Standalone
do
    php "$module/Test/$test.php" || exit 1
done
php "$module/Test/Ingestion/Acceptance.php" vendor/autoload.php
php "$module/Test/Ingestion/ManagedConnections.php" vendor/autoload.php
for test in Unit/CatalogGatewayTest Supplier/ForecastTest Advanced/MediaTest Advanced/CatalogInputTest
do
    php vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap dev/tests/unit/framework/bootstrap.php "$module/Test/$test.php" || exit 1
done
for test in Integration/Acceptance Supplier/Acceptance Workflow/Acceptance Workflow/Automation Fulfillment/Acceptance Workflow/Studio Ingestion/Authorization Automation/Acceptance Exchange/Acceptance Reliability/Acceptance
do
    PRODUCT_IMPORT_TEST_STORE=disposable php "$module/Test/$test.php" || exit 1
done
KRAMKIT_IMPORT_DISPOSABLE=1 php "$module/Test/Advanced/catalog-smoke.php"
~~~

For performance checks, replace the database name below with the exact disposable schema. Configure scheduled indexers and sufficient disk space first. The arguments are mode, product count, sources per product, workers, action and batch size. For four workers start three additional consumers of kramkit.import.run on this installation. For each parallel apply trial run this command once in each of three separate shells from the Magento root.

~~~sh
php -d memory_limit=128M app/code/KramKit/ProductImport/bin/consumer.php --max-messages=1
~~~

Run the benchmark in the main shell. The coordinator can finish unclaimed partitions itself.

~~~sh
export PRODUCT_IMPORT_TEST_STORE=disposable
export IMPORT_BENCH_DATABASE=your_disposable_database
module=app/code/KramKit/ProductImport
php -d memory_limit=128M "$module/Test/Performance/Benchmark.php" prices 100000 1 4 apply 1000
php -d memory_limit=128M "$module/Test/Performance/Benchmark.php" stock 100000 1 4 apply 1000
php -d memory_limit=128M "$module/Test/Performance/Benchmark.php" stock 100000 10 4 apply 2000
php -d memory_limit=128M "$module/Test/Performance/Catalog.php" 100000
~~~

## Before production

- Rehearse a real delivery, a changed input and a recovery. Keep dependent catalog rows together. Size supplier policies separately because normalized sourcing decisions can grow with the entire offer set.
- Verify destination permissions, token renewal, timestamps, cron, queue capacity, reservations, real storefront prices and salability after indexing. Review outbox delivery and reconciliation before enabling fulfillment.
- Preserve backups for unsupported reversals, external observer effects and files outside database transactions. Check retention and private disk capacity for every snapshot.
- Use the [pilot checklist](Studio.md) to measure onboarding, operating cost and accuracy on at least ten consenting stores. A five-minute onboarding time and market-wide performance advantage remain unverified.
