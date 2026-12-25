<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Transport\ConnectionConfig;
use KramKit\ProductImport\Model\Transport\HttpClient;
use KramKit\ProductImport\Model\Transport\NetworkPolicy;

class RemoteImage
{
    private const PATH = '#^/(?:[a-zA-Z0-9._~-]+/)*[a-zA-Z0-9._~-]+$#D';

    public function __construct(
        private readonly ConnectionConfig $connections,
        private readonly NetworkPolicy $network,
        private readonly HttpClient $http
    ) {
    }

    public function fetch(string $url, string $alias, int $limit): string
    {
        if ($alias === '') {
            throw new InvalidArgumentException('Select a media connection alias before importing HTTPS images.');
        }
        $settings = $this->connections->get($alias);
        $host = $settings['host'] ?? null;
        $prefix = $settings['path_prefix'] ?? null;
        if (
            ($settings['type'] ?? '') !== 'media' || !is_string($host) || !is_string($prefix)
            || !str_ends_with($prefix, '/') || !$this->canonicalPath(substr($prefix, 0, -1))
        ) {
            throw new InvalidArgumentException('Configure a media connection with an exact host and a catalog directory path.');
        }

        $path = parse_url($url, PHP_URL_PATH);
        if (
            $this->network->httpsHost($url) !== strtolower($host)
            || str_contains($url, '?') || !is_string($path) || !$this->canonicalPath($path)
            || !str_starts_with($path, $prefix)
        ) {
            throw new InvalidArgumentException('The image URL must use the host and directory allowed by the media connection.');
        }

        $staged = LocalFile::temporary();
        try {
            $this->http->request($url, ['Accept: image/jpeg, image/png, image/gif'], $staged, null, $limit, false);
            $content = rewind($staged) ? stream_get_contents($staged, $limit + 1) : false;
            if ($content === false || $content === '' || strlen($content) > $limit) {
                throw new InvalidArgumentException('The remote image is empty, unreadable or exceeds its size limit.');
            }
            return $content;
        } finally {
            fclose($staged);
        }
    }

    private function canonicalPath(string $path): bool
    {
        return preg_match(self::PATH, $path) === 1 && !preg_match('#/(?:\.|\.\.)(?:/|$)#D', $path);
    }
}
