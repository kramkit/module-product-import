# Merchant guide

## Pick the narrowest mode for the job

| Mode | Changes |
| --- | --- |
| Update existing products | Update simple products. A store view confines changes to translated text. |
| Create or update | Also create simple products with a name, price and weight. New products start disabled unless explicitly enabled. |
| Prices | Set the default base price for existing simple, virtual or downloadable SKUs. Website overrides stay in place. |
| Stock | Set physical quantities and status, apply versioned signed adjustments, review salability and manage inventory settings. |
| Catalog | Create or update all six supported types, including relationships, EAV attributes, media, pricing, websites and translated content. |
| Supplier | Replace one supplier's snapshot or apply an incremental offer delivery and recompute physical stock and retail prices under a sourcing policy. |

Use exact, case-sensitive Magento identifiers. Keep leading zeros as text in spreadsheets. Empty mapped cells normally leave values alone. A transformation that fills blanks changes this behavior. Repeating a SKU in an ordinary file is allowed only for inventory-only rows with different sources. Use Catalog for scoped records.

## Check physical stock before enabling a schedule

A source item is physical stock at one location. Salable quantity also depends on linked sources, reservations, thresholds and the Magento index. Never subtract reservations before importing physical stock. A positive quantity with an explicit out-of-stock flag can leave a product unavailable. When no flag is supplied, positive quantities default to in stock and zero defaults to out of stock.

For a single location, map quantity and choose the default source. For a multi-location supplier, map the source column explicitly and verify each code. In a complete supplier policy, a missing offer can withdraw inventory. In ordinary stock mode an omitted SKU is left unchanged. Never assign the same physical stock to multiple independent writers.

See [catalog and inventory controls](Sync.md) before enabling complete-file availability, signed adjustments, product settings or sales checks.

## Set safety limits

| Setting | Default | How it works |
| --- | --- | --- |
| max_changes | 500 | Maximum number of created or updated records |
| max_zero_stock | 50 | Maximum number of quantity changes to zero |
| max_unavailable | 50 | Maximum changes to out of stock, including positive quantities |
| max_disabled | 50 | Maximum product disables |
| max_price_change | 0 | Maximum absolute percentage difference from the previous base price. Zero turns off this check. |
| max_qty_change | 0 | Maximum absolute change in units per source item. Zero turns off this check. |
| allow_zero_price | 0 | A zero base price requires explicit permission. |
| min_rows | 1 | Minimum incoming records, before variant expansion or offer aggregation |
| max_shrink | 25 | Maximum percentage reduction against the previously accepted record count. Set 100 to allow any reduction above the minimum. |
| max_age_minutes | 0 | Maximum inbox file age. Zero turns off the limit. A freshly downloaded file can still contain old supplier data. |
| version_column | empty | Use one positive, increasing integer across every row in a delivery. Required for supplier profiles. |

Use a versioned delivery when stock can also change through fulfillment. The same version must have the same content. A versioned profile cannot silently return to unversioned files. For unversioned deliveries, the module remembers previously accepted record digests and rejects an old delivery after a different one. A schedule skips an identical processed file. A deliberate manual reapplication of the current snapshot may restore stock that was sold after receipt. Review every proposed quantity.

A renamed or missing mapped column can change prices or redirect stock. After a structure change, stop the schedule, correct the mapping and save the profile. Manually review and apply the new layout to establish the next baseline. A scheduled run cannot accept a changed header set by itself. Size and count checks cannot prove a delivery is complete. Use the expected row count and a supplier version wherever possible.

## Review, approve and recover

1. Inspect actions, exact source codes, old and new values, and total changes. By default rejected rows or breached limits block the file before writes. [Quarantine](Studio.md) can isolate individual mapping errors.
2. Apply a clean preview within 30 minutes of starting it. Each approval is single use. The worker verifies the file, profile revision, catalog plan and applicable sourcing decisions again.
3. Review the final report and allow scheduled indexers to catch up. Check the source item and storefront on the intended website. Download a CSV if a longer audit trail is needed.
4. If a run is partial or cancelled, inspect applied positions before preparing another delivery. Each committed batch stays committed. A paused job keeps its profile locked against edits.
5. To reverse eligible updates, select applied positions from one run. Review the inverse changes in a new preview and approve separately. A changed product identity, conflicting later edit or changed profile revision blocks automatic reversal. Physical quantity and availability are verified together.

Reversal covers existing values in simple-product, stock and price updates, plus eligible [catalog snapshots](Advanced.md). It does not delete new products, remove inventory sources or rewind supplier history. For such changes use a reviewed corrective feed or your tested backup process. External messages and third-party side effects require separate reconciliation.

## Access and retention

Assign view, profile management and apply rights separately. Restrict the apply role to operators trusted to schedule imports and modify sourcing policies. CLI users have filesystem-owner privileges. Do not place passwords, tokens, personal information or unnecessary supplier data in product feeds. The private inbox retains the most recent file until replaced. Reports contain full commercial values.

Cron removes up to 25 eligible finished runs older than 30 days per cycle. Retained receipts protect against replay beyond report retention. Current supplier snapshots and policies remain in storage. Monitor database growth, disk space and queue backlogs, especially when previewing large feeds.
