<?php

declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\Module\Manager;
use Magento\MessageQueue\Console\StartConsumerCommand;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
    echo "Start the kramkit.import.run Magento consumer from the installation root.\n",
        "Usage: php app/code/KramKit/ProductImport/bin/consumer.php --max-messages=100 [--single-thread]\n";
    exit(0);
}
$bootstrap = getcwd() . '/app/bootstrap.php';
if (!is_file($bootstrap)) {
    fwrite(STDERR, "Run the import consumer from the Magento installation root.\n");
    exit(1);
}
require $bootstrap;

// Run Magento's consumer command directly without instantiating the entire CLI command collection.
$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
if (!$objects->get(Manager::class)->isEnabled('KramKit_ProductImport')) {
    fwrite(STDERR, "Enable Product Import before starting its queue consumer.\n");
    exit(1);
}
$arguments = [$argv[0], 'kramkit.import.run', ...array_slice($argv, 1)];
try {
    $command = $objects->create(StartConsumerCommand::class);
    exit($command->run(new ArgvInput($arguments), new ConsoleOutput()));
} catch (Throwable $error) {
    fwrite(STDERR, "Import consumer stopped. Check Magento logs and consumer arguments.\n");
    $objects->get(Psr\Log\LoggerInterface::class)->error('Import consumer failed.', ['exception' => $error]);
    exit(1);
}
