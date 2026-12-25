# Migration, comparison and recovery

## A working demo

On an isolated Magento installation, follow the [first command-line run](Integration.md) using the two sample products. They should appear as disabled simple products after approval. Inspect their individual history before enabling any schedule.

~~~sh
php bin/magento kramkit:import templates
php bin/magento kramkit:import template --template=net-margin
php bin/magento kramkit:import trace --sku=DEMO-001
php bin/magento kramkit:import explain 8 --position=1
php bin/magento kramkit:import export 1 > /private/location/catalog.json
php bin/magento kramkit:import inspect --file=/private/location/catalog.json
~~~

The [template library](examples/templates.json) contains 150 profiles paired with sample source records. Start with the profile object and replace the demonstration filename, SKU, scope and rates. Templates assume the named attributes and existing SKUs are present. Configure your own warehouse, website and product data. Check the exact result in the sample preview. Review the change limit and sample format for your selected workflow. For an existing profile use [Generate Example CSV](Samples.md).

Use a local, access-controlled directory for exported settings. An export disconnects automation, remote connections and companion bindings. Review the website, store, supplier policy and secondary inbox IDs on the destination. A profile can contain commercial terms and product data. Only transfer files with authorization.

## Bring an existing mapping

Accept a plain module profile, an exported kramkit.import/1 object, or a JSON profile using explicit source and target column pairs. The following setup compares the retail list price while leaving the sale column unused.

~~~json
{
    "name": "Replacement price feed",
    "filename": "candidate.csv",
    "mode": "prices",
    "shadow_days": 7,
    "columns": [
        {"source": "SKU", "target": "sku"},
        {"source": "RRP", "target": "price"}
    ]
}
~~~

~~~sh
php bin/magento kramkit:import inspect --file=candidate.json
php bin/magento kramkit:import migrate --file=candidate.json
php bin/magento kramkit:import compare 5
php bin/magento kramkit:import cutover 5 --reviewed=72
~~~

Inspection has no side effects. It identifies incompatible keys, duplicate or omitted mappings and disconnected settings. It does not execute scripts or translate proprietary workflows. Recreate unsupported behavior with explicit column mappings and transformations. Migration creates a separate, unscheduled shadow profile. Choose a new filename and configure any required connection and schedule before beginning the observation period. Map every intended price field explicitly. Use the same verified input as the incumbent integration, keeping its credentials and files separate.

Shadow runs compare the candidate to actual Magento values. They write private reports and snapshots, without updating the catalog, accepted offers, purchase orders or companions. To measure parity with the incumbent, complete its current import first. Compare exact SKU, source, price, availability, selected supplier, margin warnings and the number of differing records. A comparison can succeed while proposing different values. Investigate every unexpected change.

Keep 7 to 30 consecutive UTC dates of comparisons for one revision. The last run on each date must be a successful comparison with no quarantines. Review the latest report within 30 minutes of cutover. Pause the incumbent writer separately and ensure its pending deliveries have drained. Confirm cutover for that exact comparison. Activation saves a new profile revision. It does not apply the comparison, disable any other extension or enable a disabled schedule. Preview and verify the first live delivery. Pause this profile and restore the previous integration if the results differ from the approved expectations.

## Version profiles

~~~sh
php bin/magento kramkit:import versions 5
php bin/magento kramkit:import versions 5 --revision=2
php bin/magento kramkit:import clone 5 --name="Second warehouse" --filename=second.csv
php bin/magento kramkit:import restore-profile 5 --revision=2 --current=6
~~~

Restore saves a new revision, retains the current inbox filename and disconnects automation. A shadow profile remains in shadow mode. A profile inherited from 2.0 has no historical versions until its first new save. Previous accepted delivery guards remain in force.

## Correct individual rejects

For an eligible completed run, open **Review Quarantine** and expand **Edit Rejected Row**. Edit the wrong values, confirm the correction and preview it. To correct several records together, upload a UTF-8 comma-separated file in the same panel. Use the original report numbers in _row plus only the columns to change. For example, a supplier may have sent an invalid amount on row 7.

~~~csv
_row,Amount
7,24.50
~~~

~~~sh
php bin/magento kramkit:import repair 82 --file=/private/location/corrections.csv
~~~

The partial correction path keeps the original inbox file, version and accepted rows intact. It records the corrections with the new run. Apply the reviewed preview separately. Use the latest completed run of the same profile revision, up to 1,000 rejected records and 4 MiB of combined corrections. Direct SKU and source fields must stay unchanged. Use a new full preview if the inbox changed, the profile joins another file or product or warehouse identity depends on transformations. Access to raw rejected records and saved corrections should be restricted.

## Match and enrich

