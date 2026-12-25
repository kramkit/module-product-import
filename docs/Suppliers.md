# Supplier sourcing

A sourcing policy combines supplier deliveries into a proposed Magento base price and an absolute MSI quantity for each existing product. A policy serves one website. It can manage multiple inventory sources and publishes each SKU's full managed quantity to one assigned source. Magento applies its own stock rules and reservations at checkout.

## Set up a sourcing policy

1. Choose a storefront website and dedicated enabled Magento inventory sources linked to its stock. Use distinct pool codes for independent warehouses. Give all supplier routes to the same physical units the same pool code. Keep manual inventory imports and unrelated products off the managed sources.
2. Save a policy using the [policy example](examples/suppliers/policy.json). Set `website_id` and `source_code` to the website and primary MSI source. Supplier updates write the admin base price. A Magento SKU and an MSI source each belong to one sourcing policy. The website and primary source stay fixed after the first accepted delivery.
3. Set a lowercase supplier `code` and map supplier SKU or EAN to exact Magento SKU in `crosswalk`. Supplier SKU comparisons preserve case. Use eight- or thirteen-digit EAN strings. When a row provides several identifiers, they must agree with the crosswalk. A supplied Magento SKU verifies the target.
4. Use the [profile example](examples/suppliers/profile.json) to create a profile in Supplier mode. Set `policy_id`, `supplier`, `website_id` and `default_source` to match, choose the right `filename`, and leave `store_id` at `0`. Map `supplier_sku` or `ean`, `cost`, `qty`, `lead_days` and `version`. Cost is positive and quantity is nonnegative, both with up to four decimal places. Lead time is a whole number of days, including zero for immediate availability.
5. Preview each delivery. Review rows with supplier switches, the proposed source, quantity and price, excluded offers, the stock forecast and the profile's limits before applying it. Watch the supplier freshness view for stale snapshots and active outages.

## Delivery modes

Each supplier's `snapshot_mode` defaults to `full`. A full delivery replaces that supplier's previous offer list. Omitted offers are withdrawn. A row with zero quantity explicitly reports that an offer is out of stock.

Set `snapshot_mode` to `incremental` when a supplier delivers only changes. Map `base_version` and `operation` in the supplier profile. All rows in one delivery use the same `version` and `base_version`. Use `0` as the base for the supplier's first delivery, then use the exact latest accepted version. `upsert` or a blank operation replaces the offer's cost, quantity and lead time. `withdraw` removes an offer by supplier SKU or EAN. Leave its cost, quantity and lead time blank, or supply zero quantity. Omitted offers keep the last report and its original expiry. A profile expecting variable batch sizes can use `min_rows` of 1 and `max_shrink` of 100. The profile's change and stock-reduction limits still apply.

```csv
supplier_sku,cost,qty,lead_days,version,base_version,operation
SUP-42,8.50,12,2,45,41,upsert
SUP-43,,,,45,41,withdraw
```

Duplicate aliases, unmapped rows and inconsistent versions block a delivery. Use a higher positive whole version to change accepted content. An identical replay at the latest version retains the original offer ages. If a delivery references a missing predecessor, submit the missing deliveries in order. To recover with a verified complete file, temporarily select `full`, apply it at a higher version, and then set `incremental` again. The complete file becomes the base for subsequent incremental deliveries. History shows the effective offer list at each accepted version, including the original observation version and acceptance time for offers carried through incremental deliveries.

## Route products to MSI sources

Keep `default_source` on each supplier profile equal to the policy's primary `source_code`. To route specific products, add a policy `source_routes` list with one `sku` and `source_code` per entry. Magento uses the primary source for products without an override. The configured source must be enabled and linked to the website's MSI stock. Set the route before applying the SKU's first offer. The assignment stays fixed after acceptance to preserve source inventory, shipment handling and stock reconciliation.

For example, with primary source `warehouse-east`, set `source_routes` to `[{"sku":"RESERVE-42","source_code":"warehouse-west"}]`. The source mapping applies to every supplier and pool for that SKU. Magento order allocation and shipment handling use that assigned source. MSI reservations apply at the website stock level.

## Availability and pricing

