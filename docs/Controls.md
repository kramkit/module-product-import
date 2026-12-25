# Review and operating controls

All review tools run inside Magento. The module has no license server, paid feature flag, external inference service or telemetry exporter. External providers and any separately installed Adobe Commerce features have their own access requirements.

## Investigate changed data

Start at **System → Data Transfer → Product Import**. **Needs Review** highlights up to eight profiles whose latest activity among the last 100 visible runs needs attention. Review blocked, paused and partial runs first. The report shows the file, profile revision, actor, impact and individual changes. Follow **Explain Row** to inspect the mapping and transformation steps on the retained delivery. Use the SKU trace in **Import Operations → Evidence** to compare earlier inputs and applied rows.

1. If a delivery changes its headings, pause its workflow. Open the saved profile and select **Check Inbox Mapping**. This uses its saved revision and the current private inbox without refreshing the remote endpoint. Manage and Apply permissions are required. For a masked workflow file, inspect a local copy through **Preview File**.
2. Compare missing columns with proposed replacements. The first 20 records are a sample. Sparse keys can appear later. The editor combines header aliases, known SKUs, barcode checksums, common weight and quantity suffixes, currencies, image URLs, category names and store-default attribute option labels. It looks up at most 1,000 distinct short sample values. A content suggestion requires at least two matching observations and 80 percent of the nonblank sample for that column.
3. Use **Try** or **Map to** on a candidate, then test a sample row in the transformation editor. Confirm category paths, currencies, measurement units and decimal separators against the supplier contract. Symbols such as $ or ¥ can be ambiguous. No conversion rate is chosen automatically.
4. Save the revision, run a complete manual preview and review it before applying. The previous delivery remains the comparison baseline until acceptance. Re-save workflows that depend on the old revision. For a single rejected row, an unambiguous one- or two-place decimal comma may have a suggested correction. Clicking it edits the draft and clears confirmation. Review the separate repair preview before applying it.

The report checks up to 100 earlier trace entries to find up to 12 applied price or quantity observations for that SKU and profile. Stock history uses the same source. At least three numeric observations are required. An alert requires a change above both 4.5 median absolute deviations and the relative threshold, 25 percent for price or 75 percent for stock. These flags are advisory. The original safety limits still decide whether a run can proceed. A silent period, sparse history or an unusual seasonal pattern can affect the result.

Supplier previews distinguish a lower projected margin from a current margin below the policy floor. They count projected stockouts before the next delivery and nonpositive projected salable quantity when forecasts are available. The calculation depends on recorded demand and lead times. See [Supplier economics](Suppliers.md). Open **Supplier Fulfillment** to compare source freshness and import history with shipment performance, open deadlines, delivery exceptions and actual settled profit. Viewing sourcing links there also requires the profile viewing permission.

## Restrict operational accounts

Magento ACL remains the first check. Configure optional controls in the top-level array in `app/etc/env.php` through the store deployment process. Use database IDs from the target environment. Merge with the current configuration and preserve existing keys.

~~~php
'kramkit_import_controls' => [
    'accounts' => [
        'admin:72' => [
            'profiles' => [15, 23],
            'websites' => [2],
            'sources' => ['east'],
        ],
        'integration:8' => [
            'profiles' => [23],
            'websites' => [2],
            'sources' => ['east'],
        ],
    ],
    'dual_approval' => [15],
    'latency' => [
        'budget_ms' => 800,
        'minimum_samples' => 20,
        'sample_every' => 100,
    ],
],
~~~

Use integer profile and website IDs and exact MSI source codes. Each listed account must match the profile and website lists. A quantity mapping must use a fixed permitted default source. Leave the source column unmapped in the profile. Dynamic per-row sources, Catalog, product creation, supplier policy imports, joins, chained profiles and companion publication bindings require an unrestricted owner. Restricted operators can work with the permitted Prices, Stock and Update profiles and their authorized historical revisions. They cannot change definitions, manage connections or access the global workflow, audit, fulfillment and policy screens.

