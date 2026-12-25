<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Transport;

use InvalidArgumentException;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Encryption\EncryptorInterface;

class ConnectionFields
{
    public const TYPES = [
        'https' => [
            'fields' => ['url'],
            'auth' => ['none' => [], 'basic' => ['password'], 'bearer' => ['bearer_token']],
        ],
        'sftp' => [
            'fields' => ['host', 'port', 'path', 'username', 'host_key'],
            'auth' => ['password' => ['password'], 'key' => ['private_key', 'key_passphrase']],
        ],
        's3' => [
            'fields' => ['region', 'bucket', 'key'],
            'auth' => ['aws' => ['access_key_id', 'secret_access_key', 'session_token']],
        ],
        'google_sheets' => [
            'fields' => ['spreadsheet_id'],
            'auth' => ['bearer' => ['bearer_token']],
        ],
        'google_drive' => [
            'fields' => ['file_id'],
            'auth' => ['bearer' => ['bearer_token']],
        ],
        'dropbox' => [
            'fields' => ['path'],
            'auth' => ['bearer' => ['bearer_token']],
        ],
    ];

    private const OPTIONAL_SECRETS = ['key_passphrase', 'session_token'];

    public function __construct(
        private readonly NetworkPolicy $network,
        private readonly DeploymentConfig $deployment,
        private readonly EncryptorInterface $encryptor,
        private readonly S3Request $s3,
        private readonly SftpClient $sftp
    ) {
    }

    public function alias(mixed $alias): string
    {
        if (!is_string($alias) || !preg_match('/^[a-z0-9_-]{1,64}$/D', $alias)) {
            throw new ConnectionInputException('Use 1–64 lowercase letters, digits, underscores or hyphens for the connection alias.');
        }
        return $alias;
    }

    public function revision(mixed $revision): int
    {
        $number = filter_var($revision, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967294]]);
        if ($number === false) {
            throw new ConnectionInputException('Reload the supplier connection before continuing.');
        }
        return $number;
    }

    public function deploymentAliases(): array
    {
        $settings = $this->deployment->get('kramkit_product_import/connections');
        if (!is_array($settings)) {
            return [];
        }
        $aliases = [];
        foreach (array_keys($settings) as $key) {
            $alias = (string)$key;
            if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $alias)) {
                $aliases[] = $alias;
            }
        }
        return $aliases;
    }

    public function reserved(string $alias): bool
    {
        return $this->deployment->get('kramkit_product_import/connections/' . $alias) !== null
            || in_array($alias, array_map('strtolower', $this->deploymentAliases()), true);
    }

    public function normalize(#[\SensitiveParameter] array $input, #[\SensitiveParameter] array $previous): array
    {
        $type = $this->value($input, 'type', 24);
        $auth = $this->value($input, 'auth', 16);
        if (!isset(self::TYPES[$type]['auth'][$auth])) {
            throw new ConnectionInputException('Choose an available connection type and authentication method.');
        }
        $settings = ['type' => $type, 'auth' => $auth];
        $fields = self::TYPES[$type]['fields'];
        if ($type === 'https' && $auth === 'basic') {
            $fields[] = 'username';
        }
        foreach ($fields as $field) {
            $settings[$field] = $this->value($input, $field, 4096);
        }
        $this->validateDestination($settings);

        $credentials = self::TYPES[$type]['auth'][$auth];
        $before = array_intersect_key($previous, $settings);
        $sameDestination = $before === $settings;
        foreach ($credentials as $name) {
            $secret = $input[$name] ?? '';
            $remove = ($input['clear_' . $name] ?? '') === '1';
            if (
                !is_string($secret) || strlen($secret) > 32768 || str_contains($secret, "\0")
                || ($name !== 'private_key' && preg_match('/[\x00-\x1f\x7f]/', $secret))
                || ($name === 'bearer_token' && preg_match('/\s/', $secret))
                || ($remove && !in_array($name, self::OPTIONAL_SECRETS, true))
                || ($remove && $secret !== '')
            ) {
                throw new ConnectionInputException('Enter a valid credential or select its clear option.');
            }
            if ($secret !== '') {
                $settings[$name . '_encrypted'] = $this->encryptor->encrypt($secret);
            } elseif (!$remove && $sameDestination && isset($previous[$name . '_encrypted'])) {
                $settings[$name . '_encrypted'] = $previous[$name . '_encrypted'];
            } elseif (!in_array($name, self::OPTIONAL_SECRETS, true)) {
                throw new ConnectionInputException('Enter required credentials when creating a connection or changing its destination or authentication.');
            }
        }
        return $settings;
    }

    private function enforceHost(string $host): void
    {
        $allowed = $this->deployment->get('kramkit_product_import/admin_connection_hosts');
        if ($allowed !== null && (!is_array($allowed) || !in_array($host, $allowed, true))) {
            throw new ConnectionInputException('The destination hostname is outside the deployment allowlist for Admin connections.');
        }
    }

    public function enforceDestination(#[\SensitiveParameter] array $settings): void
    {
        if ($settings['type'] === 'https') {
            $this->enforceHost($this->network->httpsHost($settings['url']));
        } elseif ($settings['type'] === 'sftp') {
            $this->enforceHost($this->network->hostname($settings['host']));
        }
    }

    private function validateDestination(#[\SensitiveParameter] array &$settings): void
    {
        try {
            switch ($settings['type']) {
                case 'https':
                    if (strpos($settings['url'], '?') !== false) {
                        throw new ConnectionInputException('Enter a direct HTTPS file URL without a query string.');
                    }
                    if ($settings['auth'] === 'basic' && (
                        $settings['username'] === '' || strlen($settings['username']) > 256
                        || str_contains($settings['username'], ':')
                    )) {
                        throw new ConnectionInputException('Enter a valid Basic authentication username.');
                    }
                    break;
                case 'sftp':
                    if ($settings['port'] !== '' && $settings['port'] !== '22') {
                        throw new ConnectionInputException('Admin-managed SFTP uses port 22.');
                    }
                    $settings['port'] = 22;
                    $this->sftp->validate($settings);
                    break;
                case 's3':
                    $this->s3->validate($settings);
                    break;
                case 'google_sheets':
                    if (!preg_match('/^[a-zA-Z0-9_-]{20,128}$/D', $settings['spreadsheet_id'])) {
                        throw new ConnectionInputException('Enter the Google spreadsheet ID.');
                    }
                    break;
                case 'google_drive':
                    if (!preg_match('/^[a-zA-Z0-9!_-]{1,256}$/D', $settings['file_id'])) {
                        throw new ConnectionInputException('Enter the Google Drive file ID.');
                    }
                    break;
                case 'dropbox':
                    if (!str_starts_with($settings['path'], '/') || strlen($settings['path']) > 2048) {
                        throw new ConnectionInputException('Enter a Dropbox file path starting with a slash.');
                    }
                    break;
            }
            $this->enforceDestination($settings);
        } catch (ConnectionInputException $error) {
            throw $error;
        } catch (InvalidArgumentException) {
            throw new ConnectionInputException('Enter a valid destination for this connection type.');
        }
    }

    private function value(#[\SensitiveParameter] array $input, string $field, int $max): string
    {
        $value = $input[$field] ?? '';
        if (!is_string($value) || strlen($value) > $max || preg_match('/[\p{Cc}]/u', $value) !== 0) {
            throw new ConnectionInputException('Check the connection fields for invalid text or length.');
        }
        return trim($value);
    }
}
