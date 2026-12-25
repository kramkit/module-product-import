<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use KramKit\ProductImport\Model\Transport\NetworkPolicy;
use Magento\Framework\App\Area;
use Magento\Framework\Mail\Template\TransportBuilder;

class AutomaticTransport
{
    public function __construct(
        private readonly NetworkPolicy $network,
        private readonly DeliverySftp $sftp,
        private readonly TransportBuilder $mail
    ) {
    }

    public function deliver(string $channel, #[\SensitiveParameter] array $destination, string $reference, string $payload): void
    {
        if (!preg_match('/^kk-[a-f0-9]{32}$/D', $reference) || strlen($payload) > 1048576) {
            throw new \InvalidArgumentException('The frozen supplier message reference or size is invalid.');
        }
        match ($channel) {
            'api' => $this->post($destination['url'], $destination['token'], $reference, $payload),
            'sftp' => $this->sftp->upload($destination, $reference, $payload),
            'email' => $this->email($destination, $reference, $payload),
            default => throw new \InvalidArgumentException('Choose an automatic delivery channel.'),
        };
    }

    protected function post(
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] string $token,
        string $reference,
        string $payload
    ): void {
        $host = $this->network->httpsHost($url);
        $address = $this->network->pin($host);
        $address = str_contains($address, ':') ? '[' . $address . ']' : $address;
        $curl = curl_init($url);
        if ($curl === false) {
            throw new \RuntimeException('Could not initialize the purchase API connection.');
        }
        $responseLength = 0;
        try {
            $protocols = defined('CURLOPT_PROTOCOLS_STR')
                ? [constant('CURLOPT_PROTOCOLS_STR') => 'HTTPS']
                : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
            $configured = curl_setopt_array($curl, $protocols + [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY => '',
                CURLOPT_NOPROXY => '*',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_PATH_AS_IS => true,
                CURLOPT_RESOLVE => [$host . ':443:' . $address],
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept-Encoding: identity',
                    'Authorization: Bearer ' . $token,
                    'Idempotency-Key: ' . $reference,
                ],
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$responseLength): int {
                    $responseLength += strlen($chunk);
                    return $responseLength <= 65536 ? strlen($chunk) : 0;
                },
            ]);
            if (!$configured || curl_exec($curl) !== true) {
                throw new \RuntimeException('The purchase API did not confirm receipt.');
            }
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($status < 200 || $status >= 300) {
                throw new \RuntimeException('The purchase API did not return a successful status.');
            }
        } finally {
            unset($curl);
        }
    }

    protected function email(#[\SensitiveParameter] array $destination, string $reference, string $payload): void
    {
        $storeId = $destination['store_id'];
        $this->mail->setTemplateIdentifier('kramkit_import_supplier_purchase')
            ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
            ->setTemplateVars(['reference' => $reference, 'message' => $payload])
            ->setFromByScope('general', $storeId)
            ->addTo($destination['email'])
            ->getTransport()->sendMessage();
    }
}
