# Supplier fulfillment

Supplier fulfillment turns eligible Magento order items into supplier purchase orders. Enable it per website after setting up the supplier crosswalk, physical pools, fresh supplier snapshots, and linked MSI sources. The website dispatch switch permits the private outbox and individually enabled automatic delivery channels. Suppliers can respond over the private inbox, authenticated callback, or purchase-scoped supplier portal.

## Set up a website

1. Configure and apply the supplier import policy for the website. Give suppliers who share inventory the same pool code. Apply a complete, fresh snapshot with sufficient stock, a valid cost, and a compatible destination region. Use the website currency or the policy’s verified conversion rules.
2. In Magento configuration under **Stores → Configuration → Catalog → Product Import and Stock Sync → Supplier fulfillment**, enable fulfillment for the intended website. Leave private outbox dispatch disabled while reviewing allocations. Websites using this workflow do not also route the whole order through the legacy Order Export integration.
3. Check the first few orders on a disposable Magento installation. Confirm that purchase lines contain the intended supplier SKUs and quantities, including any quantity splits. Review the eligibility and shortage reports for orders requiring manual fulfillment.
4. Enable dispatch when the merchant’s operator or connector is ready to handle the documents. Use a trusted Magento filesystem account for local transfers. Configure each supplier's channel under **System → Data Transfer → Supplier Fulfillment**. Operators need **Manage Supplier Fulfillment** permission.

The order callback creates allocations for shippable Magento orders in the **New** or **Processing** state. Use Magento’s payment state to govern when an order becomes shippable. A newly observed order must be at most 24 hours old. The module retries eligible shortages for up to 30 days from order creation. Existing supplier confirmations, shipment responses, and cancellation confirmations remain available after that window. The allocation retry and supplier delivery workers run every five minutes by default.

A simple item can be fulfilled alongside merchant-stocked, virtual, or otherwise unsupported items on the same order. A configurable item uses the selected simple SKU for sourcing and the Magento parent item for shipments. Freeform product options and bundle items remain in the merchant’s existing fulfillment process.

## Quantity and pricing

Allocation ranks eligible offers by estimated unit landed cost, then delivery time, reliability, and supplier code. It fills available quantities in that order. Supplier minimums and whole-unit versus decimal Magento quantity rules apply. When a supplier minimum cannot fit a remaining quantity, that offer is skipped and a shortage may remain.

The purchase cost is captured at allocation. The offer must satisfy the sourcing policy’s minimum gross margin against the Magento order’s base item revenue after line discounts and before tax. Supplier changes, stock reductions, a change of destination country, or a failed price check can replace queued allocations before dispatch. The supplier code, its SKU, the source, and the pool are checked again before freezing a purchase.

A transaction locks the Magento order and the affected physical pool records. Simultaneous orders and repeated order saves use the same ledger. The module leaves the Magento reservation system to Magento. Supplier allocations occupy their own physical pool balance. A native shipment performs Magento’s usual source deduction and reservation compensation.

## Dispatch a purchase order

Use the storefront website’s numeric ID. Purchase orders are grouped by order, supplier, and MSI source. One order can produce several purchase orders and a later replacement can have a new reference.

```bash
bin/magento kramkit:import allocate 42
bin/magento kramkit:import dispatch --website=1 --supplier=demo-supplier
```

Manual dispatch creates or reuses private files under the selected website and supplier.

```text
var/kramkit_product_import_fulfillment/<website-id>/<supplier-code>/outbox/<message_ref>.json
```

Directories have permissions `0700` and files have permissions `0600`. The output contains opaque purchase and message references, supplier code, currency, destination country, and purchased lines with supplier SKU, line ID, quantity, and estimated unit landed cost. It omits names, email, telephone, street address, Magento order number, and other suppliers’ lines. Arrange any further delivery information through a separately authorized process.

Each line with a lead-time snapshot includes a `ship_by` timestamp in UTC, calculated from the date the purchase document is frozen plus the line’s lead time in calendar days. The supplier's shipment response records when Magento received the report. Carrier delivery timestamps are outside the fulfillment protocol. Purchases frozen before deadline tracking retain their original message.

An outbox reference identifies one immutable message. The module commits the frozen message before publishing the file. On recovery it only confirms a matching file already present. A missing frozen file stops dispatch. Verify delivery with the supplier and reconcile the exact message reference before restoring the original bytes from a verified copy. Never blindly resend or create a second purchase order. Copy the outbox files into the operator’s transfer process and use `message_ref` to deduplicate the transfer. Preserve the local file while an export can still be retried. Only the selected website and supplier are processed. A cancelled unexported purchase is voided without writing an outbox file.

## Enable automatic purchase delivery

From **Supplier Fulfillment**, select the website and enter the supplier code. Choose a channel and save the intended destination. Automatic delivery also requires the website dispatch switch and working Magento cron. The same route carries purchase and cancellation messages.

