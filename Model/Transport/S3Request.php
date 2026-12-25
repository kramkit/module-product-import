<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Transport;

use Aws\Credentials\Credentials;
use Aws\Signature\S3SignatureV4;
use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;

class S3Request
{
    /** @return array{string,list<string>} */
    public function signed(
        #[\SensitiveParameter] array $settings,
        #[\SensitiveParameter] string $accessKey,
        #[\SensitiveParameter] string $secretKey,
        #[\SensitiveParameter] ?string $sessionToken
    ): array {
        if (!class_exists(S3SignatureV4::class)) {
            throw new InvalidArgumentException('Install aws/aws-sdk-php ^3 to enable S3 supplier connections.');
        }
        [$region, $bucket, $key] = $this->validate($settings);

        $path = implode('/', array_map('rawurlencode', explode('/', $key)));
        $url = 'https://s3.' . $region . '.amazonaws.com/' . $bucket . '/' . $path;
        try {
            $signed = (new S3SignatureV4('s3', $region))->signRequest(
                new Request('GET', $url),
                new Credentials($accessKey, $secretKey, $sessionToken)
            );
        } catch (\Throwable) {
            throw new InvalidArgumentException('Could not sign the supplier S3 request.');
        }
        $headers = [];
        foreach ($signed->getHeaders() as $name => $values) {
            if (strcasecmp($name, 'Host') !== 0) {
                $headers[] = $name . ': ' . implode(',', $values);
            }
        }
        return [$url, $headers];
    }

    /** @return array{string,string,string} */
    public function validate(array $settings): array
    {
        $region = $settings['region'] ?? '';
        $bucket = $settings['bucket'] ?? '';
        $key = $settings['key'] ?? '';
        if (
            !is_string($region) || !preg_match('/^(?:us|eu|ap|sa|ca|me|af|il|mx)(?:-[a-z]+)+-[0-9]{1,2}$/D', $region)
            || str_starts_with($region, 'us-gov-')
            || !is_string($bucket) || !preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $bucket)
            || str_contains($bucket, '..') || filter_var($bucket, FILTER_VALIDATE_IP) !== false
            || !is_string($key) || $key === '' || strlen($key) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $key)
        ) {
            throw new InvalidArgumentException('Configure a standard AWS region, S3 bucket name and object key.');
        }
        return [$region, $bucket, $key];
    }
}
