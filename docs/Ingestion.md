# Supplier feeds and connections

Each import profile uses a private file in `var/import/kramkit_product_import/`. Choose a unique filename of up to 128 characters. Start with an ASCII letter or digit, then use letters, digits, underscores or hyphens and one lowercase extension. The filename selects the reader. The same directory must be visible to Admin, cron and CLI processes.

Leave `connection` empty for a browser upload or a file supplied by a trusted local process. Uploads must match the filename's extension. The file must also fit the PHP request and upload limits. For filesystem delivery, write the complete file in the inbox filesystem with restrictive permissions and atomically rename it to the profile filename. The inbox accepts only regular files with a single filesystem link.

## File formats

| Extension | Input contract |
| --- | --- |
| `.csv` | The first nonblank record supplies unique, nonempty column names. Each data record must have the same number of fields. Enclose a value in double quotes to include a delimiter or line break. Double an embedded quote. Select comma, semicolon, tab, pipe or automatic detection. Automatic detection checks the header and up to five data records. Choose the delimiter explicitly when the sample is ambiguous. |
| `.tsv` | The same quoted record syntax, with a tab delimiter. |
| `.json` | A UTF-8 array of record objects. Provide `record_path` when the array is inside an envelope. Scalar strings, numbers and Booleans become strings, and null becomes an empty string. Number spelling is preserved, including trailing decimal zeros. Nested objects inside a row become dotted field names. Nested arrays produce zero-based dotted names such as `offers.0.cost`. Use an explicit mapping. The record field limit still applies. |
| `.xml` | Streaming XML records. The default path is `products.product`. Set `record_path` for other structures, including the root name. Child elements become field names, nested elements become dotted names, and attributes use `@` before the attribute name. Prefixes are matched as written in the file. Record elements cannot contain mixed text and child elements. XML document types and custom entities are rejected. |
| `.xlsx` | A worksheet from the workbook's first sheet entry. The first nonblank row supplies the headers and missing cells become empty strings. Cells preserve the stored scalar value, including text IDs with leading zeros. Number styles and formatted displays are ignored. Dates stored as workbook serial numbers remain serial numbers. Formulas use stored results and must have a usable cached value. |
| `.ods` | The first worksheet. Headers, blank cells and formulas follow the same rules as XLSX. Typed date, time, numeric and Boolean values use the workbook's stored values. |
| `.zip` | Exactly one CSV, TSV, JSON, XML, XLSX or ODS file may appear in the archive. Other regular metadata files are allowed. The selected member may appear in a directory. Absolute paths, drive paths, traversal, links, duplicate names and encrypted entries are rejected. |
| `.gz` | One complete gzip member. The reader recognizes XML, JSON and workbook signatures and treats other input as delimited text. Use the delimiter setting for compressed TSV. Use ZIP with a named member when the input is ambiguous. |

For CSV and TSV, available `encoding` values are `auto`, `UTF-8`, `UTF-16LE`, `UTF-16BE`, `Windows-1252` and `ISO-8859-1`. Automatic mode checks the byte-order mark and UTF-16 byte patterns, then checks UTF-8 and falls back to Windows-1252. Select the encoding explicitly if the supplier uses Latin-1 or sends ambiguous bytes. XML uses its native encoding declaration. JSON requires UTF-8.

A record path has up to 32 dot-separated names and 256 characters. Use ASCII letters, digits, underscores, colons or hyphens within each component. For example, `data.products` selects the JSON array in [catalog.json](examples/ingestion/catalog.json). `catalog.items.product` selects the repeated XML element in [catalog.xml](examples/ingestion/catalog.xml). Use the flattened field names in profile mappings.

### Limits

- Each file and each ZIP or gzip expansion is limited to 512 MiB. ZIP accepts up to 4,096 entries. Workbooks use temporary disk space for XML and shared strings.
- Streaming accepts up to 2,000,000 records, 512 fields per record, 256 bytes per field name and 16 KiB per field value. Workbooks remain subject to their format's limits. JSON nesting is limited to 32 levels, XML nesting to 64.
- CSV reading is bounded in memory independently of the record count. Delimited files with automatic encoding detection take an initial encoding pass when they do not carry a recognized marker. Archive processing and XLSX shared strings use operating system temporary files, so the Magento user needs enough temporary disk space.
- Parse errors identify the record or worksheet row when available. Validate the first records before scheduling an import. A transport can successfully download a response that later fails format or mapping validation.