| Channel | Destination | Confirmation |
| --- | --- | --- |
| HTTPS API | A configured HTTPS connection alias using bearer authentication and a direct endpoint on port 443 | POST delivers the frozen JSON with `Idempotency-Key` equal to `message_ref`. The supplier must persist and deduplicate the reference before returning a 2xx response. Submit acknowledgements and tracking as separate responses. |
| SFTP | A configured SFTP connection alias using port 22, a trusted host fingerprint, and password or private key authentication. Its path is the dedicated delivery directory. | Magento uploads a temporary file and publishes `<message_ref>.json` by rename. Keep the filename unique to this workflow and consume the final file only after publication. |
| Email | One supplier email address | Magento submits the frozen message as escaped JSON in its transactional email body using the website's General Contact sender. A successful relay handoff records dispatch. Supplier acknowledgement confirms receipt. |

Use a separate connection alias and credentials for each supplier’s delivery destination. API and SFTP validate public DNS addresses and pin the connection to the validated address. HTTPS verifies the hostname and certificate. The connection credentials use the existing encrypted or environment-backed supplier connection settings. The standard Admin connection hostname allowlist applies when configured. An SFTP connection used for delivery has a directory path. Use a separate connection for feed downloads.

The worker records each attempt before contacting the destination. An interrupted or unconfirmed handoff blocks further automatic delivery for that website and supplier. Confirm the specific reference with the supplier before using **Delivery reconciliation**. Record supplier receipt to finish dispatch, record independently verified absence to retry the original frozen bytes to the original destination, or void a verified undelivered purchase when its Magento order is no longer shippable. Each decision requires a merchant evidence reference. Pausing or changing a channel leaves that message in the automatic delivery ledger.

## Supplier portal and purchase PDFs

In **Recent purchase orders**, choose **Issue or replace access code** next to a dispatched purchase. Pass the credential securely to the supplier. The downloaded file contains the HTTPS storefront portal URL, opaque purchase reference, access code, and expiry. The portal access code can be valid for 1 to 30 days and a signed-in portal session lasts up to 30 minutes. A replacement or revocation invalidates existing sessions for that purchase.

Suppliers can review the purchase, accept or reject individual lines, record accepted quantities with carrier and tracking information, and confirm dispatched cancellations. They need the purchase reference and its access code. The portal only displays data for the original purchase and can download its PDF. **Purchase PDF** provides the same document in Admin. When KramKit PDF Studio is active, Product Import uses its PDF renderer and a purchase layout. Otherwise it generates a basic PDF with Magento’s PDF library. The PDF includes supplier line IDs, SKUs, quantities, deadlines and estimated costs from the frozen purchase. It contains no customer address or payment information.

## Import supplier responses

Create the matching supplier’s `inbox` directory beside `outbox` with the same private permissions. Copy in a complete `0600` JSON file by atomic rename. Each file contains one response and uses schema version 1.

```bash
bin/magento kramkit:import responses --website=1 --supplier=demo-supplier --inbox=response.json
```

The format includes `schema`, `event_id`, `purchase_ref`, and `type`. Supplier event IDs contain at most 64 lowercase letters, digits, dots, underscores, or hyphens, beginning with a letter or digit. Use a stable event ID unique to the website and supplier. Each event applies atomically. Reimporting its normalized content returns the previous result. Reuse with different content is rejected.

- **ack** accepts the listed outstanding lines. Each entry contains `line_id`.
- **reject** rejects the unshipped remainder of the listed lines. Each entry contains `line_id`. The system releases that reservation, excludes the rejecting supplier for those order lines, then looks for eligible alternatives. If a rejected purchase still appears in a report, check its shipped and rejected quantities.
- **shipment** requires previously accepted lines. Each entry contains `line_id` and a positive numeric `quantity` with up to four decimals. Include optional `tracks` with a plain carrier `title` and tracking `number`. Use a new event ID for each partial shipment. The native Magento service ships the requested quantity from the allocated source and saves tracking. Review native stock and order state if validation blocks the response.
- **cancel** confirms an entire cancellation document. Copy its `message_ref` along with the original `purchase_ref`. The system releases only the quantities listed in that dispatched cancellation. Resolve an outstanding cancellation before rejecting its affected line.

See the examples for [a purchase](examples/fulfillment/purchase.json), [acknowledgement](examples/fulfillment/acknowledgement.json), [rejection](examples/fulfillment/rejection.json), [partial shipment](examples/fulfillment/partial-shipment.json), [cancellation request](examples/fulfillment/cancellation-request.json) and [cancellation confirmation](examples/fulfillment/cancellation-confirmation.json).

### Process responses automatically

