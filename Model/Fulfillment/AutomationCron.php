<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use KramKit\ProductImport\Model\Mutex;
use Psr\Log\LoggerInterface;

class AutomationCron
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Config $config,
        private readonly Outbox $outbox,
        private readonly Files $files,
        private readonly Responses $responses,
        private readonly Mutex $mutex,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $db = $this->storage->db();
        $routes = $db->fetchAll($db->select()->from($this->storage->table('channel'))
            ->where("channel <> 'manual' OR inbox_enabled = 1"));
        foreach ($routes as $route) {
            $website = (int)$route['website_id'];
            $supplier = $route['supplier_code'];
            try {
                $result = $this->outbox->automatic($website, $supplier);
                if ($result['uncertain']) {
                    $this->logger->warning('Supplier fulfillment delivery requires reconciliation.', [
                        'website_id' => $website, 'supplier_code' => $supplier, 'message_refs' => $result['uncertain'],
                    ]);
                }
            } catch (\Throwable $error) {
                $this->report($website, $supplier, $error);
            }
            if (!empty($route['inbox_enabled']) && $this->config->isEnabled($website)) {
                try {
                    $this->mutex->exclusive(function () use ($website, $supplier): void {
                        $route = $this->storage->find('channel', ['website_id' => $website, 'supplier_code' => $supplier]);
                        if (!empty($route['inbox_enabled'])) {
                            $this->inbox($website, $supplier);
                        }
                    }, Channels::lockName($website, $supplier));
                } catch (\Throwable $error) {
                    $this->report($website, $supplier, $error);
                }
            }
        }
    }

    private function inbox(int $website, string $supplier): void
    {
        $count = 0;
        foreach ($this->files->waiting($website, $supplier) as $filename) {
            if (++$count > 50 || !$this->config->isEnabled($website)) {
                break;
            }
            try {
                $bytes = $this->files->read($website, $supplier, $filename);
            } catch (\Throwable $error) {
                $this->report($website, $supplier, $error);
                continue;
            }
            $applied = true;
            try {
                $this->responses->apply($website, $supplier, $bytes);
            } catch (PendingDispatch) {
                continue;
            } catch (\InvalidArgumentException) {
                $applied = false;
                $this->logger->warning('A supplier response was moved to the private review directory.', [
                    'website_id' => $website, 'supplier_code' => $supplier, 'filename' => $filename,
                ]);
            } catch (\Throwable $error) {
                $this->report($website, $supplier, $error);
                continue;
            }
            $this->files->archive($website, $supplier, $filename, $bytes, $applied);
        }
    }

    private function report(int $website, string $supplier, \Throwable $error): void
    {
        $this->logger->warning('Scheduled supplier fulfillment work did not finish for a supplier.', [
            'website_id' => $website, 'supplier_code' => $supplier, 'error_type' => get_class($error),
        ]);
    }
}