For product IDs, composite keys and creation with separate SKU and identity fields, see [catalog and inventory controls](Sync.md). For a single-attribute update, the SKU target can receive a barcode, supplier part number or custom identifier. Set the profile identifier to the global text attribute code, such as ean, gtin or mpn. The attribute must store a varchar. Treat the input as case-sensitive text. Every value must match exactly one existing product in the default scope. The write rechecks identity. Use Magento SKU for new products, linked-product references, variation creation and supplier crosswalks.

To enrich a primary file from another local profile on the same website, enable PDO SQLite and configure a join. The secondary file is indexed on temporary disk. Require each key once in the secondary file. Key matching trims whitespace and preserves case and leading zeros.

~~~json
{"profile_id":2,"left":"Item","right":"Code","prefix":"aux_","required":1}
~~~

A secondary column named Cost is now available as aux_Cost. Map it to price or reference it in a rule. A duplicate key, missing required key, overlapping field name or replaced input prevents approval. An optional unmatched row leaves secondary fields absent. For store-specific rules use separate scoped profiles and inbox filenames. A store-view text update leaves global prices and quantities unchanged.

## Decisions and recovery

Check the report impact for unavailable items, disabled items, price movements and supplier changes. Price movements of at least 50 percent, a drop to zero quantity or a fivefold quantity increase are flagged for review. These warnings are independent of hard profile limits. Set explicit price and quantity limits before unattended operation. Inspect the trace for a specific record to see transformation steps and proposed values. Supplier rows carry the sourcing decision instead. Searching history by exact SKU returns newest records first.

Each run takes private read-only copies in var/kramkit_import_archive, including the secondary file. The module checks the current inbox again before accepting a preview. A resumed write uses staged data, even after the inbox receives a later delivery. Restrict access to the filesystem owner. Keep the archive and database on a shared private volume accessible to every worker, plan disk capacity for every run and include them in backup and retention policies. The files are ordinary read-only files, so the filesystem owner can still alter them. Run history and input archives expire after 30 days through cron. Profile versions, accepted digests, trigger receipts and supplier history are separate durable records.

Turn on skip_invalid only for independent update, upsert, price or stock records. Mapping errors can then be quarantined. Identity conflicts, duplicate valid targets, group dependencies, structural errors and guard violations still block the run. To use a full replacement, check rejected data using the report, replace the complete delivery in the same order and correct only the rejected records. Use a new sequential version for versioned deliveries. A changed SKU or new change to an already accepted row requires a new full preview. Repair requires the latest accepted run and its original revision.

~~~sh
php bin/magento kramkit:import rejected 82 --page=1
php bin/magento kramkit:import repair 82
php bin/magento kramkit:import apply 5 --preview=83
~~~

## Scheduled operation and authenticated triggers

Use Magento access control to give a dedicated integration only the Trigger Configured Imports permission. Configure the deployment connection and enable trigger_enabled on the chosen profiles. POST over HTTPS to /rest/V1/kramkit/import/5/trigger using Magento integration authentication and a JSON body such as {"eventId":"warehouse-2026-12-01-0007"}. Send a stable delivery ID with 1–120 alphanumeric characters, periods, underscores or hyphens, starting with an alphanumeric character. Repeated event IDs return the original run ID. Access applies to all trigger-enabled profiles. The endpoint accepts no file contents, URLs, target values or approval. A manual profile queues a preview. Scheduled profiles use the same automatic checks as cron. Shadow profiles stay read-only.

Use after_profile_id to enqueue a scheduled profile on the same website after a completed delivery. A failed, cancelled, partially written, quarantined or shadow delivery cannot start the next profile. Independent schedules still run. Keep chains acyclic and within twelve profiles. Check Admin notifications for blocked chains.

For prices and physical quantities set workers from 1 to 8 and start enough separate Magento queue consumers. One consumer per independent partition can help on hosts with spare database capacity. If no broker worker picks up a partition, the coordinator drains it. Database checkpoints mark applied positions and advance partition cursors atomically. Duplicate messages cannot repeat committed positions. Stock and price batches retry deadlocks and lock waits at most three times after rollback. Failed catalog changes need a reviewed recovery. Adaptive mode reduces the batch size and pauses briefly on slow writes, high host load or allocator pressure. Tune against your own storefront and indexer latency.

## Pilot checklist

Pilot a representative mix of at least ten willing stores before making market-wide performance claims. Record the Magento and PHP versions, SKU count, number of warehouses, delivery sizes, staff time to the first clean preview, first correct application, price and stock discrepancies, rollback duration, index lag, blocked deliveries, allocation conflicts and peak memory. Keep real inputs, store identities and order details out of public packages. Use the [verification guide](Verification.md) for baseline conditions.
