# Import Operations

In Magento Admin, open **System → Data Transfer → Product Import → Import Operations**. Use the profile list for source files, mappings and dry runs. Use Import Operations for portable settings, run evidence, supplier snapshot history and fulfillment.

## Profile Library

1. Search by template name or code and open a starter template. Review its source columns and download the sample CSV. Use an existing product identifier and a dedicated file name when testing against a live catalog.
2. Load a template into **Profile JSON**, paste a portable export or enter a KramKit profile object. To map explicit pairs, supply a `columns` array with `source` and `target` keys instead of `mapping`.
3. Select **Inspect Compatibility**. Resolve every issue in the report. Confirm the website, store view, sourcing policy and other scope values on the destination installation.
4. Select **Create Shadow Profile**. Upload the matching source in **Profile Settings** and run a dry run before enabling live imports.

Select **Generate Example CSV** for a [fictional source row](Samples.md) based on the selected revision. Select a profile to export its current or historical settings as `kramkit.import/1` JSON. Choose a descriptive name and a unique inbox filename for a clone. Restoring an earlier profile revision saves a new revision with the existing filename and checks that the current revision is still the one you reviewed. Portable exports, clones and restores disconnect automatic schedules and deployment bindings. Check the local configuration before enabling them again.

## Run Evidence

- **Daily Comparisons** shows the latest finished run per UTC day for the selected profile revision. Open each run to review impact and row warnings. A shadow profile can go live after its required clean comparison period and a successful latest comparison within 30 minutes. Use **Enable Live Imports** after reviewing that comparison.
- **Trace a SKU** shows recent rows for an exact SKU. Use **Before Run ID** to look further back. **Explain Row** in the report opens the saved mapping, rules and available transformation evidence for that row.
- **Review Quarantine** shows the rows set aside for correction. For an eligible completed run, [edit one row or upload a partial CSV](Studio.md). For a whole-file correction, upload a corrected file under the profile’s existing filename and select **Preview Corrected File**. Keep the original row count, order and SKUs. Change only quarantined rows. Review the new preview before applying it.
- **Preview a Rollback** on an eligible run starts a separate preview for selected applied updates. Review the proposed values before approving it.

## Supplier Snapshots

Select the sourcing policy and enter its configured supplier code. **Snapshot Cost History** shows accepted versions and changes. **Historical Offers** shows the recorded quantities and costs for one version. Use **Before Version** or **Offer Page** to continue browsing.

**Prepare a Correction** exports a complete historical snapshot with a new version that must be above the current version. Arrange its fields to match the supplier profile and submit it through the normal preview and approval flow. Keep the complete snapshot intact, including explicit zero quantities. **Reevaluate Sourcing** refreshes eligible sourcing decisions for the selected policy.

## Supplier Fulfillment

- **Profitability & Stockout Forecast** reports estimated revenue, landed cost and profit for shipped supplier units in order currency. A destination country limits the forecast’s eligible supply. The projection uses observed demand and leaves the stockout date unavailable where demand or supply evidence is insufficient.
- **Allocate Supplier Stock** takes the Magento order entity ID and can reserve eligible supplier units and queue purchase orders.
- **Dispatch Purchase Orders** publishes queued purchase and cancellation messages for the selected website and supplier to the configured private outbox.
- **Import Supplier Response** reads the named JSON file from the configured private supplier inbox. Verify the event against the intended purchase before applying it.
- **Reconcile Shipped Stock** uses the website, supplier, purchase reference, purchase line ID, cumulative quantity and stock evidence. Use a stable reference to the evidence that the shipped units are accounted for in the supplier’s published inventory.

The workspace requires **View Profiles and Run Reports**. Profile and sourcing changes also require **Manage Profiles, Upload Files and Preview** and **Apply Imports and Manage Scheduled Imports**. Fulfillment requires **Manage Supplier Fulfillment** and its write operations also require **Apply Imports and Manage Scheduled Imports**.

See [Supplier Sourcing](Suppliers.md), [Supplier Fulfillment](Fulfillment.md), and [Admin guide](Admin.md) for setup and operational requirements.
