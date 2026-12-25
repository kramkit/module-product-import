# Catalog exchange

Exchange stages incoming catalog data in an existing Product Import inbox. After staging, queue a preview, check the report, and explicitly approve the preview. The importer applies the same revision, file and plan checks, field limits, catalog guards, and approval policy as an Admin import. Run cron or the import queue consumer to process jobs.

Use a **Catalog** profile with a JSON inbox, automatic or UTF-8 encoding, and the default record path for migrations and converted source data. For periodic updates to existing products, a narrower Prices, Stock, or Update profile can map the same canonical fields. A fresh Magento catalog product starts disabled by default. Configure the destination attribute set and website, and review the imported values and relationships on a disposable store first.

## REST

Use an authenticated Magento integration over HTTPS. The routes below are relative to `/rest/<store_code>/V1/kramkit/exchange`. On installations using OAuth 1.0a, sign requests using Magento's integration credentials. Bearer authentication must be enabled separately if required by the installation.

| Method and route | Input | Access |
| --- | --- | --- |
| GET `/profiles` | `websiteId` | Read Exchange Profiles and Reports |
| GET `/profiles/:profileId` | Profile ID | Read Exchange Profiles and Reports |
| POST `/profiles` | `definition` JSON string. Provide `id` and `revision` to edit a profile. | Manage Exchange Profiles and Deliveries |
| POST `/profiles/:profileId/delivery` | `revision`, `format`, `contents`, optional `options` JSON string | Manage Exchange Profiles and Deliveries |
| POST `/profiles/:profileId/pull` | `revision`, `alias`, optional `options` JSON string | Manage Exchange Profiles and Deliveries, Manage Supplier Connections, global import scope |
| POST `/profiles/:profileId/feed` | `revision`, `feedId`, optional `runId` | Manage Exchange Profiles and Deliveries, Product Feed download access, global import scope |
| POST `/profiles/:profileId/preview` | `revision` | Manage Exchange Profiles and Deliveries |
| POST `/profiles/:profileId/apply` | `previewId` | Apply Exchange Imports |
| POST `/runs/:runId/control` | `command` of `pause`, `resume` or `cancel` | Apply Exchange Imports |
| GET `/profiles/:profileId/runs` | Profile ID | Read Exchange Profiles and Reports |
| GET `/runs/:runId` | Run ID | Read Exchange Profiles and Reports |
| GET `/runs/:runId/report` | Optional `after` cursor and `limit` from 1 to 250 | Read Exchange Profiles and Reports |
| POST `/runs/:runId/shared-catalog/:catalogId` | `skus`, an array of 1 to 100 exact SKUs | Assign Imported Products to Shared Catalogs, native Adobe assignment access, global import scope |

Profile creation and edits require global import scope. Exchange accepts local inbox profiles. Use the Admin connection workflow for a profile that directly fetches a remote source during preview. A role also needs Apply Exchange Imports to stage an inbox feeding scheduled, triggered, supplier, dependency, or companion workflows.

Use Magento's normal JSON request envelope and input names. `definition` and `options` are JSON strings so that arbitrary field names in maps survive Magento's Web API input processor. For existing profiles, send the fields to update and the current revision. Read metadata returns the ID, revision, format, mode, website, store, name, and schedule and shadow flags.

```json
{
  "definition": "{\"name\":\"Partner catalog\",\"filename\":\"partner-catalog.json\",\"mode\":\"catalog\",\"website_id\":1}"
}
```

```json
{
  "revision": 1,
  "format": "native",
  "contents": "[{\"sku\":\"PARTNER-101\",\"name\":\"Canvas Tote\",\"price\":\"19.95\",\"weight\":\"0.35\"}]"
}
```

The delivery receipt contains the profile ID, revision, record count, byte count and SHA-256 of the staged file. The next preview reads the inbox. Staging rejects replacement while a job is active. Staging another delivery after a preview makes that prior approval stale when its content differs. A failed conversion or download leaves the prior inbox file available. The API supports native UTF-8 CSV, TSV, XML and JSON, and the conversion formats described below. REST delivery bodies and individual connector responses are limited to 5 MiB of decoded content. The existing inbox readers cover larger supported native files outside the REST request body.

Queue a preview with `{"revision":1}` and poll its run ID. When the preview is `ready` with zero errors, apply with `{"previewId":123}`. Critical profiles follow the configured reviewer policy. The apply request returns a separate job ID. Wait for the apply run to reach `completed` and check its applied and error counts. Follow `next_cursor` from each report as the next `after` value. A cursor of zero means the current report is exhausted. Reports contain SKU, position, action, applied state, error presence and changed field codes. Use Admin run reports for full row diagnostics. Exchange responses omit source payloads, connection settings, job context and credential values.

