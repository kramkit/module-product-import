<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Governance;

use KramKit\ProductImport\Model\Workflow\Interrupted;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\FrontControllerInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;

class Storefront
{
    private float $nextCheck = 0;

    public function __construct(private readonly DeploymentConfig $config, private readonly ResourceConnection $resource)
    {
    }

    public function aroundDispatch(FrontControllerInterface $subject, callable $next, RequestInterface $request): mixed
    {
        $settings = $this->config->get('kramkit_import_controls/latency', []);
        if (empty($settings['budget_ms']) || !$request->isGet()
            || mt_rand(1, max(1, (int)($settings['sample_every'] ?? 100))) !== 1) {
            return $next($request);
        }
        $start = hrtime(true);
        try {
            return $next($request);
        } finally {
            try {
                $this->record((int)((hrtime(true) - $start) / 1000000));
            } catch (\Throwable) {
                // Measurement must never affect a storefront response.
            }
        }
    }

    public function record(int $milliseconds): void
    {
        $db = $this->resource->getConnection();
        $bucket = intdiv(time(), 60);
        $table = $this->resource->getTableName('kramkit_import_latency');
        $ms = max(0, min(600000, $milliseconds));
        $db->insertOnDuplicate($table, ['minute' => $bucket, 'samples' => 1, 'duration_ms' => $ms],
            ['samples' => new \Zend_Db_Expr('samples + 1'), 'duration_ms' => new \Zend_Db_Expr('duration_ms + ' . $ms)]);
        if (mt_rand(1, 100) === 1) {
            $db->delete($table, ['minute < ?' => $bucket - 1440]);
        }
    }

    public function status(): array
    {
        $settings = $this->config->get('kramkit_import_controls/latency', []);
        if (empty($settings['budget_ms'])) {
            return [];
        }
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->resource->getTableName('kramkit_import_latency'), [
            'count' => new \Zend_Db_Expr('SUM(samples)'), 'ms' => new \Zend_Db_Expr('SUM(duration_ms)')
        ])->where('minute >= ?', intdiv(time(), 60) - 2));
        $count = (int)$row['count'];
        $average = (float)$row['ms'] / max(1, $count);
        $budget = max(1, (int)$settings['budget_ms']);
        return ['samples' => $count, 'average_ms' => round($average), 'budget_ms' => $budget,
            'paused' => $count >= max(1, (int)($settings['minimum_samples'] ?? 20)) && $average > $budget];
    }

    public function checkpoint(): void
    {
        if (microtime(true) < $this->nextCheck) {
            return;
        }
        if ($this->status()['paused'] ?? false) {
            throw new Interrupted('latency');
        }
        $this->nextCheck = microtime(true) + 5;
    }
}