## Remote connections

Define connections under `kramkit_product_import/connections` in the Magento deployment configuration. Enter only the matching alias into the import profile's `connection` field. Use 1–64 ASCII letters, digits, underscores or hyphens for aliases. For supported file transports, authorized operators can also define [encrypted supplier connections](Connections.md) in Magento Admin. Deployment aliases take precedence.

Any documented secret can use either `<secret>_env`, the name of a variable exported to the PHP process, or `<secret>_encrypted`, a value returned by Magento `EncryptorInterface::encrypt()` in that installation. Choose one source per secret. Make the variable available to all execution methods used by the profile, including cron. Keep tokens, passwords, keys, and AWS credentials out of URLs and profile exports. The [deployment example](examples/ingestion/connections.php) lists environment aliases and contains no credentials.

| Type | Configure in deployment | Credentials |
| --- | --- | --- |
| `https` | `url`, the final public HTTPS URL on port 443 for a GET request. Use the matching file extension for the response body, for example `.json` for a REST response. | Optional `bearer_token`, or a configured `username` and `password` for Basic authentication. |
| `sftp` | `host`, optional integer `port` (22 by default), `path` as an absolute remote file path, `username` and `host_key` as the trusted OpenSSH `SHA256:…` fingerprint. Verify the fingerprint independently with the supplier before using it. | `password` or `private_key`, with optional `key_passphrase` for an encrypted private key. |
| `google_sheets` | `spreadsheet_id` and a profile filename ending in `.csv`. Use the comma delimiter. Exports the first sheet via the Google Drive API, subject to its 10 MB export limit. | `bearer_token`, an OAuth access token with Drive export access to the spreadsheet. Supply a current token or configure the refresh grant described below. |
| `s3` | `region`, `bucket` and `key`. Use a commercial AWS region and a standard S3 bucket. Requests go directly to the region's AWS endpoint. | `access_key_id`, `secret_access_key` and optional `session_token`. Grant `s3:GetObject` for the specified object. Renew temporary credentials externally before expiry. |

Remote hosts must be fully qualified public DNS names. The downloader checks resolved addresses and pins the connection to a checked address. HTTPS verifies the certificate and hostname. Redirects and network proxies are disabled, and SFTP verifies the configured host key before sending credentials. Remote downloads replace the inbox file only after the transfer completes.

SFTP uses `phpseclib/phpseclib:^3`. S3 uses `aws/aws-sdk-php:^3` for AWS Signature V4. Install the library matching the connection type. The HTTPS, Google Sheets and S3 sources use PHP cURL. The format readers use PHP mbstring, XMLReader, ZipArchive, and zlib.

## Verification

Run from the module root.

```sh
php Test/Unit/FeedReaderStandalone.php
php Test/Ingestion/Acceptance.php
```

Pass the path to Magento's `vendor/autoload.php` to include AWS request signing in the local ingestion suite. The suite generates local fixtures, exercises transport dispatch with stubs and reads one million quoted CSV records with an 8 MiB peak memory growth budget. It requires no supplier accounts or network access.

## API and cloud sources

Deployment administrators own custom API endpoints, query definitions and refresh settings. Use a dedicated read-only integration account. Verify permissions, response shape and supplier timestamps with a small staging delivery before turning on schedules. Configuration examples below are entries inside the connections array. No example contains a working account.

