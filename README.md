# KramKit Product Import & Stock Sync for Magento 2

> [Guide](https://kramkit.com/extensions/product-import/#guide-4.0.1-rc.1) · [Screenshots](https://kramkit.com/extensions/product-import/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/product-import/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=product-import)

## 4.0.1-rc.1 · Staging release

Use local JSON profiles up to 2 MiB in the command line and CSV correction files up to 4 MiB in Admin. The importer checks the data as it reads.

Test on a staging copy before production use. Use the normal Magento deployment process and clean the affected caches.

**Version 4.0.1-rc.1** · [MIT license](LICENSE) · KramKit_ProductImport · kramkit/module-product-import

Preview supplier files, build Magento products and synchronize prices and physical stock. The module runs in your Magento installation. Every feature in this package is free, with no subscription, license check or hosted processing requirement. External services may have their own terms and costs.

## Choose your first task

| Goal | Start here |
| --- | --- |
| Inspect a new file and match supplier columns | [Admin walkthrough](docs/Admin.md) |
| Create disabled simple products | [Profile](docs/examples/profile.json) and [CSV](docs/examples/products.csv) |
| Update one or more warehouses | [Stock profile](docs/examples/stock-profile.json) and [delivery](docs/examples/warehouse.csv) |
| Check a price change limit and correct a delivery | [Price guard walkthrough](docs/Integration.md) and [corrected prices](docs/examples/prices-corrected.csv) |
| Create a configurable product with two variants | [Catalog profile](docs/examples/catalog-profile.json) and [variant template](docs/examples/advanced/generated-variants.json) |
| Preview a common workflow | [150 templates with sample input](docs/examples/templates.json) |
| Connect a remote supplier | [Encrypted connections and access checks](docs/Connections.md) |
| Generate a sample using a saved mapping | [Profile examples](docs/Samples.md) |
| Protect manual edits or apply signed stock movements | [Catalog and inventory controls](docs/Sync.md) |
| Compare a replacement profile safely | [Migration, shadow runs and activation](docs/Studio.md) |
| Schedule a sequence and recover a failed delivery | [Import automation](docs/Automation.md) |
| Migrate a catalog or connect an ERP or PIM | [REST, CLI and data formats](docs/Exchange.md) |
| Repair a changed mapping or investigate abnormal prices | [Review tools](docs/Controls.md) |
| Restrict an operator, require a second reviewer or pause under load | [Operating controls](docs/Controls.md) |
| Allocate an order and handle a rejection | [Supplier fulfillment](docs/Fulfillment.md) |
| Choose between supplier offers | [Sourcing policies and MSI forecasts](docs/Suppliers.md) |

Use **System → Data Transfer → Product Import**. Choose a staging website and a unique inbox filename. Start with scheduling off. Sample the file, verify your mappings, save the profile and upload the complete file. Preview the entire delivery and inspect the proposed values before applying. A sample alone never authorizes a write.

## Install or upgrade on staging

Use PHP and extensions compatible with your Magento release. The [Composer manifest](composer.json) targets PHP 8.2 or later within PHP 8 and Magento Framework 103.0.7 or later within 103. Enable the native Inventory modules and the catalog product types listed in the manifest. PHP requires cURL, DOM, GD, iconv, JSON, libxml, mbstring, XMLReader, ZIP and zlib. SFTP requires phpseclib 3 and S3 requires AWS SDK for PHP 3. Enable PDO SQLite for secondary file joins. KramKit Core and companion extensions are optional.

Back up the store and review pending database changes. Run Composer from the Magento root as the filesystem owner.

~~~sh
composer require kramkit/module-product-import:4.0.1-rc.1
~~~

For a manual installation, extract the ZIP into an empty `app/code/KramKit/ProductImport` directory. On upgrade, preserve the inbox and keep only one installed copy.

After installing through Composer or ZIP, enable the module and apply the Magento setup steps.

~~~sh
php bin/magento module:enable KramKit_ProductImport
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f --area adminhtml en_US
php bin/magento cache:clean config compiled_config layout block_html
php bin/magento kramkit:import list
~~~

Before upgrading, finish or reconcile outstanding imports, pause automatic delivery and stop queue consumers. Regenerate dependency injection code and restart consumers on the new release. Version 4.0.0 adds workflow, fulfillment, audit, approval and latency storage. Review role permissions for automation, supplier operations, review, audit and each exchange API capability. New workflows, supplier channels, dual approval and latency sampling require explicit setup. Rehearse a fresh preview with each restricted account before restarting schedules.

Version 3.3.0 introduced encrypted connection and field ownership tables and per-offer observation metadata. Back up the Magento encryption key securely with the database. Existing profiles retain absolute quantities, full supplier snapshots and their original field behavior. Enable deltas, lifecycle actions and field protection only after review. Review the [compatibility settings](docs/Integration.md) if another extension customizes product or inventory storage. New multi-warehouse preview reports can group adjacent records internally. Use the supported report commands to export them. Preserve a matching code and database backup for a downgrade.

When upgrading from 1.0 or 2.0, review the new safeguards. The schema upgrade retains profiles, history and the last consumed file hash. Existing settings receive defaults for new options. Run a fresh preview and reconcile the first new baseline before restoring schedules. Reports created before 2.0 lack the data for automatic reversal. Catalog reversal requires a 3.0 write snapshot. Automatic availability review applies to sourcing policies by default. Review stale offers and the policy's review switch before restarting cron. Order allocation and dispatch are disabled until a website operator enables each separately.

## Operating guides

- [Merchant workflow and safeguards](docs/Merchant.md)
- [File formats and connection setup](docs/Ingestion.md)
- [CLI, transformations, jobs and recovery](docs/Integration.md)
- [Catalog types, attributes, media, pricing and SEO](docs/Advanced.md)
- [Admin operations](docs/Operations.md)
- [Remote images](docs/Media.md)
- [Companion modules](docs/Companions.md)
- [Verification, benchmark conditions and limits](docs/Verification.md)
- [Release history](CHANGELOG.md)

Keep the private inbox, database and reports accessible only to trusted operators. Product writes can trigger other installed Magento observers. Rehearse a representative delivery and a recovery on staging before enabling production schedules.
