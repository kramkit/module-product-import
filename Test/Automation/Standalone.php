<?php

declare(strict_types=1);

namespace Magento\Framework\App\Filesystem {
    class DirectoryList
    {
        public const VAR_DIR = 'var';
        public function __construct(private readonly string $root)
        {
        }
        public function getPath(string $code): string
        {
            return $this->root;
        }
    }
}

namespace {
    use KramKit\ProductImport\Model\Automation\Expression;
    use KramKit\ProductImport\Model\Automation\Files;
    use Magento\Framework\App\Filesystem\DirectoryList;

    spl_autoload_register(static function (string $class): void {
        $prefix = 'KramKit\\ProductImport\\';
        if (str_starts_with($class, $prefix)) {
            require dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        }
    });
    $count = 0;
    $expect = static function (bool $condition, string $failure) use (&$count): void {
        if (!$condition) {
            throw new RuntimeException($failure);
        }
        ++$count;
    };
    $reject = static function (callable $action, string $failure) use ($expect): void {
        try {
            $action();
        } catch (InvalidArgumentException) {
            $expect(true, $failure);
            return;
        }
        $expect(false, $failure);
    };
    $next = static function (string $cron, string $after): string {
        return gmdate('Y-m-d H:i', (new Expression($cron))->next(strtotime($after . ' UTC')));
    };
    $expect($next('* * * * *', '2026-12-25 10:13:49') === '2026-12-25 10:14', 'Schedule did not advance a minute.');
    $expect($next('*/15 6-7 * JAN,JUN MON-FRI', '2026-01-02 07:45') === '2026-01-05 06:00', 'Schedule did not skip weekend.');
    $expect($next('30 7 1 * MON', '2026-03-01 07:30') === '2026-03-02 07:30', 'Restricted day fields did not use OR.');
    $expect($next('0 0 * * 7', '2026-03-01 00:00') === '2026-03-08 00:00', 'Sunday 7 did not match.');
    $expect($next('0 0 29 FEB *', '2028-02-29 00:00') === '2032-02-29 00:00', 'Leap-day schedule did not advance.');
    $expect($next('10,0-30/10 3 * * *', '2026-06-03 02:50') === '2026-06-03 03:00', 'List values were not sorted.');
    $expect($next('0 0 */2 * MON', '2026-03-02 00:00') === '2026-03-09 00:00', 'Step and weekday did not both match.');
    foreach (['@daily', '60 * * * *', '* * * * * *', '*/0 * * * *', '* * * MAY-JAN MON', '* * * ABC *'] as $cron) {
        $reject(static fn () => new Expression($cron), 'Malformed cron accepted.');
    }
    $reject(static fn () => $next('0 0 31 FEB *', '2026-12-25'), 'Impossible date accepted.');
    foreach (['../*.csv', 'dir/*.csv', '**.json', '.hidden.csv', 'report.csv.gz'] as $mask) {
        $reject(static fn () => Files::mask($mask, 'report.csv'), 'Unsafe or mismatched mask accepted.');
    }
    $root = sys_get_temp_dir() . '/workflow-' . bin2hex(random_bytes(12));
    $inbox = $root . '/import/kramkit_product_import/automation/2/1/inbox';
    mkdir($inbox, 0700, true);
    $remove = static function (string $path) use (&$remove): void {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);
            return;
        }
        foreach (new FilesystemIterator($path) as $entry) {
            $remove($entry->getPathname());
        }
        rmdir($path);
    };
    try {
        $service = new Files(new DirectoryList($root));
        $stamp = time() - 60;
        foreach (['stock-b.csv', 'stock-a.csv', 'other.json'] as $name) {
            file_put_contents($inbox . '/' . $name, "sku,price\nÉclair,17.00\n");
            touch($inbox . '/' . $name, $stamp);
        }
        $all = $service->select(2, 1, 'stock-*.csv', false, null);
        $expect(array_column($all, 'name') === ['stock-a.csv', 'stock-b.csv'], 'Matching files were not ordered oldest first.');
        $latest = $service->select(2, 1, 'stock-*.csv', true, null);
        $expect($latest[0]['name'] === 'stock-b.csv', 'Latest tie was not deterministic.');
        $expect($service->select(2, 1, 'stock-*.csv', false, $latest[0]) === [], 'Watermark allowed a replay.');
        $expect($service->source($all[0]) === realpath($inbox . '/stock-a.csv'), 'Manifest did not resolve to the source.');
        $service->archive($all[0], 15, 1);
        $service->archive($all[0], 15, 1);
        $archived = dirname($inbox) . '/processed/15-1-stock-a.csv';
        $expect(!file_exists($inbox . '/stock-a.csv') && filesize($archived) > 0, 'Idempotent archive did not move the imported file.');
        file_put_contents($inbox . '/stock-b.csv', "sku,price\nPêche,25.99\n");
        $reject(static fn () => $service->source($all[1]), 'A replaced file matched its previous selection.');
        symlink($archived, $inbox . '/stock-z.csv');
        $reject(static fn () => $service->select(2, 1, 'stock-*.csv', false, null), 'Linked input was accepted.');
        unlink($inbox . '/stock-z.csv');
        link($archived, $inbox . '/stock-z.csv');
        $reject(static fn () => $service->select(2, 1, 'stock-*.csv', false, null), 'Hard-linked input was accepted.');
    } finally {
        $remove($root);
    }
    echo 'Workflow standalone checks passed: ' . $count . PHP_EOL;
}
