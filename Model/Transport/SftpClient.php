<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Transport;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Feed\Reader;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

class SftpClient
{
    public function __construct(private readonly NetworkPolicy $network)
    {
    }

    /** @param resource $destination */
    public function download(
        array $settings,
        #[\SensitiveParameter] string $credential,
        #[\SensitiveParameter] ?string $passphrase,
        bool $key,
        $destination
    ): void {
        $this->withFile(
            $settings,
            $credential,
            $passphrase,
            $key,
            static function (SFTP $client, string $path, array $before) use ($destination): void {
                $size = 0;
                $deadline = hrtime(true) + 300 * 1000000000;
                $success = $client->get($path, static function (string $chunk) use ($destination, &$size, $before, $deadline): void {
                    $size += strlen($chunk);
                    if ($size > $before['size'] || hrtime(true) > $deadline) {
                        throw new InvalidArgumentException('The SFTP source exceeded its initial size or the download time limit.');
                    }
                    LocalFile::write($destination, $chunk);
                }, 0, $before['size'] + 1);
                $after = $client->lstat($path);
                if (
                    !$success || $size !== $before['size'] || !is_array($after) || $after['size'] !== $before['size']
                    || ($after['mtime'] ?? null) !== ($before['mtime'] ?? null) || ($after['type'] ?? 0) !== 1
                ) {
                    throw new InvalidArgumentException('The supplier SFTP file changed or the download is incomplete.');
                }
            },
            15
        );
    }

    public function probe(
        array $settings,
        #[\SensitiveParameter] string $credential,
        #[\SensitiveParameter] ?string $passphrase,
        bool $key
    ): void {
        $this->withFile(
            $settings,
            $credential,
            $passphrase,
            $key,
            static function (SFTP $client, string $path): void {
                $sample = $client->get($path, false, 0, 1);
                if (!is_string($sample) || strlen($sample) !== 1) {
                    throw new InvalidArgumentException('The supplier SFTP file could not be read.');
                }
            },
            5
        );
    }

    /** @return array{string,int,string,string,string} */
    public function validate(array $settings): array
    {
        $host = $settings['host'] ?? '';
        $port = $settings['port'] ?? 22;
        $path = $settings['path'] ?? '';
        $fingerprint = $settings['host_key'] ?? '';
        $username = $settings['username'] ?? '';
        if (
            !is_string($host) || !is_int($port) || $port < 1 || $port > 65535
            || !is_string($path) || strlen($path) > 4096 || !str_starts_with($path, '/')
            || preg_match('~[\x00-\x1f\x7f\\\\]|(?:^|/)\.{1,2}(?:/|$)~D', $path)
            || !is_string($fingerprint) || !preg_match('/^SHA256:[a-zA-Z0-9+\/]{43}$/D', $fingerprint)
            || !is_string($username) || $username === '' || strlen($username) > 256 || preg_match('/[\x00-\x1f\x7f]/', $username)
        ) {
            throw new InvalidArgumentException('Configure the SFTP host, port, username, absolute file path and trusted SHA256 host key.');
        }
        return [$host, $port, $path, $fingerprint, $username];
    }

    private function withFile(
        #[\SensitiveParameter] array $settings,
        #[\SensitiveParameter] string $credential,
        #[\SensitiveParameter] ?string $passphrase,
        bool $key,
        callable $operation,
        int $timeout
    ): void {
        if (!class_exists(SFTP::class)) {
            throw new InvalidArgumentException('Install phpseclib/phpseclib ^3 to enable SFTP supplier connections.');
        }
        [$host, $port, $path, $fingerprint, $username] = $this->validate($settings);
        $address = $this->network->pin($host);
        $address = str_contains($address, ':') ? '[' . $address . ']' : $address;
        $client = new SFTP($address, $port, $timeout);
        try {
            try {
                $hostKey = $client->getServerPublicHostKey();
                $parts = is_string($hostKey) ? explode(' ', $hostKey, 2) : [];
                $binary = base64_decode($parts[1] ?? '', true);
            } catch (\Throwable) {
                throw new InvalidArgumentException('Could not verify the supplier SFTP host key.');
            }
            if ($binary === false || $binary === '' || !hash_equals($fingerprint, 'SHA256:' . rtrim(base64_encode(hash('sha256', $binary, true)), '='))) {
                throw new InvalidArgumentException('The supplier SFTP host key does not match the trusted fingerprint.');
            }

            try {
                $auth = $key ? PublicKeyLoader::loadPrivateKey($credential, $passphrase ?? false) : $credential;
                $authenticated = $client->login($username, $auth);
            } catch (\Throwable) {
                throw new InvalidArgumentException('Could not authenticate the supplier SFTP connection.');
            }
            if (!$authenticated) {
                throw new InvalidArgumentException('Could not authenticate the supplier SFTP connection.');
            }

            $client->disableStatCache();
            try {
                $before = $client->lstat($path);
                if (
                    !is_array($before) || ($before['type'] ?? 0) !== 1 || !isset($before['size'])
                    || $before['size'] < 1 || $before['size'] > Reader::MAX_INPUT_BYTES
                ) {
                    throw new InvalidArgumentException('The SFTP source must be a regular, nonempty file of at most 512 MiB.');
                }
                $operation($client, $path, $before);
            } catch (InvalidArgumentException $exception) {
                throw $exception;
            } catch (\Throwable) {
                throw new InvalidArgumentException('Could not read the supplier SFTP file.');
            }
        } finally {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // The file operation already has an outcome; the socket is released with the client.
            }
        }
    }
}
