<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use KramKit\ProductImport\Controller\Adminhtml\PageAction;
use KramKit\ProductImport\Model\History as RunHistory;
use KramKit\ProductImport\Model\Profiles;
use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class History extends PageAction implements HttpGetActionInterface
{
    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        PageFactory $pages,
        private readonly \KramKit\ProductImport\Model\Governance\Access $access,
        private readonly RunHistory $history,
        private readonly Profiles $profiles
    ) {
        parent::__construct($context, $logger, $pages);
    }

    public function execute(): Page|Redirect
    {
        try {
            $requestedId = $this->getRequest()->getParam('profile_id');
            $profile = $requestedId === null ? [] : $this->profiles->get($this->requireId($requestedId));
            return $this->page(__('Import History'), [
                'profile' => $profile, 'restricted' => $this->access->scope() !== null,
                'runs' => $this->history->recent((int)($profile['id'] ?? 0)),
            ]);
        } catch (Throwable $error) {
            $this->failure($error);
            return $this->redirectTo('index');
        }
    }
}