## Command line

Run these commands from the Magento root. Use the current destination profile revision and then preview through the usual import command. The optional `--options` file contains a JSON object.

```bash
bin/magento kramkit:import convert 42 --revision=1 --format=shopify --file=/private/import/shopify.csv --options=/private/import/shopify-options.json
bin/magento kramkit:import pull 42 --revision=1 --connection=business-central-items
bin/magento kramkit:import feed 42 --revision=1 --feed=17
bin/magento kramkit:import preview 42
```

## Controlled XML projection

Select `format: xml` to project nested XML into canonical JSON. The source and the destination use separate selectors. The exchange `record_path` identifies input records, and the destination JSON profile uses the default top-level list.

For a record such as `<d:item sku="P-100"><d:label>Field Kit</d:label><d:price currency="EUR">24.50</d:price><d:tag>kits</d:tag><d:tag>outdoor</d:tag></d:item>`, use the following options before encoding them as a JSON string for REST.

```json
{
  "record_path": "d:catalog.d:item",
  "fields": {
    "sku": "@sku",
    "name": "d:label",
    "price": "d:price[@currency=EUR]",
    "tags": {"path": "d:tag", "join": "|"}
  }
}
```

Match the namespace prefixes used by the source. A selector can walk named children, match a child's exact attribute value, read a leaf text value or element attribute, and explicitly join repeated values with a comma, pipe or space. A scalar selector rejects multiple matches. The field map requires SKU. XML processing rejects DTDs and custom entities. The normal profile mapping and transformations can further normalize canonical fields with allowlisted operations such as trim, value lookup, conditional selection and decimal arithmetic. Configure a Magento destination attribute or omit optional fields such as `tags` that the profile does not use. See [Ingestion](Ingestion.md) for general input handling and [Advanced Catalog](Advanced.md) for destination fields.

## CSV migrations

All four migrations preserve merchant-provided SKUs. Use an explicit `attribute_map` for configurable axes or legacy custom columns. Prepare existing global select attributes, options and attribute sets in the destination. Magento Catalog preview validates the relationships and destination dependencies. For simple product creation, supply an accurate weight in the export or a deliberate `default_weight`. Optionally set `weight_factor` to convert source weights to the destination unit. The Shopify default converts grams to kilograms. WooCommerce leaves the numeric weight in the declared source unit unless configured. Inventory is opt-in with `{"inventory":true}`.

| Format | Supported input and conversion |
| --- | --- |
| `shopify` | Shopify products CSV with current or legacy product and variant headings. Groups by handle and ignores image-only rows. Creates a configurable parent for multiple variants with a stable SKU prefix of `shopify-`, or a configured `parent_prefix`. Maps variant price, weight and explicit single-location inventory. |
| `woocommerce` | Built-in WooCommerce product CSV with simple and virtual products, variable parents, and variation rows. Resolves variation parents by SKU or exported `id:<number>`. Maps base prices, names, descriptions, weights and explicit stock. |
| `magento1` | Magento 1 catalog CSV using legacy field names, including `_type`, `_attribute_set`, `_super_products_sku` and `_super_attribute_code` continuation rows. Uses an explicit `store_map` for store-view text and `attribute_map` for custom fields. |
| `magmi` | SKU-based Magmi CSV with base and special prices, product text, SEO fields, supported links, grouped associations and configurable columns including `simples_skus`. Uses the same attribute and store remapping as Magento 1. |

