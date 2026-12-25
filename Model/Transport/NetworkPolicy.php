<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Transport;

use InvalidArgumentException;

class NetworkPolicy
{
    public function httpsHost(#[\SensitiveParameter] string $url): string
    {
        if (
            strlen($url) > 8192 || !str_starts_with($url, 'https://')
            || preg_match('/[\x00-\x20\x7f\\\\]|%(?![0-9a-fA-F]{2})/', $url)
        ) {
            throw new InvalidArgumentException('Use a valid HTTPS supplier endpoint.');
        }
        $parts = parse_url($url);
        if (
            $parts === false || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || ($parts['port'] ?? 443) !== 443
        ) {
            throw new InvalidArgumentException('Use an HTTPS supplier hostname on port 443 without embedded credentials or fragments.');
        }
        return $this->hostname($parts['host']);
    }

    public function pin(string $host): string
    {
        $host = $this->hostname($host);
        $addresses = $this->resolve($host);
        if ($addresses === []) {
            throw new InvalidArgumentException('Could not resolve the supplier hostname.');
        }
        foreach ($addresses as $address) {
            if (!$this->publicAddress($address)) {
                throw new InvalidArgumentException('The supplier hostname must resolve only to public network addresses.');
            }
        }
        // Prefer IPv4 where available; a DNS record is never re-resolved at connection time.
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $address;
            }
        }
        return $addresses[0];
    }

    protected function resolve(string $host): array
    {
        $records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
        if ($records === false) {
            return [];
        }
        $addresses = [];
        foreach ($records as $record) {
            if (isset($record['ip'])) {
                $addresses[] = $record['ip'];
            } elseif (isset($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }
        return $addresses;
    }

    public function hostname(string $host): string
    {
        $host = strtolower($host);
        if (
            strlen($host) > 253
            || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D', $host)
            || preg_match('/\.(?:localhost|local|internal|test|onion|home|lan|invalid|example|arpa)$/D', $host)
        ) {
            throw new InvalidArgumentException('Use a fully qualified public supplier hostname.');
        }
        return $host;
    }

    private function publicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $bytes = inet_pton($address);
        if (strlen($bytes) === 4) {
            return ord($bytes[0]) < 224;
        }
        // Global IPv6 unicast only, excluding special assignment, 6to4 and documentation ranges.
        return (ord($bytes[0]) & 0xe0) === 0x20
            && !(substr($bytes, 0, 2) === "\x20\x01" && ord($bytes[2]) <= 1)
            && substr($bytes, 0, 2) !== "\x20\x02"
            && !str_starts_with($bytes, "\x3f\xff");
    }
}
