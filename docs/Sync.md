# Catalog and inventory controls

New profiles use absolute quantities and keep omitted products. Enable each control deliberately in a staging profile. Review the input, proposed changes, warning counts and rollback coverage before scheduling.

## Filter the supplier file

In **Mapping → Filter Source Rows**, choose **All conditions (AND)** or **Any condition (OR)**. A group can use the other operator. For example, require the approval column to be YES and accept either warehouse A or warehouse B.

~~~json
{
  "filters": {
    "match": "all",
    "rules": [
      {"field": "Approved", "op": "eq", "value": "YES"},
      {"match": "any", "rules": [
        {"field": "Warehouse", "op": "eq", "value": "A"},
        {"field": "Warehouse", "op": "eq", "value": "B"}
      ]}
    ]
  }
}
~~~

Filters see trimmed primary and joined values before transformations. Text comparisons are case-sensitive. Use eq, ne, contains, prefix, suffix, empty, filled, lt, le, gt or ge. A numeric comparison requires a finite number. Each group supports up to twelve rules. One nested level is supported. The report counts filtered records and retains original input positions. A missing evaluated column, zero accepted records or a breach of the selected-row minimum blocks the job. Use separate profiles for quarantine, adjustments, Supplier mode and complete-delivery availability.

## Identify the product

| Profile setup | Input and behavior |
| --- | --- |
| Default sku | Supply the exact Magento SKU. |
| entity_id | Map the positive Magento product ID column to SKU. Use only IDs from this installation. |
| ean, gtin, mpn or another global text attribute | Map its exact value to SKU for an update. Preserve leading zeros. The attribute must already exist and use varchar storage. |
| Catalog with brand_ref+mpn | Supply separate sku, brand_ref and mpn columns. Combine two or three distinct global text attributes. A match uses every value together. |
| Catalog with Create unmatched products | Supply a separate proposed sku, all selected custom text attributes and all required product data. A unique existing match keeps its Magento SKU. Unmatched identities create a product using the supplied SKU. |

The importer rejects ambiguity, conflicting existing SKUs and duplicate proposals. The write checks identity again. Magento entity IDs cannot be used for creation. Keep Magento SKU for family relationships and generated variations.

## Group dependent Catalog records

Map up to 512 fields. Delimited text, nested files and workbooks still have per-value and format-specific limits. Enable **Keep related Catalog records together** with SKU matching and PDO SQLite. The importer uses a private temporary database to group store views, parent references, related links, configurable children, grouped selections and bundle SKU references. Record numbers still refer to the original input.

A linked family may exceed the configured batch size. A processing page is limited to 2,000 input rows and 16 MiB of mapped data. Generated variants have separate limits. Reserve temporary disk space and memory for the largest family. See [catalog operations](Advanced.md) for explicit clears, category and website membership and configurable options. Use [gallery synchronization](Media.md) to hide discontinued images.

## Keep manual edits

In **Update**, **Create or update** or **Prices**, enable **Preserve manual product edits**. Include only the product fields the supplier should maintain in the mapping. The first approved delivery establishes values for that profile, SKU and store view, including unchanged values. On later deliveries the module compares each proposed product field with the last accepted value and the current Magento value. When the current value diverges, the manual value stays and the row lists the protected fields. Independent fields can still change. When Magento and the feed agree again, the supplier can resume updating that field.

Use a separate profile for each owner. The first delivery has no earlier evidence of manual edits, so review it closely. This policy covers the mapped standard product fields and base price. It does not claim ownership of inventory, relationships, custom EAV fields or changes by other modules.

## Disable missing products and restore returns

Use an unfiltered, versioned full delivery of simple products in global Update or Create or update mode. Map SKU and the values to import. Leave product status unmapped. Enter the count column in **Complete Delivery Count Column**, and the separate sequence column in **Snapshot Version Column**. Set maximum delivery shrink and maximum product disables conservatively.

~~~csv
sku,price,delivery,expected_rows
A,19.50,101,2
B,23.90,101,2
~~~

The first successful delivery enrolls its products. On the next complete delivery, the total must equal the same count repeated on every input row. A file truncated to one row while declaring two is blocked. When a later approved one-row file declares one and includes only A, the importer proposes disabling B, subject to the configured limits. With the default 25 percent shrink limit this particular reduction needs operator review. On a subsequent return only a product disabled by this profile is re-enabled. A product already disabled when first omitted stays disabled. Reversing a status transition updates tracking in the same checkpoint.

