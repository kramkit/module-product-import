<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Supplier;

use Psr\Log\LoggerInterface;

class ReviewCron
{
    public function __construct(
        private readonly Hub $hub,
        private readonly LoggerInterface $logger,
        private readonly \Magento\AdminNotification\Model\Inbox $notices
    ) {
    }

    public function execute(): void
    {
        foreach ($this->hub->all() as $policy) {
            if (!($policy['auto_reevaluate'] ?? true)) {
                continue;
            }
            try {
                $review = $this->hub->reevaluate($policy['id']);
                if ($review['changed']) {
                    $this->notices->addCritical(
                        (string)__('Supplier availability changed'),
                        (string)__(
                            'Policy #%1 reduced stock on %2 products. Check supplier freshness and coverage.',
                            $policy['id'],
                            $review['changed']
                        )
                    );
                }
            } catch (\Throwable $error) {
                if ($error instanceof \InvalidArgumentException && $error->getMessage() === 'This import resource is busy. Try again shortly.') {
                    continue;
                }
                $this->logger->error('Supplier availability review failed for sourcing policy #{id}.', [
                    'id' => $policy['id'], 'type' => $error::class,
                ]);
            }
        }
    }
}
