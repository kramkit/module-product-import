# Supplier connections in Magento Admin

Open **System > Data Transfer > Product Import**, then follow **Supplier Connections** from the import profile. Grant **Manage Supplier Connections** only to operators who should create connections, rotate credentials and test access. The profile's existing permissions govern attaching an alias and running or scheduling imports.

1. Choose a type and enter the supplier's file location. Use a unique alias with 1–64 lowercase letters, digits, underscores or hyphens.
2. Choose the authentication method and enter a dedicated credential with read-only access to the intended file.
3. Save, then choose **Test Saved Connection**. A successful test verifies read access to supplier file data. A normal import preview is still required to check the file format, field mapping, completeness and catalog changes.
4. Enter the saved alias in the import profile's **Supplier Connection Alias** field. Set the inbox filename and format to match the source, such as `items.csv` for Google Sheets.

| Type | Destination | Authentication |
| --- | --- | --- |
| HTTPS File | Direct public HTTPS URL on port 443. Use the final file URL, without a query string, embedded credentials or fragment. | Public file, HTTP Basic or bearer token. |
| SFTP File | Public hostname on port 22, absolute path and verified OpenSSH SHA256 host-key fingerprint. Obtain the fingerprint from the supplier through a trusted channel. | Username and password, or username and private key with an optional passphrase. |
| AWS S3 Object | Commercial AWS region, bucket and object key. | AWS access key ID and secret access key. For temporary credentials, also enter the session token and rotate all three when it expires. |
| Google Sheets | Spreadsheet ID. The first sheet exports as CSV. | Bearer token with Google Drive export permission. |
| Google Drive | File ID. Use a downloadable file such as CSV or JSON. | Bearer token with file read permission. |
| Dropbox | Absolute Dropbox file path. | Bearer token with file read permission. |

Use [deployment configuration](Ingestion.md) for paginated REST, GraphQL, SOAP, OneDrive, OAuth refresh, nonstandard SFTP ports and product image hosts. Existing deployment aliases remain available and take precedence over Admin aliases. They appear in the connection list without their settings or credentials.

## Credential rotation and outbound access

Magento encrypts both the saved connection configuration and credentials with its installation key. The edit page shows whether a credential is saved. To retain it, leave the credential field blank. Changing the destination or authentication clears previously saved credentials and requires entering credentials for the changed connection. To remove an optional passphrase or AWS session token while keeping the destination, select **Clear saved credential**. Keep Magento's cryptographic key available when restoring a database backup.

The transport resolves each custom destination to public addresses and pins the connection to a checked address. HTTPS verifies the certificate and hostname. SFTP verifies the host key before authenticating. HTTP proxies, redirects and HTTPS user information are disabled. Hosted providers use their configured API endpoints.

Deployment administrators can restrict Admin-managed HTTPS and SFTP to a list of exact lowercase hostnames. Add this array alongside `connections` under `kramkit_product_import` in `app/etc/env.php`. An empty array disables those Admin-managed destinations. This setting also applies to previously saved Admin aliases when they are used for a test or an import.

~~~php
'admin_connection_hosts' => ['feed.supplier.example.com', 'sftp.supplier.example.com'],
~~~

The test uses a short HTTPS request or reads one byte from a regular SFTP file. It discards the sample, changes no inbox or catalog state and returns no remote response text. Use **Test Saved Connection** again after rotating a credential.

## Verification

Run the focused connection checks with a Magento 2.4 installation's Composer autoloader. The checks use Magento encryption, in-memory settings and storage doubles, and transport doubles. They require no database or supplier account.

~~~sh
php Test/Ingestion/ManagedConnections.php /absolute/path/to/magento/vendor/autoload.php
~~~
