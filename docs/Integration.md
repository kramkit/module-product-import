# Automation, CLI and recovery

Run commands from the Magento root as the filesystem owner. The examples assume website ID 1, the default Magento source and a ZIP installation. Replace example IDs with values returned by the preceding command. Never test a sample feed on a production catalog.

Use [catalog and inventory controls](Sync.md) for alternate product identity, grouping, row filters, lifecycle, signed stock adjustments and ERP checks. Run the following command with the desired profile ID to get ordered example headers, fictional row values and preparation notes as JSON.

~~~sh
php bin/magento kramkit:import sample-file 5
~~~

## Update performance and compatibility

Use Prices or Stock for periodic updates. A batch of 1,000 rows is a useful starting point. Test 2,000 when most records refer to existing items and memory permits. Sort adjacent warehouse rows by exact SKU when the source allows it. The preview stores up to 32 adjacent sources for one product together. The report, CSV and SKU history still show each original row. Each approval reads the input and checks the plan again. Only the write run stores executable row data.

The importer uses Magento's price and inventory save services. During a locked write, compatible core resources can update existing rows by their primary keys in groups of up to 250. Magento retains responsibility for validation, price scope, stock synchronization, cache handling and indexing. New source items, mixed insert batches and incompatible resource classes use the original storage method. Global base prices use service requests of up to 1,000 items within each checkpoint. Bundle detection reuses a negative result only for existing source items after Magento checks the product IDs and parents together.

On stores with custom pricing, inventory storage or bundle rules, rehearse the same delivery with both modes on isolated copies. To use the original Magento write calls and per-item bundle lookups, add this top-level entry to app/etc/env.php and restart consumers after refreshing configuration.

~~~php
'kramkit_product_import' => ['disable_batch_updates' => true],
~~~

The switch affects price and stock persistence. Reader, reporting and rollback optimizations remain active. Compare prices, source quantities, availability flags, parent availability and storefront results after indexing. Never change processing settings in the middle of a delivery.

## First command-line run

~~~sh
examples=app/code/KramKit/ProductImport/docs/examples
php bin/magento kramkit:import save --file="$examples/profile.json"
mkdir -p var/import/kramkit_product_import
install -m 600 "$examples/products.csv" var/import/kramkit_product_import/products.csv
php bin/magento kramkit:import list
php bin/magento kramkit:import show 1
php bin/magento kramkit:import preview 1
php bin/magento kramkit:import report 7
php bin/magento kramkit:import apply 1 --preview=7
php bin/magento kramkit:import history 1
php bin/magento kramkit:import report 8 --page=2
php bin/magento kramkit:import report 8 --csv > import-8.csv
~~~

The preview and write are separate run IDs. JSON reports return up to 100 rows per page. CSV includes every record, its applied flag, before and after changes, error and sourcing decision. Leading spreadsheet formula characters are protected. The CLI streams CSV to standard output. Redirect files into a private location and check the exit status.

To edit, export the current profile with **show**, retain its ID and revision, change its settings and submit it with **save**. The filename must be unique. A new profile omits ID and revision. Commands read local JSON objects. Credentials belong in deployment configuration, never in profile JSON. See [feed handling](Ingestion.md).

## Test the price guard

After the first run, the two disabled products should have prices of 19.95 and 12.50 and default source quantities of 24 and 18. On the same disposable store, try the [price profile](examples/prices-profile.json) and [first price delivery](examples/prices.csv). Use the profile ID returned by save in place of 2.

~~~sh
examples=app/code/KramKit/ProductImport/docs/examples
php bin/magento kramkit:import save --file="$examples/prices-profile.json"
install -m 600 "$examples/prices.csv" var/import/kramkit_product_import/prices.csv
php bin/magento kramkit:import preview 2
~~~

Expect a blocked preview and a nonzero exit. The proposed prices of 13.75 and 17.05 both exceed the allowed 30 percent change. Inspect the errors using the returned run ID. Leave the limit in place. The [corrected sample](examples/prices-corrected.csv) assigns the costs to the intended products in batch 1002. Install it under the same inbox filename and preview again.

~~~sh
install -m 600 "$examples/prices-corrected.csv" var/import/kramkit_product_import/prices.csv
php bin/magento kramkit:import preview 2
~~~

Check that DEMO-001 will cost 17.05 and DEMO-002 will cost 13.75. Apply with the ID of the new ready preview. Both stock quantities should stay unchanged.

## Mapping and calculations

The mapping object associates a Magento target with a source header. An omitted mapping selects mode-specific identity fields. Catalog passes the original field names through when mapping is empty. Use different headers for distinct targets unless an explicit split step extracts fields from the same source. A blank value normally skips a field. Keep exact column names and capitalization.

~~~json
{
    "mapping": {"sku": "Part", "price": "Cost"},
    "transforms": {
        "price": [
            {"op": "decimal_comma"},
            {"op": "currency", "value": 1.1},
            {"op": "markup", "value": 25},
            {"op": "round", "value": 2}
        ]
    }
}
~~~

The example converts 10,00 to 11.00 at a fixed exchange rate and then adds 25 percent to produce 13.75. Replace the rate when your commercial terms change. See the [complete profile](examples/prices-profile.json). Steps run in sequence on one field. Up to 16 steps are allowed per mapped target.

