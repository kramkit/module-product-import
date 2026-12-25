<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Mapper;
use RuntimeException;

/** Independent PHP processes map bounded pages. Only the coordinator owns Magento and database state. */
final class ValidationPool
{
    private array $slots = [];
    private array $pending = [];

    public function __construct(private readonly int $workers, private readonly array $profile)
    {
    }

    public static function map(Mapper $mapper, array $profile, array $record): array
    {
        try {
            return ['fields' => $mapper->fields($record, $profile)];
        } catch (InvalidArgumentException $e) {
            return ['error' => $e->getMessage(), 'raw' => $record,
                'sku' => mb_substr(trim($record[$profile['mapping']['sku']] ?? ''), 0, 64)];
        }
    }

    public function submit(array $rows, callable $consume): void
    {
        if (count($this->pending) === $this->workers) {
            $this->receive($consume);
        }
        $slot = array_key_first(array_diff_key($this->slots, $this->pending));
        if ($slot === null) {
            $slot = count($this->slots);
            $process = proc_open(
                [PHP_BINARY, '-d', 'memory_limit=' . ini_get('memory_limit'), '-d', 'display_errors=stderr',
                    dirname(__DIR__, 2) . '/bin/validate.php'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', 'php://stderr', 'w']], $pipes, null, []);
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start an import validation worker.');
            }
            $this->slots[$slot] = [$process, $pipes[0], $pipes[1]];
            $this->send($pipes[0], $this->profile);
        }
        $this->send($this->slots[$slot][1], $rows);
        $this->pending[$slot] = count($rows);
    }

    public function drain(callable $consume): void
    {
        while ($this->pending) {
            $this->receive($consume);
        }
    }

    public function close(): void
    {
        foreach ($this->slots as [$process, $input, $output]) {
            fclose($input);
            fclose($output);
            proc_close($process);
        }
        $this->slots = $this->pending = [];
    }

    public function __destruct()
    {
        $this->close();
    }

    private function send($input, array $payload): void
    {
        $line = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
        for ($offset = 0; $offset < strlen($line); $offset += $count) {
            $count = fwrite($input, substr($line, $offset, 65536));
            if (!$count) {
                throw new RuntimeException('A validation worker stopped reading.');
            }
        }
    }

    private function receive(callable $consume): void
    {
        $slot = array_key_first($this->pending);
        $line = fgets($this->slots[$slot][2]);
        if ($line === false) {
            throw new RuntimeException('A validation worker stopped before completing its page.');
        }
        $rows = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($rows) || count($rows) !== $this->pending[$slot]) {
            throw new RuntimeException('Incomplete validation page.');
        }
        unset($this->pending[$slot]);
        $consume($rows);
    }
}