These adapters cover catalog records and the relationships listed above. Migrate images, category trees, marketplace-specific prices, multi-location inventory, downloadable assets, customers, orders, and legacy database IDs in their corresponding workflows. Compare currency, weight, tax and inventory scope before enabling new products. Use the native catalog importer for any additional destination fields. [Shopify product CSV format](https://help.shopify.com/en/manual/products/import-export/using-csv) and [WooCommerce product CSV format](https://woocommerce.com/document/product-csv-importer-exporter/).

## ERP and PIM connectors

For a pushed export, stage the source's JSON response using the matching format. For scheduled external delivery, a companion scheduler can request a managed pull, queue a preview and obtain approval through the workflow above. A managed pull requests the source directly and stages data only after the last page succeeds.

| Format | Supported API contract |
| --- | --- |
| `odoo` | Odoo 19 JSON-2 `product.product/search_read`, with an optional database header and deployment-defined field list or filter. Odoo RPC `result` lists can also be staged from a local adapter. Uses `default_code` for SKU and the product variant price when provided. |
| `akeneo` | Product API list with `_embedded.items`. Select `locale`, `scope` and `currency` to map localized, scoped and priced values. Map different attribute codes with `fields`. |
| `pimcore` | Datahub GraphQL listing of edges and nodes. Use `items_path` when the class listing differs from `data.getProductListing.edges`. Use GraphQL field aliases or a `fields` map for installations with different SKU, name and price fields. |
| `dynamics` | Dynamics 365 Business Central API v2.0 items list. Uses item number, display name and unit price. Inventory can be included explicitly when Business Central and Magento source units match. |

All four support a `fields` target-to-source map. Odoo, Pimcore and Business Central accept dotted source paths. Akeneo maps attribute codes and correctly rejects ambiguous values for a selected locale, channel or currency. Provide `inventory: true` only when source quantities are compatible with the intended Magento source. Review tax-inclusive, currency and unit conventions on the external system before approving catalog writes. [Odoo JSON-2 API](https://www.odoo.com/documentation/19.0/developer/reference/external_api.html), [Akeneo REST API](https://api.akeneo.com/api-reference.html), [Pimcore GraphQL listings](https://docs.pimcore.com/platform/Datahub/GraphQL/Query/DataObject_Queries/), [Business Central item API](https://learn.microsoft.com/en-us/dynamics365/business-central/dev-itpro/api-reference/v2.0/resources/dynamics_item).

Provision exchange connections in deployment settings under `kramkit_product_import/connections/<alias>`. Bind each alias to one local profile ID. Use read access on the source account. With `read_only` set to `true`, the connector accepts a configured final HTTPS endpoint, a supported connector adapter and deployment-owned authentication. Callers provide only the alias and mapping options. Each page uses the existing HTTPS validation and DNS pinning policy. Akeneo and Business Central continuation links must use the same HTTPS host and path as the initial endpoint.

```php
'kramkit_product_import' => [
    'connections' => [
        'business-central-items' => [
            'type' => 'exchange',
            'connector' => 'dynamics',
            'profile_id' => 42,
            'read_only' => true,
            'url' => 'https://api.businesscentral.dynamics.com/v2.0/TENANT/Production/api/v2.0/companies(COMPANY)/items',
            'page_size' => 100,
            'max_pages' => 10,
            'token_grant' => 'client_credentials',
            'token_url' => 'https://login.microsoftonline.com/TENANT/oauth2/v2.0/token',
            'client_id' => 'APPLICATION_ID',
            'client_secret_env' => 'BC_CATALOG_CLIENT_SECRET',
        ],
    ],
],
```

Use `bearer_token_env` or `bearer_token_encrypted` for an issued access token. OAuth client credentials use `token_url`, `client_id`, `client_secret_env` or its encrypted equivalent, and an optional `token_scope`. Business Central defaults to its API application scope. To use an OAuth refresh grant with a supporting API, use `token_url`, `client_id`, the `refresh_token` and `client_secret` secret references described in [Connections](Connections.md).

For native Pimcore Datahub authentication, configure `api_key_env` or `api_key_encrypted`. The connector appends the key to the standard Datahub endpoint at request time. Configure a named deployment query using `$first` and `$after`, return `totalCount` and `edges.node`, and sort by a stable field. For instance, start with `query Catalog($first: Int, $after: Int) { getProductListing(first: $first, after: $after, sortBy: "id", sortOrder: "ASC") { totalCount edges { node { sku name price } } } }` and adapt it to the generated Datahub schema. [Pimcore GraphQL API settings](https://docs.pimcore.com/platform/Datahub/GraphQL/).

The page-size limit is 250 and the maximum configured page count is 25. Use a stable filtered result or a suitable export when an entire collection exceeds these limits. Redact URL query strings in any external reverse proxy log receiving named connector credentials.

## Product Feed and Adobe Commerce

With KramKit Product Feed installed, stage a published CSV, TSV, XML or JSON artifact directly from its private storage. Omit `runId` to fetch the currently published run. Match the destination inbox extension and configure its record path and field mapping for the exported layout. The import and feed must use the same website, and a store-specific import requires the same store view. The bridge validates the artifact checksum and stages a copy. It does not use a public download URL or expose Product Feed access tokens.

To publish catalog changes in the other direction, bind the import profile to a Product Feed profile using its `feed_id`. A completed write that changed records queues normal Product Feed generation with the feed's publication safeguards. Use a different source feed if an import also regenerates a feed. See [Companion Modules](Companions.md).

On Adobe Commerce with `Magento_SharedCatalog` enabled, assign explicitly selected SKUs from a completed import's applied rows. The assignment calls Adobe's own Product Management service. Grant both the dedicated Exchange permission and the native Adobe Shared Catalog assignment permission. Existing successfully assigned products keep their product definitions. Catalog category access, product prices, company assignments and customer groups remain part of the Adobe Commerce B2B workflow. [Adobe Shared Catalog assignments](https://developer.adobe.com/commerce/webapi/rest/b2b/shared-cat-product-assign).