| Setting | Effect |
| --- | --- |
| `strategy` | `lowest_cost` ranks by landed cost, then lead time and priority. `priority` ranks by priority, then landed cost and lead time. `fastest` ranks by lead time, then landed cost and priority. `best_value` divides the cost ranking by the supplier's reliability fraction. For equal scores, supplier and offer identifiers break ties. |
| `quantity_mode` | `winner_pool` publishes the best-ranked pool's available stock. `sum_distinct_pools` publishes stock across independent eligible pools. The proposed price covers the highest landed cost among the contributing routes. |
| `priority`, `pool` | Lower priority values rank first. Crosswalk entries can override both fields. The pool ceiling uses the lowest applicable buffered quantity among its routes. The best eligible route represents that pool in the catalog decision. Keep already-accepted pool codes stable. |
| `region`, `regions`, `max_lead_days` | Use uppercase two-letter destination country codes. Set policy `region` for catalog decisions and supplier `regions` for destination availability. An empty supplier list serves all countries. A restricted supplier requires a known supported destination. Lead time must meet the supplier limit and any stricter order limit. |
| `currency`, `exchange_rate` | Set the supplier transaction currency and a rate in Magento base-currency units per supplier-currency unit. Leaving `currency` blank uses Magento base currency. Use rate `1` for base-currency suppliers. Keep supplier and selling prices on the same tax basis. |
| `unit_freight`, `unit_handling`, `order_freight`, `minimum_qty` | Add supplier-currency charges before applying the exchange rate. Spread fixed order freight over the minimum quantity. With fixed freight and no configured minimum, the effective minimum is one unit. Routes with available quantities below the minimum are ineligible. |
| `reliability_percent`, `minimum_reliability_percent` | Give each route a merchant-maintained reliability score from 0 to 100. Exclude routes below the configured policy floor. A score of 100 leaves the cost ranking unchanged under `best_value`. |
| `cost_lookback_days`, `history_weight_percent` | Blend today's landed cost with the mean accepted raw unit cost for the same supplier offer within the lookback. Historical costs use today's rate and configured fees. A zero weight ranks by current cost alone. The catalog margin floor uses actual current landed cost. |
| `buffer`, `safety_stock_days`, `demand_lookback_days` | Deduct each supplier's fixed buffer from its offer. The policy can additionally withhold demand-driven safety stock from the combined selected pools once. Safety stock is recent average daily net ordered units times configured days, rounded up to whole units. Use `0` days to leave safety stock off. |
| `max_age_minutes`, `version_clock` | Exclude an offer at its configured age. `sequence` measures age since acceptance of the delivery that reported it. `unix_seconds` uses that delivery's producer timestamp in UTC and rejects future timestamps. The version clock stays fixed after acceptance. |
| `enabled`, `outage_until` | Disable a route or set an outage end such as `2027-01-01T00:00:00Z`. Keep suppliers with accepted snapshots in the policy and disable them when retiring them. |
| `markup_percent`, `minimum_margin_percent`, `rounding_increment` | Choose the higher of landed cost plus markup and landed cost divided by one minus the required gross margin rate. Round up to the price increment. The gross margin must be below 100 percent. The report includes projected gross profit per unit, projected gross margin, current base price and current margin when available. |

The [landed-cost policy example](examples/suppliers/landed-cost-policy.json) configures currency, regional and demand settings. The original sample feeds use the same tax basis and base currency. Central and Partner report the same distribution center. Their buffered quantities are 10 and 9, so the center contributes 9. The independent reserve center contributes 3.5, giving a source quantity of 12.5. Its unit cost of 9.02 requires 11.275 to preserve a 20 percent gross margin. Rounding up to 0.05 proposes a price of 11.30. [Central feed](examples/suppliers/central.csv) · [Partner feed](examples/suppliers/partner.csv) · [Reserve feed](examples/suppliers/reserve.csv)

## Automatic stock review

Magento cron reviews existing policies independently of file collection. The policy option `auto_reevaluate` defaults to `true`. Reviews react to individual offer expiry, outages, withdrawn eligibility and policy changes. With demand safety stock enabled, the scheduled review also checks updated sales demand daily. A manual review uses `bin/magento kramkit:import reevaluate POLICY_ID`. Each completed availability change review records a UTC audit event with policy, scanned SKU count, changed SKU count and supplier status summary.

The independent review can reduce quantities and mark stock out. A fallback route must meet the required gross margin at the existing catalog price. Review keeps the current price. If two routes reported 3 and 7 units for the same pool, expiry of the lower report cannot publish 7 units. A late or repeated snapshot cannot restore shipped units. An accepted newer input can support a positive quantity change only where current evidence supports more eligible units. Observed reductions in physical MSI quantity are tracked separately from reservations, so shipment adjustments remain reflected across outages and replays. A shared pool's lower evidence can continue to hold down availability until that supplier updates or withdraws the offer through a newer snapshot.

Order allocation can use all fresh eligible routes from `Model\Supplier\EligibleOffers`, including alternatives to the catalog winner. `forSkus` accepts a website, its base currency, exact SKUs, an optional destination country, and an optional maximum lead time. It returns the physical pool per candidate, the shared capacity, landed cost, required margin and expiry. Available quantities for duplicate pool keys share one ceiling. Allocation consumers need to account for their own order holds and compare their actual net selling price to the margin floor before purchasing. `managedSkus` also identifies managed SKU lines whose offers have run out or expired. Keep warehouse pool codes and Magento SKU assignments consistent across supplier policies.

## Snapshot history and forward correction

Inspect history before correcting accepted data. These commands work within one policy and supplier:

```bash
bin/magento kramkit:import cost-history POLICY_ID --supplier=CODE
bin/magento kramkit:import offers POLICY_ID --supplier=CODE --version-id=41 --page=1
bin/magento kramkit:import correction POLICY_ID --supplier=CODE --version-id=41 --next-version=45
```

A correction exports mapped supplier rows as JSON for review. An incremental correction uses the current base version and adds explicit withdrawals for offers absent from the chosen historical version. Compare the proposed content to verified on-hand quantities, prices, aliases and lead times before importing. Update the staged JSON so it matches the chosen supplier profile's normal record layout and mapping. Keep every row at the new version. Preview and apply through the usual supplier workflow and its approval checks. For timestamped suppliers, use a verified new producer timestamp above the latest accepted timestamp. Historical exports never change the current pointer. The currently accepted pre-upgrade snapshot remains readable and is archived when replaced. History before that accepted version is available only if the merchant retained those original feeds.

## MSI forecast

The forecast resolves stock for the policy website. It reads enabled linked sources, stock settings, MSI reservations and the current index. It replaces the managed source contribution and keeps other enabled in-stock quantities. It then applies net reservations and the out-of-stock threshold once. Salable quantity is floored at zero. A demand projection divides projected salable units by recent net daily order demand and flags risk when the projected stockout precedes the selected route's lead time. A forecast with no recent demand has no projected stockout time.

Different websites can share an MSI stock or source. The forecast describes the configured website's stock and reflects linkage to other enabled sources. Active cart rules, backorders, Magento indexing and concurrent orders affect actual storefront availability. Refresh a preview when stock or reservations change before approval.
