<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use KramKit\ProductImport\Controller\Adminhtml\PageAction;
use KramKit\ProductImport\Model\Profiles;
use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends PageAction implements HttpGetActionInterface
{
    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        PageFactory $pages,
        private readonly \KramKit\ProductImport\Model\Governance\Storefront $storefront,
        private readonly \KramKit\ProductImport\Model\Governance\Access $access,
        private readonly \KramKit\ProductImport\Model\History $history,
        private readonly Profiles $profiles
    ) {
        parent::__construct($context, $logger, $pages);
    }

    public function execute(): Page
    {
        try {
            $profiles = $this->profiles->all();
        } catch (Throwable $error) {
            $this->failure($error);
            $profiles = [];
        }
        $latest = $this->history->recent();
        $visible = array_flip(array_column($profiles, 'id'));
        $priorities = [];
        foreach ($latest as $run) {
            if (!isset($visible[$run['profile_id']])) {
                continue;
            }
            unset($visible[$run['profile_id']]);
            if (in_array($run['status'], ['paused','partial','failed','blocked','stale','retryable'], true)
                || (int)$run['quarantined'] || ($run['status'] === 'ready' && $this->access->critical((int)$run['profile_id'])
                    && strtotime($run['created_at'] . ' UTC') + 1800 > time())) {
                $priorities[] = $run;
            }
        }
        return $this->page(__('Product Import'), [
            'profiles' => $profiles, 'latency' => $this->storefront->status(),
            'restricted' => $this->access->scope() !== null,
            'attention' => array_slice($priorities, 0, 8),
        ]);
    }
}
