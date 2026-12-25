# Catalog mode

Use **Catalog** to preview and apply a feed that creates or updates Magento products, relationships, and supporting catalog data. Use the narrower pricing or MSI modes for feeds dedicated to those changes.

Select a storefront website for new products. Select **All Store Views** for admin-scope values or a storefront store view for translations. The profile's mapping can be empty when source headers match the supported fields. With a mapping, include each field the feed uses, including `sku`. CSV, JSON and XML share the same field names. Encode structured helper values as strings containing JSON arrays of objects.

Preview the entire feed before applying it. Review the product actions, field changes, and errors in import history. Resolve all validation errors before approval. The apply step checks the input, product state and staged image bytes again. Each batch commits separately. Keep all store views of one SKU and all related new products together in a batch. A batch ends at the configured row limit or once the input budget reaches 2 MiB. Use separate feeds for independent groups if needed. A failure rolls back the current batch and leaves earlier commits in place. Magento writes image files separately. Unreferenced files may require media maintenance.

For automatic grouping, identity creation and up to 512 mapped fields, see [catalog and inventory controls](Sync.md). For a complete gallery visibility update use [gallery_action](Media.md).

## Product records

| Field | Values |
| --- | --- |
| `sku` | Required, exact and case-sensitive, up to 64 characters |
| `product_type` | `simple`, `configurable`, `bundle`, `grouped`, `virtual`, or `downloadable`. New products default to `simple`. Existing product types stay fixed. |
| `attribute_set_code` | Exact Magento attribute set name. Existing products retain their attribute set. |
| `name`, `description`, `short_description` | Plain UTF-8 text by default. Enable **Allow sanitized description HTML in Catalog Import** in the profile to import basic formatting in the two description fields. Magento template directives are rejected. |
| `price`, `special_price`, `cost`, `weight` | Nonnegative decimals. Special price dates accept `YYYY-MM-DD` or `YYYY-MM-DD HH:MM:SS`. |
| `product_online` or `status` | `1` for enabled, `2` for disabled. New products default to disabled. |
| `visibility` | `1` through `4`, or Magento's English visibility labels |
| `product_websites`, `website_action` | Comma-separated exact storefront website codes. New products use the selected profile website when the column is empty. Set `website_action` to `append`, `replace`, or `unassign`. Updates append by default. |
| `store_view_code` | `admin` or `0` for admin scope, or the exact active Magento storefront store view code. An empty column uses the profile scope. |
| `url_key`, `save_rewrites_history` | Lowercase letters, digits, and single separating hyphens. Magento generates a key from a new product name when omitted. Changing the key keeps Magento's URL history by default. Use `0` to disable history for that change. |
| `meta_title`, `meta_keywords`, `meta_description` | Plain SEO text |
| `qty`, `source_code`, `is_in_stock` | MSI quantities for simple, virtual, or downloadable products. `source_code` defaults to the profile's source. With no stock status, quantity above zero means in stock. |

New simple products require `name`, `price`, and `weight`. New virtual and downloadable products require `name` and `price`. Fixed-price bundles require `price`. Configurable, grouped and dynamic bundle pricing depends on their children. Supply required merchant attributes from the selected set.

An admin-scope row can create a product. Additional rows for the same SKU can set allowed values in different active store views on its assigned websites. Repeat a SKU at most once per scope. Values already matching the store view's inherited data are reported as unchanged. Keep product websites, levels of inventory, product relationships and media imports on the admin-scope row.

Zero regular prices, zero special prices and zero fixed tier prices follow the profile's zero-price setting. The percentage limit covers changed regular, special, cost and existing tier prices of the same type. The changed-record, zero-quantity, and disabled-product limits can block an otherwise valid feed. Empty cells preserve existing values.

Sanitized descriptions support headings, paragraphs, lists, tables, inline formatting, and links. The importer removes scripts, embedded content, and HTML attributes apart from safe link destinations. Links can use HTTP, HTTPS, root-relative paths, or same-page fragments. Review the sanitized values in the preview.

### Clear optional values

Set `clear_fields` to a comma-separated list of exact Magento attribute codes on an existing product. For an individual attribute column, `__EMPTY__VALUE__` requests the same operation. For example, `clear_fields=description,meta_title` clears those values at the row's scope. Leave the corresponding value cells empty. Clearing at a store view removes its override and restores default inheritance. Clearing at admin scope removes the default value. Existing store-view overrides keep their values.

