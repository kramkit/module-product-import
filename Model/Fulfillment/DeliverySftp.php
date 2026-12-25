<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use KramKit\ProductImport\Model\Transport\NetworkPolicy;
use KramKit\ProductImport\Model\Transport\SftpClient;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

class DeliverySftp
{
    public function __construct(private readonly NetworkPolicy $network, private readonly SftpClient $settings)
    {
    }

    public function upload(#[\SensitiveParameter] array $destination, string $reference, string $payload): void
    {
        if (!class_exists(SFTP::class)) {
            throw new \InvalidArgumentException('Install phpseclib/phpseclib ^3 for SFTP purchase delivery.');
        }
        [$host, $port, $directory, $fingerprint, $username] = $this->settings->validate($destination['settings']);
        $address = $this->network->pin($host);
        $client = new SFTP(str_contains($address, ':') ? '[' . $address . ']' : $address, $port, 5);
        $directory = rtrim($directory, '/');
        $final = $directory . '/' . $reference . '.json';
        $staged = $directory . '/.purchase-' . bin2hex(random_bytes(16)) . '.part';
        $stageTouched = false;
        try {
            $key = $client->getServerPublicHostKey();
            $parts = is_string($key) ? explode(' ', $key, 2) : [];
            $binary = base64_decode($parts[1] ?? '', true);
            if ($binary === false || $binary === '' || !hash_equals($fingerprint, 'SHA256:' . rtrim(base64_encode(hash('sha256', $binary, true)), '='))) {
                throw new \InvalidArgumentException('The SFTP purchase host key did not match.');
            }
            $credential = $destination['private_key']
                ? PublicKeyLoader::loadPrivateKey($destination['credential'], $destination['passphrase'] ?? false)
                : $destination['credential'];
            if (!$client->login($username, $credential)) {
                throw new \InvalidArgumentException('Could not authenticate the SFTP purchase connection.');
            }
            $client->disableStatCache();
            $directoryEntry = $client->lstat($directory);
            if (!is_array($directoryEntry) || ($directoryEntry['type'] ?? 0) !== 2 || $client->lstat($final) !== false) {
                throw new \RuntimeException('Reconcile any existing destination file before sending the purchase.');
            }
            $stageTouched = true;
            if (!$client->put($staged, $payload) || $client->lstat($final) !== false || !$client->rename($staged, $final)) {
                throw new \RuntimeException('Could not confirm atomic SFTP purchase publication.');
            }
            $stageTouched = false;
        } finally {
            try {
                if ($stageTouched) {
                    $client->delete($staged, false);
                }
                $client->disconnect();
            } catch (\Throwable) {
                // The delivery ledger preserves an uncertain outcome for the merchant.
            }
        }
    }
}
