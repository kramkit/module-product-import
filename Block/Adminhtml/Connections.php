<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Block\Adminhtml;

use KramKit\ProductImport\Model\Transport\ConnectionFields;

class Connections extends Workspace
{
    public function types(): array
    {
        return [
            'https' => __('HTTPS File'),
            'sftp' => __('SFTP File'),
            's3' => __('AWS S3 Object'),
            'google_sheets' => __('Google Sheets'),
            'google_drive' => __('Google Drive'),
            'dropbox' => __('Dropbox'),
        ];
    }

    public function authenticationMethods(): array
    {
        return [
            'none' => __('Public File'),
            'basic' => __('HTTP Basic'),
            'bearer' => __('Bearer Access Token'),
            'password' => __('SFTP Password'),
            'key' => __('SFTP Private Key'),
            'aws' => __('AWS Access Keys'),
        ];
    }

    public function fieldLabels(): array
    {
        return [
            'url' => __('HTTPS File URL'),
            'host' => __('SFTP Hostname'),
            'port' => __('SFTP Port'),
            'path' => __('Absolute File Path'),
            'username' => __('Username'),
            'host_key' => __('Trusted SHA256 Host Key Fingerprint'),
            'region' => __('AWS Region'),
            'bucket' => __('S3 Bucket'),
            'key' => __('S3 Object Key'),
            'spreadsheet_id' => __('Spreadsheet ID'),
            'file_id' => __('Drive File ID'),
        ];
    }

    public function secretLabels(): array
    {
        return [
            'password' => __('Password'),
            'bearer_token' => __('Bearer Access Token'),
            'private_key' => __('SFTP Private Key'),
            'key_passphrase' => __('SFTP Key Passphrase'),
            'access_key_id' => __('AWS Access Key ID'),
            'secret_access_key' => __('AWS Secret Access Key'),
            'session_token' => __('AWS Session Token'),
        ];
    }

    public function initialization(): string
    {
        return json_encode(['KramKit_ProductImport/js/connections' => ['types' => ConnectionFields::TYPES]], JSON_THROW_ON_ERROR);
    }

    public function canViewProfiles(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductImport::view');
    }
}