Supported core fields include descriptions, SEO title, keywords and description, manufacturer, cost, special price and its dates, and new-product dates. Supported optional merchant attributes use standard Magento EAV storage. Required attributes, protected attributes and configurable axes in use are rejected. Clearing special price checks the profile's percentage limit against the regular price. The preview identifies each affected attribute and store scope.

## Categories and attribute sets

Use slash-separated category hierarchy paths, separated by commas. A path can start with the exact website root category name. A relative path starts at the selected website root, or the first assigned website root when that website is unavailable. Use `create_categories=1` to create missing categories during append or replace. The default `category_action=append` keeps existing assignments. Set `category_action=replace` to retain exactly the listed assignments or `category_action=unassign` to remove the listed assignments. For example, `category_action=unassign` with `categories=Catalog/End of Season` removes that membership while retaining the category record.

Unassignment also accepts a path starting at the root of a website the product no longer uses. Relative unassignment paths start at the selected profile website root.

Set `create_attribute_set=1` together with the new name in `attribute_set_code` to create a set based on Magento's default product attribute set. Existing attribute sets can be referenced without this field.

Use existing attribute codes directly as columns or supply `additional_attributes` as comma-separated `code=value` entries. Use direct columns for values containing commas. Use `|` or commas between multiselect entries. Resolve dropdown and multiselect values using exact option labels or numeric option IDs.

To create an attribute or append options to a matching merchant-defined attribute, supply `attribute_definitions` on the admin row. The field accepts a JSON array of objects. Each object has a `code`, a `label`, a `type`, an optional `scope` and an optional `options` array. Supported types are `text`, `textarea`, `select`, `multiselect`, `boolean`, `price`, and `date`. Supported scopes are `global`, `website`, and `store`. The default is global. The import assigns the attribute to the row's set. Repeat a new definition on each row that uses its new attribute or options in the same feed.

```json
[{"code":"kit_size","label":"Kit size","type":"select","scope":"global","options":["Small","Large"]}]
```

## Relationships and composite products

Reference existing SKUs or SKUs created in the same feed, regardless of row order.

- **Related, upsell and cross-sell products** use `related_skus`, `upsell_skus` and `crosssell_skus`. Enter comma-separated SKUs. Optional position columns `related_position`, `upsell_position`, and `crosssell_position` use parallel comma-separated integers.
- **Configurable products** use `configurable_attributes` for the comma-separated global dropdown axes. Put the parent SKU in each simple or virtual child's `parent_sku` column and include the parent row in the same feed. List exact child SKUs in `configurable_children`, or use Magento's `configurable_variations` format, such as `sku=shirt-s,kit_size=Small|sku=shirt-l,kit_size=Large`. Each child needs a distinct combination of option values. Optional `configurable_variation_labels` takes `code=Label` entries. Once children exist, the parent retains its variation axes. The default `configurable_children_action=append` keeps existing children. Use `replace` to retain exactly the requested children. Use `unassign` with `configurable_children` to detach specific children. The children remain as separate products.
- **Grouped products** use `associated_skus` in the form `child-a=2,child-b=1`, where the number is the default quantity. Use a unique child SKU for each entry.
- **Bundles** use `bundle_values` in Magento's `name=Option,type=dropdown,required=1,sku=child,default_qty=1,default=1` syntax. Separate selection records with `|`. A JSON array of selection objects is also accepted. Options can use `select`, `radio`, `checkbox`, or `multi`. New entries append or update selections by option title and exact child SKU. Existing option type, required state, and position stay fixed.
- **Downloadable products** use `downloadable_links` or `downloadable_samples` with an entry such as `title=Guide,url=https://example.com/guide.pdf,downloads=2`. Separate multiple entries with `|` or use a JSON array of objects. Magento must allow the exact domain using its downloadable domain whitelist. Import saves the HTTPS references without requesting them. Existing resources keep their type and URL. Uploads of downloadable files use Magento's native product editor.

Explicit relationship actions require a nonempty target list and an admin-scope row. `append` adds targets, `replace` makes the supplied list the complete assignment, and `unassign` removes only the named targets. The preview shows current and planned membership using category and website IDs and configurable child SKUs with product IDs. Review any removed members before approval. Magento keeps at least one storefront website per product and at least one child per configurable parent. The importer blocks website removals or configurable-child detachments that affect active carts. Composite children must belong to every website used by the parent. When a current parent relationship prevents website removal, detach the dependent relationship in a separate approved run first. Required custom product options on configurable and bundle children are incompatible with the importer.

### Native custom options

