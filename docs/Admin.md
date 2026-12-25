# Product Import Admin guide

Open **System → Data Transfer → Product Import** in Magento Admin. Product Import includes the profile wizard, supplier sourcing, history, reports and background job controls.

## Create an import profile

1. Select **New Profile**. Set the name, inbox filename, website and import mode. Use a store view for localized text updates or as the default scope for Catalog Import. Catalog source rows can include a `store_view_code`.
2. Choose a **Sample File**, then select **Preview File**. The wizard reads up to 20 records through the import parser and identifies the format, delimiter and a unique JSON or XML record path where possible. When several paths or delimiters fit, choose one explicitly and preview again. Enter the record path for nested JSON files larger than 1 MiB. The sample stays outside the import inbox, and previewing it creates no import run.
3. Open **Mapping**. **Use Template** selects a mode. **Fill Suggested Columns** fills empty mappings from the sample. Drag a detected column onto a destination, select it in the source field or type its exact name. Review every flagged mapping before scheduling. If a price feed has both **RRP** and **Sale Price**, choose the base price source explicitly. Catalog Import can map **Sale Price** to `special_price`, recognized category headers to `categories`, and known product attributes by code or label. Leave Catalog mapping empty to import original Magento fields, or include SKU and every field you intend to import. Use **Add Magento Field** for custom or specialized fields such as `generate_variations`.
4. Open **Transformations** to add, edit, reorder or remove steps. Select a sample row to see the source, inputs and outputs for executed steps, the selected condition branch, the proposed value and validation errors. Expand **Transformation JSON** to edit the same ordered rules as JSON. Use **Run Preview** after saving for the complete file and Magento validation.
5. Review **Safeguards**. Choose limits for changed rows, price and quantity deltas, out-of-stock transitions, disables, delivery size, file age and delivery shrinkage. Independent price, inventory and product updates can quarantine invalid rows. Price and inventory profiles can use multiple workers. Apply Imports permission enables scheduling, connection aliases, supplier policy settings and optional integrations.
6. Select **Save Profile**. Publish the complete file through **Upload Inbox File**, place it in the private import inbox, or use the configured remote connection. A sample upload is scoped to onboarding. A saved scheduled profile may apply validated changes automatically.

Supported sources include CSV, TSV, XML, JSON, XLSX, ODS, ZIP and gzip. Use the [merchant guide](Merchant.md) for catalog formats, private sources and connection configuration.

### Build and test a rule

- For a supplier price such as `12,40`, select **Parse Decimal Comma**, add the fixed exchange rate and markup, then **Round to Decimal Places**.
- For a product update whose pricing varies by market, select **If / Else**, enter `Market` as the condition source and choose **Equals** with `DE`. Add an adjustment to **Then**, and leave **Else** empty if the current value should pass through. An empty condition source evaluates the current value in the rule sequence.
- With **Combine Source Fields**, select a separator and one or more exact source columns. The rule joins nonblank values in order. With **Extract a Segment**, enter a separator and the segment number starting at 1. To use several parts of one column, map it to multiple targets and add a split rule to the targets that need it.
- Use **Look Up a Value** to translate supplier labels to Magento values, such as `Kitchen` to `Home/Kitchen`. Choose how to handle a missing match. For an existing text, dropdown or multiselect attribute, confirm the proposed values against the intended Magento attribute set and options. For categories, verify the slash-separated path under the website root.
- **Calculate with a Source Field** uses the current value and a second source column. Both must be decimals with a point. Normalize the current value first when needed. Source-column references read the original row, so they do not depend on the order of other destinations.

For updates by a unique Magento product text attribute, set **Product Identifier Attribute** and map the supplier's lookup column to the **SKU** destination. If **Join a Second File** is configured, use the prefixed secondary column names in mappings and rules. A local sample uses the single uploaded file. Run Preview against the configured inbox files to check joined values.

## Review and run jobs

- Open the saved profile and select **Run Preview**. The report shows planned changes, field differences, errors and the profile revision. Approve a clean preview within 30 minutes of its submission by checking the confirmation and selecting **Apply Import**. Apply revalidates the approved plan against the profile, file and Magento state.
- Choose **Queue in Background** for long previews, imports and rollbacks. Ensure the Magento cron or configured queue consumer is running. Use **Import History** and **Refresh Progress** to monitor status, rows checked, checkpoint progress and last activity.
- Open the report to pause, resume or cancel an active job. A running job stops at a safe checkpoint. Cancellation leaves committed changes in place. Use the report to review them.
- Reports load up to 50 rows per page. Use **Download CSV Report** to save the complete report with source, differences, issues, applied state and supplier decisions.

## Preview a selective rollback

Open the finished run at its original profile revision. Choose individual applied updates using the row checkboxes or enter comma-separated row numbers from any report page. Select **Run Rollback Preview**. Review the resulting rollback preview and its conflicts before confirming **Apply Rollback**.

Rollback is available for supported product, price and inventory updates and eligible [catalog changes](Advanced.md) with retained before-and-after history. A conflicting later update blocks the rollback. New products and unsupported fields require separate review. To correct a supplier snapshot, use a new version through [Import Operations](Operations.md).

## Manage suppliers

Open **Supplier Sourcing**. The policy list provides the ID for each supplier profile. Create a policy with the visual editor. Select a website and primary source, then add suppliers, delivery modes, SKU or EAN matches and warehouse routes. The advanced editor accepts the same settings as JSON. Open an existing policy to edit its latest revision. Set a supplier's `enabled` value to `false` to retain its accepted history and exclude its offers. The policy editor rejects a stale revision if another operator saves first.

Use **Supplier Health** to check the last accepted version, snapshot freshness, outage end, physical pool, buffer and number of offers. Use **Estimate Salable Quantity** to test a source quantity against a website's stock, linked sources, reservations and threshold. A supplier preview also shows the winning offer, considered physical pools, excluded offers and the current and projected salable quantities for each evaluated SKU.

See [Supplier sourcing](Suppliers.md) for matching and pricing rules, policy scope, example files and forecast assumptions.

## Choose advanced behavior

Use **Mapping → Filter Source Rows** for AND and OR conditions. Under **Safeguards → Catalog and Stock Controls**, review the optional identity, availability, field protection, grouping, adjustment and forecast settings. See [catalog and inventory controls](Sync.md) for the required source columns and the meaning of each report count.

## Admin permissions

- **Manage Supplier Connections** grants access to the [connection manager](Connections.md), including saved access tests and credential rotation.

- **View Profiles and Run Reports** opens saved profiles, job history, CSV reports, sourcing policies, supplier health and read-only stock forecasts.
- **Manage Profiles, Upload Files and Preview** enables local samples, editing local profiles, inbox uploads and synchronous previews.
- **Apply Imports and Manage Scheduled Imports** enables applying approvals, selective rollback, background execution and job controls, connected or scheduled profile configuration and sourcing policy saves. Grant View and Manage alongside Apply for operators who need the complete workflow.
- **Trigger Configured Imports** lets a dedicated integration enqueue deliveries for every explicitly enabled profile. Follow the [trigger setup](Studio.md) before granting it.
- **Manage Supplier Fulfillment** grants access to the [fulfillment workspace](Fulfillment.md) alongside View. Grant Apply as well for allocation, dispatch, response processing and stock reconciliation.