The count must come from an independent supplier manifest. A supplier that miscounts an incomplete export can still produce a plausible file. Keep one SKU per managed product, retain the profile identity, never switch a lifecycle profile to another supplier, and reconcile partial runs before submitting the next version.

## Apply signed stock movements

Choose **Stock → Apply Signed Adjustments** under the safeguards. Set an increasing positive operation number on every record in a delivery. Keep the operation ID separate from the quantity. For example, receive five units in one warehouse and record three damaged units in another.

~~~json
{
  "name": "Warehouse movements",
  "mode": "stock",
  "filename": "movements.csv",
  "stock_operation": "adjust",
  "version_column": "movement",
  "mapping": {"sku":"sku","qty":"delta","source_code":"warehouse","expected_qty":"prior"}
}
~~~

~~~csv
sku,warehouse,prior,delta,movement
A,east,10,+5,402
A,west,7,-3,402
~~~

The preview proposes 15 and 4 physical units. Each SKU and source pair must already exist and appear once. The result must be nonnegative with up to four decimal places. Review stock status as well. Supply is_in_stock explicitly to control the availability flag.

The operation number is a positive integer up to 18 digits, scoped to the profile. The checkpoint transaction accepts the version before writing pages. A retry cannot apply that number twice, even after an undo. Resume an interrupted job from its saved position. After cancellation, reconcile committed rows and send only outstanding movements under a new version. Never duplicate the same movement across profiles. Adjustments disallow quarantine and filtering. Changes in movement count do not trigger the full-snapshot shrink check.

## Detect stock drift and newer sales

An absolute stock preview counts physical quantity differences and shows the current and requested values per source. For ongoing monitoring, schedule a shadow profile. Its reports compare incoming quantities without changing Magento. Add either or both optional columns for stronger checks.

| Stock mapping | Effect |
| --- | --- |
| expected_qty | Require an exact match with the previous physical source quantity observed by the ERP. |
| snapshot_at | Supply Unix seconds in UTC from the original export. An order or shipment recorded at or after that time for this product blocks the row across all channels. |

A mapped check is mandatory on every row. The importer repeats the checks during approval and when reloading affected products under the write transaction. It rejects stale data instead of estimating how to compensate for a sale. Activity detection uses Magento order and shipment item product IDs. It can conservatively flag cancelled orders and sales from another warehouse. External transactions not yet visible to Magento need coordination at the ERP. Keep clocks synchronized and use the expected quantity check for non-sales stock movements.

Enable **Estimate salable stock** for one proposed warehouse per SKU in a Stock delivery. Review the website, linked and enabled sources, reservations, threshold, current index and projected quantity. The forecast is an estimate at review time. A concurrent order, a different stock configuration or a delayed index can change checkout availability. Use Magento physical quantities as supplied. Never deduct the reservation balance from a warehouse delivery.

## Product inventory settings

Stock profiles can map settings with or without quantity. Enter one settings row per SKU. Product-level settings are shared across sources in this Magento implementation. The module locks the existing Magento stock configuration and writes only the selected values and inheritance flags. It refreshes the stock registry and requests stock reindexing. A settings-only change preserves physical stock and source status. Extensions relying exclusively on a legacy stock-item save event should verify this workflow on staging.

| Field | Accepted values |
| --- | --- |
| backorders | 0 disables backorders, 1 allows them, 2 allows them and notifies the customer |
| min_qty | Out-of-stock threshold, including negative values for a backorder allowance |
| min_sale_qty, max_sale_qty | Positive minimum and maximum cart quantities |
| enable_qty_increments | 1 enables increments, 0 disables them |
| qty_increments | Positive quantity step |

Use the literal default to inherit the Magento setting. A blank cell leaves the setting alone. The preview checks effective cart quantities for assigned store views and customer groups. A later manual override can block an undo. Check simple, configurable and cart behavior on the actual website after indexing.

For supplier offer deltas, source routes, per-offer expiry and correction history, see [sourcing policies](Suppliers.md). A supplier offer is a versioned observation. A signed stock movement applies once to an existing physical source.