Use `custom_options` on an admin-scope row to append or update Magento product custom options by exact option title. Supported types are `field`, `area`, `drop_down`, `radio`, `checkbox`, `multiple`, `date`, `date_time`, and `time`. Supply `type` for new options. Optional fields are `required`, `sort_order`, `max_characters` for text fields, and `price`, `price_type`, and `sku` for options without choices. Use `fixed` or `percent` for the price type.

For choice options, put `title`, `sort_order`, `price`, `price_type`, and `sku` on each entry in `values`. Use unique titles within an option. The importer keeps existing option types, choices, and options outside the feed. A new choice option needs at least one value.

```json
[
  {"title":"Engraving","type":"field","max_characters":30,"price":4.5},
  {"title":"Finish","type":"drop_down","values":[{"title":"Matt"},{"title":"Glossy","price":3}]}
]
```

### Generate simple variants from a parent row

Set `generate_variations` on an admin-scope configurable parent to create simple child rows during planning. The JSON object specifies child option combinations in `variants`. Each child uses its explicit `sku` or the parent object's `sku_pattern`. Patterns support `{parent}` and variation attribute placeholders such as `{kit_size}`. Option labels are lowercased and their punctuation is replaced with hyphens when used in a SKU.

Specify common child values such as `price` and `weight` in `defaults`, and use each variant's `fields` object to override them. Generated rows inherit the parent's attribute set, attribute definitions, websites, online status, tax class, description and meta description when present. A child uses the parent name and its option values when its own name is omitted. Child visibility defaults to **Not Visible Individually**. Existing generated SKUs must already be children of that parent with matching option values. Duplicate SKUs in the feed are blocked before planning. Generation accepts up to 100 children per parent and 1,000 per feed, within a 16 MiB expansion budget. Each generated row counts toward the catalog change limit.

See the [generated variant JSON example](examples/advanced/generated-variants.json).

## Media

Stage product images under `pub/media/import/kramkit-product-import` or use approved HTTPS image URLs through a profile's media connection. Use relative paths or approved URLs in `base_image`, `small_image`, `thumbnail_image`, `swatch_image` and `additional_images`. The importer accepts JPEG, PNG and GIF files with matching extensions, at most 10 MiB each and up to 25 megapixels. See [Product images](Media.md) for configuration and source rules.

Use the corresponding label columns and optional comma-separated `additional_image_labels`. Set `hide_from_product_page` to a comma-separated list of staged images to hide. Files are identified by content. Repeating an import with the same image bytes does not add duplicate gallery entries. A new source image appends an entry and updates the requested roles. Keep old source files until the approved run finishes.

## Tier pricing

One tier uses Magento's `tier_price_website`, `tier_price_customer_group`, `tier_price_qty`, `tier_price` and optional `tier_price_value_type` columns. For multiple quantity breaks, use the `tier_prices` JSON helper.

```json
[{"website":"all","group":"ALL GROUPS","qty":3,"price":8.75,"type":"fixed"}]
```

Use `fixed` or `discount`. Bundle tiers use discounts. Magento website-specific prices require website price scope. Updates merge by website, customer group and quantity. Existing quantity breaks outside the feed remain in place.

## Examples and operational boundaries

The [catalog JSON example](examples/advanced/catalog.json) uses Magento headers for a small configurable set and a localized store view. Replace the website, store view and SKUs with values appropriate to the target installation.

Catalog feeds preserve products, product types and fields outside the feed. Unsupported populated fields are reported as validation errors. Magento's index and cache configuration governs when storefront views refresh.

### Selective reversal

Use an eligible completed Catalog run and select the applied update rows to reverse. The preview shows changes available to restore and lists fields that require manual review. Older Catalog runs and newly created products lack reversible history.

A website rollback requires the exact saved assignment and website codes. It blocks conflicting edits, active carts on a removed site, and incompatible parent or child dependencies. A simultaneous variation membership change excludes the website operation. Reversal can restore supported cleared product attribute values and store-view overrides. It can reverse category additions and removals, including prior positions, while preserving other memberships. It can restore configurable child membership when the variation axes and imported associations still match and the restored membership is valid. It can also restore related, upsell and cross-sell links, detach newly added gallery images without image roles, and restore custom option settings or remove new options. Category records, image files and attribute definitions remain available. Option removals require that no cart uses the imported option. Edits to configurable axes, grouped and bundle structures, image roles and existing gallery entries, existing options with new choices, URL keys, inventory, and tier prices require manual review.

If a selected value or dependency has changed since the run, review the conflict before applying a reversal. Unrelated product edits and associations remain in place.
