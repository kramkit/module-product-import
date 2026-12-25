# Product images

Import product images on admin-scope rows in Catalog mode. Use `base_image`, `small_image`, `thumbnail_image`, `swatch_image`, or `additional_images`. Separate additional image sources with commas. Use the corresponding label columns or comma-separated `additional_image_labels`. List supplied sources in `hide_from_product_page` to hide those entries from the gallery.

Images must be decodable JPEG, PNG, or GIF files with matching filename extensions, up to 10 MiB and 25 million pixels per image.

## Synchronize gallery visibility

The default gallery_action is append. With gallery_action set to sync, supply the complete visible image list for the product. Sync hides omitted images in the admin-scope gallery and shows returning images unless they are explicitly hidden. Provide a replacement for any role on an omitted visible image. Sync requires at least one supplied image. It preserves gallery files and videos. Store-specific overrides may still affect the storefront. Review role and visibility changes manually when rolling back.

## Local files

Place images under `pub/media/import/kramkit-product-import`. Use paths relative to that directory, for example `winter/boots-front.jpg`. Publish staged files by atomic rename and keep them available until the approved run completes. Use regular files with no symbolic or hard links.

## HTTPS images

Add a deployment connection under `kramkit_product_import/connections` in `app/etc/env.php`. Use a dedicated directory on the supplier's HTTPS image host.

```php
'kramkit_product_import' => [
    'connections' => [
        'catalog_media' => [
            'type' => 'media',
            'host' => 'images.supplier.com',
            'path_prefix' => '/catalog/',
        ],
    ],
],
```

Set **Media Connection Alias** in the profile to `catalog_media`, or use `"media_connection": "catalog_media"` in a profile definition. Use the full URL in an image column, for example `https://images.supplier.com/catalog/winter/boots-front.jpg`. The same row can reference local and HTTPS images.

Use one exact public host, the standard HTTPS port, and a path inside the configured directory. Each path segment can contain ASCII letters, digits, `.`, `_`, `-`, and `~`. Use the final URL with no encoded segments, query strings, credentials, or fragments. Redirects are blocked. The importer checks DNS addresses, verifies TLS, and downloads into a temporary private file that is removed after each request.

## Preview and apply

Review image changes in the catalog preview. The importer identifies matching content by its SHA-256 digest. Identical sources in a row share one gallery entry and combine their requested image roles. When several sources carry a label for the same content, supply a single shared label. If any of those sources is marked hidden, the shared gallery entry is hidden.

When the same bytes are already associated with the product, the importer reuses the existing gallery entry. It checks approved source bytes again before saving. If a source changes or becomes unavailable, correct the source and create a fresh preview.