For file delivery, turn on **Process private inbox automatically** for the supplier. The scheduled worker applies private JSON files in the existing inbox. It moves processed and replayed files to the sibling `processed` directory. Rejected files move to `review` for inspection. Once the cause is fixed, return the file to `inbox` by atomic rename. Keep one writer per filename and let the worker archive it before reusing that name. A supplier or trusted transfer service can deliver files into the private local inbox.

For direct responses, generate a unique random bearer credential of at least 32 characters for the website and supplier. Store it as `bearer_token_encrypted` or `bearer_token_env` in a separate connection alias and save that alias in **Callback credential connection alias**. Share the credential securely with the supplier. The website’s secure storefront URL, including its store code if required, determines the website scope. The configured supplier code determines the supplier scope.

```bash
curl --request POST \
  --header "Authorization: Bearer ${SUPPLIER_CALLBACK_TOKEN}" \
  --header 'Content-Type: application/json' \
  --data-binary @partial-shipment.json \
  'https://shop.example.com/kk-supplier/callback/response?supplier=demo-supplier'
```

Use a stable event ID and exact response data on retry. The callback returns `applied` or `replayed` for confirmed processing, `401` for authorization failures, `415` for an unsupported content type, `413` for a body over one MiB, and `422` for a rejected response. A `409` means the purchase or cancellation is still awaiting dispatch. A `503` means the application could not complete the response. Retry both using the same event ID. The inbox worker leaves responses that are awaiting dispatch in its inbox for the next run. Transport retries preserve the purchase reference, and response retries preserve the event ID.

## Cancel and reconcile stock

A Magento cancellation or an external change to the remaining shippable quantity releases affected queued units. For a purchase being exported or already exported, the quantity stays held and a cancellation document is queued. Dispatch the cancellation and import the supplier’s confirmation. If the supplier cannot confirm, review the order and supplier records before taking any manual action. This prevents reusing capacity for goods already committed to another order.

Shipped quantities stay charged against their physical pool until the merchant has evidence that they have been reflected in the supplier’s accepted stock data. A new feed version alone is insufficient. Enter a cumulative quantity and a stable stock report reference for the selected purchase line.

```bash
bin/magento kramkit:import reconcile 17 --website=1 --supplier=demo-supplier \
  --purchase=kk-0123456789abcdef0123456789abcdef --qty=1 --evidence=stock-report-123
```

A repeated cumulative quantity with the same evidence leaves the balance unchanged. Review the supplier’s physical depletion and the sourcing policy’s own stock caps before reconciling. Do not delete fulfillment records to free stock.

## Review profit and supply risk

```bash
bin/magento kramkit:import profit --website=1 --days=30
```

The estimated profit report groups a cohort of orders created during the lookback by supplier and Magento base currency. It uses quantities shipped via supplier responses multiplied by their captured base net item revenue less captured landed cost. It also reports allocated, shipped, rejected, and pending cancellation quantities.

After shipment, use **Record cumulative actual amounts** to enter the net revenue, supplier invoiced cost and additional costs covering all shipped units on a purchase line. Enter these figures in Magento base currency using the associated invoice, refund, and settlement records. Use a new evidence reference for a correction or an additional partial shipment. The reported actual profit is the latest recorded revenue less supplier cost and additional costs per line. Coverage shows quantities with and without settlement. A line with an additional shipment counts its previously settled quantity until a newer cumulative record is supplied. Earlier entries remain in the ledger.

The performance report groups dispatched purchases by supplier and dispatch date. The rating is the percentage of measured units reported shipped by their frozen deadline. Measured units include shipped units with a known deadline, rejected units with a known deadline, and their overdue open quantities. Confirmed and pending cancellations are excluded from open quantities. The report shows unrated suppliers when there is no measured quantity and lists outstanding deadlines in Admin.

The stockout projection uses net enrolled order demand per SKU over the lookback, remaining unallocated quantity in the cohort, and fresh distinct-pool capacity after fulfillment holds. The result is a rate-based estimate. The shortest eligible supplier lead time is a comparison horizon, without assuming a confirmed replenishment delivery. Region-restricted routes require a destination. A projection with no eligible offers does not display a stockout date. The sourcing policy’s separate Magento salable-quantity forecast includes broader order demand and MSI stock behavior.

Run the local verification on an idle disposable Magento installation with the default MSI stock, a storefront website, no orders, and no sourcing policy on the default source. The fixture uses synthetic order and supplier data, public-domain test labels, and local files.

```bash
php Test/Fulfillment/Standalone.php
PRODUCT_IMPORT_TEST_STORE=disposable php /absolute/module/path/Test/Fulfillment/Acceptance.php
```

Run the second command from the disposable Magento root.

The Magento fixture also requires an empty fulfillment channel table and no running cron or queue workers. Its automatic transport is replaced with a local capture for testing. It verifies the dispatch opt-in, uncertain delivery recovery, immutable retries, scoped portal credentials, PDF rendering, inbox-driven native tracking, performance ratings, and exact actual profit.