| Operations | Arguments and behavior |
| --- | --- |
| trim, upper, lower | Remove surrounding whitespace or convert Unicode case |
| prefix, suffix, default, constant | Use a string value. Default fills blanks. Constant replaces every value. |
| replace | Supply find and value strings for literal replacement |
| map | Supply an object in value, for example {"yes":"1","no":"0"}. Unknown inputs fail validation. |
| decimal_comma, decimal_point | Parse the selected decimal separator and validate grouping |
| currency, multiply, add | Multiply by the supplied rate, multiply by a factor or add a fixed amount |
| markup, discount, margin | Use a percentage. Margin divides cost by one minus the supplied fraction. |
| buffer, floor, ceiling | Subtract a buffer down to zero, enforce a minimum or cap the result |
| round, ending_99 | Round to 0–4 decimal places or raise to the next price ending in .99 |

The calculation engine uses an allowlist of operations. It never executes expressions from the feed. Use the final rounding step to meet the four-decimal limit. Simple product text must be plain text without HTML or Magento directives. Prices, quantities and weights accept nonnegative decimal strings. Status uses 1 for enabled and 2 for disabled. Inventory availability uses 1 or 0. Do not use thousands separators without a matching transformation.

## Scheduling and workers

The schedule is an interval in minutes. Use 0 for manual operation or 15, 60, 360 or 1440. Configure Magento cron on the worker environment. Every five minutes the module checks due profiles, handles up to five pending or interrupted jobs and prunes expired reports. With the native queue enabled, Magento consumers can start jobs independently. Run commands in separate shells as needed.

~~~sh
php bin/magento kramkit:import preview 1 --queue
php bin/magento queue:consumers:start kramkit.import.run --max-messages=100
php bin/magento kramkit:import jobs
php bin/magento kramkit:import work 12
php bin/magento kramkit:import apply 1 --preview=12 --queue
php bin/magento kramkit:import pause 13
php bin/magento kramkit:import resume 13
php bin/magento kramkit:import cancel 13
~~~

For a smaller PHP startup footprint, run the bundled launcher from the Magento installation root. It invokes Magento's own consumer command for kramkit.import.run without loading the complete CLI command list. The configured broker, message handlers, area, locks and queue options stay in effect. Use the launcher in place of the corresponding consumer processes in the example above.

~~~sh
php app/code/KramKit/ProductImport/bin/consumer.php --max-messages=100
~~~

For Composer installations use vendor/kramkit/module-product-import/bin/consumer.php. Size the PHP limit from measurements on your installation. Use a bounded message count and restart workers after upgrades to refresh generated code. To process partitions concurrently, start separate consumers without the single-thread option.

Run consumers under a supervisor and configure the Magento message broker normally. Use only as many simultaneous workers as the database and indexers can support. The job table is authoritative. The queue carries an ID, and repeated consumer deliveries cannot reapply a completed job. **jobs** lists up to 100 runnable IDs. Use **history** for all recent states. A second job for an unfinished profile is rejected. Catalog jobs share one lock. Supplier jobs share a policy lock. Different profiles can proceed independently. Avoid overlapping product ownership.

The worker validates the complete file before writing. Checkpoints commit changed values, applied flags and the cursor together. The default batch size for price and stock writes is 500, configurable from 1 to 2,000. Simple products use individual write transactions. A supplier snapshot commits as one transaction. Policy decisions and the current offer set still require memory proportional to the policy. Catalog deliveries use self-contained batches up to the configured size or 2 MiB of incoming fields, whichever boundary is reached first. Keep parent and child declarations, new linked products and all scopes of the same SKU together. Existing targets may be referenced. Do not split new shared metadata definitions across batches. Revalidation occurs before every batch. Later conflicts stop the run and leave earlier committed batches visible. See [operations and migration](Studio.md).

Pause and cancellation take effect at safe checkpoints. A queued cancellation prevents execution. A paused preflight restarts validation when resumed. A paused write resumes from its committed cursor and checks the staged input and next affected values. A worker interrupted without a final result becomes eligible for automatic recovery after ten minutes without a heartbeat and release of its lock. Start a pending job explicitly with **work** if needed. A failed or partial terminal job requires reconciliation and a fresh preview. Cron skips already processed snapshots, including ones accepted before an interrupted write. Check the previous report before replacing a delivery.

## Selective reversal and sourcing

~~~sh
php bin/magento kramkit:import undo 8 --rows=2,5
php bin/magento kramkit:import apply 1 --preview=14
php bin/magento kramkit:import policy-save --file=policy.json
php bin/magento kramkit:import policies
php bin/magento kramkit:import suppliers
php bin/magento kramkit:import forecast --sku=DEMO-001 --source=default --website=1 --qty=10
~~~

Omit **--rows** to preview all applied changes in a reversible run. A selection accepts up to 5,000 positions. The new approval must reference the reversal preview. Read [recovery limits](Merchant.md) before approving. Sourcing policies use their own revision numbers. Start from the [policy template](examples/suppliers/policy.json).

## Decommissioning

Disable schedules, reconcile paused or interrupted jobs and drain the dedicated queue. Disable dependent automation before removing the module. Retain the code and a tested database backup together when reverting versions. Uninstalling or removing module tables can discard profiles, supplier snapshots, approvals, route receipts and history. Keep private inbox files only for the required retention period.
