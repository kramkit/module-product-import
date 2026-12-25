<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Model\Runner;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

class Preview extends ManageAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::manage';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly Runner $runner
    ) {
        parent::__construct($context, $logger);
    }

    public function execute(): Redirect
    {
        $id = 0;
        try {
            $id = $this->postId('id');
            $run = $this->runner->preview($id, $this->actor(), $this->queue());
            return $this->redirectTo('report', ['id' => (int)$run['id']]);
        } catch (Throwable $error) {
            $this->failure($error);
            return $id ? $this->redirectTo('edit', ['id' => $id]) : $this->redirectTo('index');
        }
    }
}
