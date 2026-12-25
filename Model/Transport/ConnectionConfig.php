<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Transport;

use InvalidArgumentException;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Encryption\EncryptorInterface;

class ConnectionConfig
{
    public function __construct(
        private readonly DeploymentConfig $deployment,
        private readonly EncryptorInterface $encryptor,
        private readonly ?ManagedConnections $managed = null
    ) {
    }

    public function get(string $alias): array
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $alias)) {
            throw new InvalidArgumentException('Invalid supplier connection alias.');
        }
        $settings = $this->deployment->get('kramkit_product_import/connections/' . $alias);
        if (is_array($settings)) {
            return $settings;
        }
        $settings = strtolower($alias) === $alias ? $this->managed?->get($alias) : null;
        if ($settings === null) {
            throw new InvalidArgumentException('The supplier connection alias is missing from connection settings.');
        }
        return $settings;
    }

    public function secret(#[\SensitiveParameter] array $settings, string $name, bool $required = true): ?string
    {
        if (array_key_exists($name, $settings)) {
            throw new InvalidArgumentException('Store supplier credentials using encrypted values or environment variable aliases.');
        }
        $encrypted = $settings[$name . '_encrypted'] ?? null;
        $variable = $settings[$name . '_env'] ?? null;
        if ($encrypted !== null && $variable !== null) {
            throw new InvalidArgumentException('Choose one credential source per supplier secret.');
        }
        if ($encrypted !== null) {
            if (
                !is_string($encrypted) || strlen($encrypted) > 65536
                || !preg_match('/^[0-9]{1,8}:3:[a-zA-Z0-9+\/=]+$/D', $encrypted)
            ) {
                throw new InvalidArgumentException('Use a value encrypted with Magento EncryptorInterface::encrypt.');
            }
            try {
                $secret = $this->encryptor->decrypt($encrypted);
            } catch (\Throwable) {
                throw new InvalidArgumentException('Could not decrypt the configured supplier credential.');
            }
        } elseif ($variable !== null) {
            if (!is_string($variable) || !preg_match('/^[A-Z][A-Z0-9_]{0,127}$/D', $variable)) {
                throw new InvalidArgumentException('Invalid supplier credential environment variable alias.');
            }
            $secret = getenv($variable, true);
        } elseif (!$required) {
            return null;
        } else {
            $secret = null;
        }

        if (!is_string($secret) || $secret === '' || strlen($secret) > 32768 || str_contains($secret, "\0")) {
            throw new InvalidArgumentException('The configured supplier credential is missing or invalid.');
        }
        return $secret;
    }
}
