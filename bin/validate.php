<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Mapper;
use KramKit\ProductImport\Model\Transform;
use KramKit\ProductImport\Model\Workflow\ValidationPool;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\ProductImport\\Model\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__) . '/Model/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
$mapper = new Mapper(new Transform());
$profile = json_decode((string)fgets(STDIN), true, 64, JSON_THROW_ON_ERROR);
while (($line = fgets(STDIN)) !== false) {
    $result = [];
    foreach (json_decode($line, true, 16, JSON_THROW_ON_ERROR) as $position => $record) {
        $entry = ValidationPool::map($mapper, $profile, $record);
        if ($profile['filters']) {
            $entry['input_position'] = (int)$position;
        }
        $result[] = $entry;
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
}