~~~php
'warehouse_pages' => [
    'type' => 'rest',
    'url' => 'https://stock.example.com/v1/items',
    'bearer_token_env' => 'WAREHOUSE_ACCESS',
    'items_path' => 'data.items',
    'page_size' => 500,
    'page_param' => 'page',
    'size_param' => 'limit',
    'since_param' => 'modified_since',
],
'warehouse_graph' => [
    'type' => 'graphql',
    'url' => 'https://stock.example.com/graphql',
    'query' => 'query Items($first: Int!, $after: String) { items(first:$first, after:$after) { nodes { sku qty } pageInfo { hasNextPage endCursor } } }',
    'items_path' => 'data.items.nodes',
    'next_path' => 'data.items.pageInfo.endCursor',
    'more_path' => 'data.items.pageInfo.hasNextPage',
    'bearer_token_env' => 'WAREHOUSE_ACCESS',
],
'warehouse_xml' => [
    'type' => 'soap',
    'url' => 'https://stock.example.com/service',
    'read_only' => true,
    'action' => 'urn:warehouse:GetItems',
    'request' => '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><GetItems xmlns="urn:warehouse"/></s:Body></s:Envelope>',
],
'retail_drive' => [
    'type' => 'google_drive',
    'file_id' => 'REPLACE_WITH_DRIVE_FILE_ID',
    'token_url' => 'https://oauth2.googleapis.com/token',
    'client_id' => 'REPLACE_WITH_CLIENT_ID',
    'client_secret_env' => 'WAREHOUSE_CLIENT_SECRET',
    'refresh_token_env' => 'WAREHOUSE_REFRESH',
    'credential_version' => 1,
],
'retail_dropbox' => [
    'type' => 'dropbox',
    'path' => '/Exports/stock.csv',
    'bearer_token_env' => 'DROPBOX_ACCESS',
],
'retail_onedrive' => [
    'type' => 'onedrive',
    'file_id' => 'REPLACE_WITH_ITEM_ID',
    'download_hosts' => ['approved-download-host.example.com'],
    'bearer_token_env' => 'ONEDRIVE_ACCESS',
],
~~~

Use a .json inbox without a record path for paginated APIs. Page numbers start at one and continue until an empty list. For REST cursors configure next_path, cursor_param and optionally a Boolean more_path. GraphQL uses first and after variables. Reject partial responses, repeated pages, invalid cursors and requests exceeding page_limit (default 1,000). Each API response must fit in 4 MiB. The assembled file is subject to the normal feed limits. Use quoted strings for monetary values and long or padded identifiers. API page assembly re-encodes JSON numbers. SOAP uses a single fixed, read-only XML request and a matching response record path. Never include secrets in the request body.

An optional since_param sends a UTC timestamp for a delta feed. The watermark uses the earlier of retrieval and run start for the last completed, quarantine-free delivery on the same revision, with a 60-second overlap. An unavailable baseline falls back to a full request. Require a reliable supplier modification clock and set the row-count, layout and shrink limits for the expected delta pattern. An empty delivery still stops for review. Full supplier sourcing snapshots prohibit incremental reads. Automatic HTTPS retries are limited to two retries on selected transient failures. Token requests and SOAP posts are excluded.

The [Drive file download](https://developers.google.com/workspace/drive/api/guides/manage-downloads) source reads ordinary files. Use google_sheets for spreadsheet export. [OneDrive content](https://learn.microsoft.com/en-us/graph/api/driveitem-get-content?view=graph-rest-1.0) uses the signed content URL for a delegated user and requires an exact content host allowlist. The signed URL receives no Graph authorization header. The Dropbox adapter reads a deployment-defined file path.

For automatic refresh, configure an HTTPS token_url for a confidential OAuth client, client_id, client_secret_env and refresh_token_env. Use the provider's documented grant, for example [Google OAuth](https://developers.google.com/identity/protocols/oauth2/web-server) or [Dropbox OAuth](https://developers.dropbox.com/oauth-guide). Provision the initial grant outside Magento. Each retrieval requests a fresh token. If the server rotates the refresh token, the replacement is encrypted with Magento's encryptor in the module's token table. Use a new credential_version when replacing an authorization grant. Revoke old grants at the provider. Protect database backups and Magento's deployment encryption key separately.

Run the local adapter and template checks with the following command.

~~~sh
php Test/Ingestion/Providers.php
~~~
