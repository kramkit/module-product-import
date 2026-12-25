<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Automation;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Transport\NetworkPolicy;
use Magento\Framework\App\Area;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use RuntimeException;
use Throwable;

class Notifications
{
    public const CHANNELS = [
        'email' => ['address'],
        'telegram' => ['token', 'chat'],
        'slack' => ['url'],
        'webhook' => ['url'],
    ];

    public function __construct(
        private readonly NetworkPolicy $network,
        private readonly EncryptorInterface $encryptor,
        private readonly TransportBuilder $mail
    ) {
    }

    public function save(#[\SensitiveParameter] mixed $input, #[\SensitiveParameter] ?string $previous): ?string
    {
        if (!is_array($input) || array_diff_key($input, self::CHANNELS)) {
            throw new InvalidArgumentException('Select valid workflow notification channels.');
        }
        if (!$input) {
            return null;
        }
        $old = $this->decode($previous);
        $settings = [];
        foreach ($input as $channel => $values) {
            if (!is_array($values) || array_diff_key($values, array_fill_keys(self::CHANNELS[$channel], true))) {
                throw new InvalidArgumentException('Enter valid workflow notification settings.');
            }
            foreach (self::CHANNELS[$channel] as $field) {
                $value = $values[$field] ?? '';
                if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f]/', $value)) {
                    throw new InvalidArgumentException('Check the workflow notification destination.');
                }
                $settings[$channel][$field] = $value === '' ? ($old[$channel][$field] ?? '') : $value;
            }
            $this->validate($channel, $settings[$channel]);
        }
        $encrypted = $this->encryptor->encrypt(json_encode($settings, JSON_THROW_ON_ERROR));
        if ($encrypted === '') {
            throw new RuntimeException('Could not encrypt workflow notification settings.');
        }
        return $encrypted;
    }

    public function configured(#[\SensitiveParameter] ?string $settings): array
    {
        return array_keys($this->decode($settings));
    }

    public function send(
        string $channel,
        #[\SensitiveParameter] string $settings,
        int $workflow,
        int $run,
        string $status
    ): void {
        $config = $this->decode($settings)[$channel] ?? [];
        $this->validate($channel, $config);
        $event = 'product-import-workflow-' . $run;
        $message = (string)__('Product Import workflow #%1, run #%2, finished with status %3.', $workflow, $run, $status);
        if ($channel === 'email') {
            $this->mail->setTemplateIdentifier('kramkit_import_automation_summary')
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => 0])
                ->setTemplateVars(['summary' => $message])
                ->setFromByScope('general', 0)
                ->addTo($config['address'])
                ->getTransport()->sendMessage();
            return;
        }
        $url = $config['url'] ?? 'https://api.telegram.org/bot' . $config['token'] . '/sendMessage';
        $body = match ($channel) {
            'telegram' => ['chat_id' => $config['chat'], 'text' => $message],
            'slack' => ['text' => $message],
            default => ['event' => $event, 'workflow_id' => $workflow, 'run_id' => $run, 'status' => $status],
        };
        $this->post($url, $event, json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function decode(#[\SensitiveParameter] ?string $settings): array
    {
        if ($settings === null) {
            return [];
        }
        try {
            $decoded = json_decode($this->encryptor->decrypt($settings), true, 8, JSON_THROW_ON_ERROR);
            if (is_array($decoded) && !array_diff_key($decoded, self::CHANNELS)) {
                return $decoded;
            }
        } catch (Throwable) {
            // Connector credentials must stay out of diagnostic messages.
        }
        throw new InvalidArgumentException('Stored workflow notification settings could not be opened.');
    }

    private function validate(string $channel, #[\SensitiveParameter] array $settings): void
    {
        if ($channel === 'email' && filter_var($settings['address'] ?? '', FILTER_VALIDATE_EMAIL)) {
            return;
        }
        if ($channel === 'telegram' && preg_match('/^\d{5,16}:[A-Za-z0-9_-]{20,128}$/D', $settings['token'] ?? '')
            && preg_match('/^(?:-?\d{5,20}|@[A-Za-z0-9_]{5,32})$/D', $settings['chat'] ?? '')
        ) {
            return;
        }
        if (in_array($channel, ['slack','webhook'], true) && !empty($settings['url'])) {
            $host = $this->network->httpsHost($settings['url']);
            if ($channel !== 'slack' || (in_array($host, ['hooks.slack.com','hooks.slack-gov.com'], true)
                && preg_match('#^/services/[A-Za-z0-9]+/[A-Za-z0-9]+/[A-Za-z0-9]+$#D', parse_url($settings['url'], PHP_URL_PATH) ?: '')
                && parse_url($settings['url'], PHP_URL_QUERY) === null)
            ) {
                return;
            }
        }
        throw new InvalidArgumentException('Check the workflow notification destination and credentials.');
    }

    private function post(#[\SensitiveParameter] string $url, string $event, string $body): void
    {
        $host = $this->network->httpsHost($url);
        $address = $this->network->pin($host);
        $address = str_contains($address, ':') ? '[' . $address . ']' : $address;
        $curl = curl_init($url);
        $received = 0;
        $protocols = defined('CURLOPT_PROTOCOLS_STR')
            ? [constant('CURLOPT_PROTOCOLS_STR') => 'HTTPS']
            : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
        if ($curl === false || !curl_setopt_array($curl, $protocols + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_RESOLVE => [$host . ':443:' . $address],
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Idempotency-Key: ' . $event],
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$received): int {
                $received += strlen($chunk);
                return $received <= 16384 ? strlen($chunk) : 0;
            },
        ])) {
            throw new RuntimeException('Could not initialize workflow notification delivery.');
        }
        $ok = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($ok !== true || $status < 200 || $status >= 300) {
            throw new RuntimeException('The notification destination did not acknowledge delivery.');
        }
    }
}
