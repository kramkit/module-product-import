<?php

declare(strict_types=1);

return [
    'kramkit_product_import' => [
        'connections' => [
            'inventory_rest' => [
                'type' => 'https',
                'url' => 'https://suppliers.example.com/inventory.json',
                'bearer_token_env' => 'SUPPLIER_INVENTORY_BEARER_TOKEN',
            ],
            'daily_sftp' => [
                'type' => 'sftp',
                'host' => 'files.example.com',
                'port' => 22,
                'path' => '/outgoing/inventory.tsv',
                'username' => 'catalog-reader',
                'host_key' => 'REPLACE_WITH_VERIFIED_OPENSSH_SHA256_FINGERPRINT',
                'private_key_env' => 'SUPPLIER_SFTP_PRIVATE_KEY',
                'key_passphrase_env' => 'SUPPLIER_SFTP_KEY_PASSPHRASE',
            ],
            'merchandising_sheet' => [
                'type' => 'google_sheets',
                'spreadsheet_id' => 'REPLACE_WITH_THE_SPREADSHEET_ID',
                'bearer_token_env' => 'SUPPLIER_SHEETS_BEARER_TOKEN',
            ],
            'warehouse_bucket' => [
                'type' => 's3',
                'region' => 'eu-west-1',
                'bucket' => 'example-warehouse-feed',
                'key' => 'outbound/inventory.csv',
                'access_key_id_env' => 'SUPPLIER_S3_ACCESS_KEY_ID',
                'secret_access_key_env' => 'SUPPLIER_S3_SECRET_ACCESS_KEY',
                'session_token_env' => 'SUPPLIER_S3_SESSION_TOKEN',
            ],
        ],
    ],
];