Scope selects import profiles and their declared website. Magento global prices, default-scope attributes and stock sources shared by websites still have their native scope. Keep global-write profiles out of roles requiring website isolation. Configure Magento permissions separately for system configuration, other modules and direct Magento catalog access. Accounts absent from `accounts` retain their ordinary Magento ACL. A listed empty account has no profile access. Restrict filesystem access to trusted operators. CLI and scheduled workers are system processes.

### Require two people

Set `dual_approval` to an array of critical profile IDs, or `true` for every profile. Leave the setting absent to preserve single-review behavior. Configure it before starting new jobs. Finish active writes before changing policy, clear Magento configuration caches and restart long-running consumers after a deployment.

1. Give a reviewer **View Profiles and Run Reports** and **Approve Critical Import Previews**. Open a fresh, clean preview, repair or rollback and record the first approval.
2. A different authenticated administrator with Apply access reviews the same report and submits it within the 30-minute preview lifetime. A worker verifies the recorded review, identity, revision, plan and source before writing. The preview is single use.
3. A changed file, rejected plan or expired preview needs a new review. Unattended writes to critical profiles are refused, including scheduled, workflow and trigger writes. CLI and integration principals cannot act as a second administrator. Disable obsolete automatic schedules before enrollment.

The check protects selected import writes. Separate permissions still govern supplier delivery, connection changes and global administration. A profile inventory and role review are important when granting the ability to create additional profiles.

### Audit activity

Grant **View Import Audit Trail** to authorized reviewers. **Audit Trail** lists the newest 100 authenticated module Admin requests and exchange calls per page with time in UTC, actor, operation, identifiers and request outcome. The journal omits file contents, arbitrary input values and credentials. A returned request can create a queued job or display a validation message. Inspect its run and report to establish the actual effect. Requests stopped before module dispatch can appear only in Magento or infrastructure logs. CLI and cron execution use job history. Journal entries remain in the Magento database until the merchant archives or removes them under its retention policy.

## Control storefront load

The optional latency sampler measures a fraction of frontend GET requests that reach Magento's front controller. An edge-cache hit that bypasses Magento is outside this sample. The example measures about one request in 100. Use the store's own measured traffic to set a budget. No URLs, customer IDs or session identifiers are stored. The minute buckets contain sample counts and aggregate time. Old buckets are pruned opportunistically on sampled requests.

The import dashboard shows the mean for the current and previous two UTC minute buckets. When the minimum sample count is reached and the average exceeds the budget, coordinators pause at checkpoints. Queue partitions also check the budget before a new transaction. A running transaction can finish first. Checks are spaced by five seconds per process. Review the report, traffic and index backlog, then resume the paused job when healthy. Previously committed batches remain committed. Remove `latency` to disable measurement. The signal indicates high latency during import activity and cannot establish its cause on its own.

## Large files and recovery

With two to eight workers on a Prices or Stock profile, the CLI coordinator can send independent pages to local PHP validation processes. They validate mapping and values in parallel, preserve input order and have no database role. The coordinator reads the original file, evaluates filters, checks duplicates and Magento state, computes the approval digest and stages reports. Web requests and hosts without `proc_open` use the sequential validation path. Validation processes inherit the coordinator's PHP memory limit. Queue consumers handle write partitions separately and need their own limits. See [measuring and sizing workers](Verification.md).

Full and incremental supplier imports spool normalized offers to private temporary storage. Decisions use pages of at most 500 target SKUs. Publishing the offer history and applying the supplier group share a transaction. The crosswalk, lookup offsets, stock state and pool caps still grow with the catalog. Legacy embedded snapshots can require a full decode. Size disk and PHP memory for real policies. The rollback guide covers [website and relationship conflicts](Advanced.md). Never remove a source file, state table or private snapshot to clear an unfinished run.
