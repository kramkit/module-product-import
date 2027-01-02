# Release history

## 4.0.1-rc.1

Use local JSON profiles up to 2 MiB in the command line and CSV correction files up to 4 MiB in Admin. The importer checks the data as it reads.

Use the normal Magento deployment process and clean the affected caches. Verify this prerelease in staging.

## 4.0.0

- Run parallel price and stock validation from the CLI, stage supplier offers on disk and evaluate groups in SKU batches. Retain ordered validation and recheck approval before applying changes.
- Restrict operational accounts by profile, website and inventory source. Require a separate reviewer for selected profiles. Record Admin and exchange activity, sample storefront response times and pause imports at checkpoints.
- Add guarded reversal for standalone website assignments. Review the [operating limits](docs/Controls.md) and [test results](docs/Verification.md) before enabling automation.
- Keep every module feature under MIT. The following development milestones are included in this build.

### 3.7 · Review assistance

- Inspect file contents and changed headers, try candidate mappings and review suggested corrections. Flag unusual prices and quantities against recent history. Estimate margin and shortage exposure before applying offers.

### 3.6 · Supplier operations

- Configure purchase order delivery over HTTPS, SFTP and email. Accept supplier responses and tracking through a purchase-specific portal or callback. Generate documents, monitor deadlines, compare supplier performance and record settlement costs.

### 3.5 · Catalog exchange

- Manage profiles, stage deliveries, review reports and control jobs over REST. Convert XML and four migration formats. Pull supported ERP and PIM endpoints, exchange with Product Feed and optionally assign reviewed SKUs to Shared Catalog.

### 3.4 · Workflow automation

- Arrange profile steps, schedule in UTC, process multiple files or the newest match, archive completed inputs and retry eligible failures. Track integration health and send opt-in alerts.

## 3.3.0

- Apply versioned signed stock movements, compare physical inventory, detect later Magento orders and shipments, preview estimated salable quantity and manage product stock settings.
- Accept incremental offers with predecessor checks, withdrawals and independent expiration. Assign warehouse routes by SKU inside one sourcing policy.
- Upgrade the offer schema with nullable observation metadata. Existing suppliers retain full delivery mode.

## 3.2.0

- Match entity IDs and composite identifiers. Create unmatched Catalog products with explicit custom identifiers and a proposed SKU.
- Group related catalog rows, map up to 512 fields and support controlled attribute clearing, relationship synchronization and gallery visibility.
- Track manual edits and manage missing and returning products using a declared full delivery count.

## 3.1.0

- Add an encrypted supplier connection manager, saved connection tests and visual sourcing policy editing.
- Search 150 starter profiles, generate a sample from a saved profile, combine source filters and correct rejected rows without replacing the full file.

## 3.0.1

- Start Magento’s import queue consumer directly with a smaller memory footprint.
- Read complete unquoted CSV and TSV rows in blocks. Preserve quote, encoding and size validation for complex records.
- Batch updates to locked existing Magento prices and source quantities, preserving Magento service validation, indexing and cache handling. Support a deployment switch for customized stores.
- Limit inventory reads to the requested warehouses and products. Check potential cross-batch duplicates against stored keys.
- Keep read-only reports separate from write instructions. Group adjacent stock previews by SKU and retain independent line numbers, history and CSV output.
- Read selected rollback positions directly and load only work data during price and stock writes.

## 3.0.0

- Preserve private delivery snapshots and profile revisions. Add shadow comparisons, reviewed cutover, portable profiles and 38 editable templates.
- Preview rule steps, resolve ambiguous columns, combine and split fields, build conditional transformations, join two inboxes and match exact global product identifiers.
- Show SKU history, price and availability outliers, supplier changes and margins at risk. Isolate invalid independent rows and preview corrected files.
- Stage bounded catalog batches, sanitize optional HTML, handle product custom options, deduplicate media, allow approved HTTPS image hosts and preview reversible catalog changes.
- Add paginated REST and GraphQL, configured SOAP reads, cloud drive downloads, token renewal, authenticated triggers, chained profiles, adaptive pacing and concurrent price and stock partitions.
- Compare landed costs, reliability, geographic eligibility and demand. Retain versioned offer history and reduce stale stock without waiting for the next feed.
- Add opt-in supplier allocation, local purchase orders, acknowledgements, rejection and rerouting, partial shipment and tracking, cancellation, reconciliation and estimated profitability.

## 2.0.0

- Add multi-supplier policies, SKU and EAN crosswalks, shared stock pools, stock buffers, margin rules, delivery priorities, outage handling and salable quantity forecasts.
- Support configurable products with generated variants, virtual, grouped, bundle and downloadable products, EAV setup, media, scoped catalog data, links and advanced pricing.
- Add a guided file sample, suggested mappings, reusable calculation rules, spreadsheet and archive readers, nested data and deployment-controlled transports.
- Stream supplier files, stage reports in the database and run checkpointed jobs using cron, CLI or Magento message queues.
- Protect approvals with version, structure, size and availability checks. Add full change history, selective reversal, critical Admin notifications and optional KramKit integrations.
- Preserve 1.0 profile settings and import history. Re-preview old deliveries before applying.

## 1.0.0

- Create simple products and update existing product data, default prices and Magento Inventory source items.
- Read CSV, XML and JSON supplier files using saved field mappings.
- Add whole-file validation, change limits, one-use previews, record-level progress and downloadable reports.
- Provide separate Admin permissions, local file uploads, CLI operations and optional interval schedules with snapshot checks.
