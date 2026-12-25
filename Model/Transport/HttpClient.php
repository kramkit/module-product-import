<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Transport;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Feed\Reader;

class HttpClient
{
    public function __construct(private readonly NetworkPolicy $network)
    {
    }

    /** @param list<string> $headers @param resource $destination */
    public function download(#[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers, $destination): void
    {
        $this->request($url, $headers, $destination);
    }

    public function request(
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] array $headers,
        $destination,
        #[\SensitiveParameter] ?string $body = null,
        int $limit = Reader::MAX_INPUT_BYTES,
        bool $retry = true
    ): void {
        $start = ftell($destination);
        for ($attempt = 0;; ++$attempt) {
            try {
                $this->transfer($url, $headers, $destination, $body, $limit);
                return;
            } catch (TemporaryFailure $error) {
                if (
                    !$retry || $attempt >= 2 || $start === false || !ftruncate($destination, $start)
                    || fseek($destination, $start) !== 0
                ) {
                    throw $error;
                }
                usleep(random_int(250000, 500000) * (1 << $attempt));
            }
        }
    }

    public function probe(
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] ?string $body = null
    ): void {
        $this->transfer($url, $headers, null, $body, Reader::MAX_INPUT_BYTES, true);
    }

    private function transfer(
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] array $headers,
        $destination,
        #[\SensitiveParameter] ?string $body,
        int $limit,
        bool $probe = false
    ): void {
        $host = $this->network->httpsHost($url);
        $address = $this->network->pin($host);
        $address = str_contains($address, ':') ? '[' . $address . ']' : $address;
        foreach ($headers as $header) {
            if (preg_match('/[\x00-\x1f\x7f]/', $header)) {
                throw new InvalidArgumentException('Invalid characters in a configured supplier request header.');
            }
        }
        $curl = curl_init($url);
        if ($curl === false) {
            throw new InvalidArgumentException('Could not initialize the HTTPS supplier request.');
        }

        $total = 0;
        try {
            $protocols = defined('CURLOPT_PROTOCOLS_STR')
                ? [constant('CURLOPT_PROTOCOLS_STR') => 'HTTPS']
                : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
            $configured = curl_setopt_array($curl, $protocols + [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_PROXY => '',
                CURLOPT_NOPROXY => '*',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => $probe ? 5 : 15,
                CURLOPT_TIMEOUT => $probe ? 15 : 300,
                CURLOPT_MAXFILESIZE => $probe ? 0 : $limit,
                CURLOPT_LOW_SPEED_LIMIT => 1024,
                CURLOPT_LOW_SPEED_TIME => 30,
                CURLOPT_HTTPGET => true,
                CURLOPT_PATH_AS_IS => true,
                CURLOPT_RESOLVE => [$host . ':443:' . $address],
                CURLOPT_HTTPHEADER => array_merge($headers, ['Accept-Encoding: identity']),
                CURLOPT_HTTP_CONTENT_DECODING => false,
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use ($destination, &$total, $limit, $probe): int {
                    $total += strlen($chunk);
                    if ($probe || $total > $limit) {
                        return 0;
                    }
                    LocalFile::write($destination, $chunk);
                    return strlen($chunk);
                },
            ]);
            if ($probe && $body === null) {
                $configured = $configured && curl_setopt($curl, CURLOPT_RANGE, '0-0');
            }
            if ($body !== null) {
                $configured = $configured && curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body]);
            }
            if (!$configured) {
                throw new InvalidArgumentException('Could not configure the supplier HTTPS request securely.');
            }
            $success = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($total > $limit || curl_errno($curl) === CURLE_FILESIZE_EXCEEDED) {
                throw new InvalidArgumentException('The supplier download exceeds its size limit.');
            }
            if (
                in_array($status, [408,429,500,502,503,504], true)
                || in_array(curl_errno($curl), [CURLE_OPERATION_TIMEDOUT, CURLE_COULDNT_CONNECT, CURLE_PARTIAL_FILE, CURLE_RECV_ERROR], true)
            ) {
                throw new TemporaryFailure('Supplier temporarily unavailable. Check the connection before retrying.');
            }
            if ($status >= 300 && $status < 400) {
                throw new InvalidArgumentException('Supplier redirects are disabled. Configure the final HTTPS endpoint.');
            }
            if ($probe && in_array($status, [200, 206], true) && $total > 0 && curl_errno($curl) === CURLE_WRITE_ERROR) {
                return;
            }
            if ($status !== 0 && $status !== 200) {
                throw new InvalidArgumentException('The supplier HTTPS request returned HTTP ' . $status . '.');
            }
            if ($success !== true || $status !== 200 || $total === 0) {
                throw new InvalidArgumentException('The supplier HTTPS file is empty, incomplete or unavailable.');
            }
        } finally {
            unset($curl);
        }
    }
}
