<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use InvalidArgumentException;
use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Model\Governance\Approval;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

class Approve extends ManageAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::review';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly Approval $approval
    ) {
        parent::__construct($context, $logger);
    }

    public function execute(): Redirect
    {
        $previewId = 0;
        try {
            $previewId = $this->postId('preview_id');
            if ($this->getRequest()->getPostValue('confirm') !== '1') {
                throw new InvalidArgumentException('Confirm that you reviewed the preview before approving it.');
            }
            $this->approval->approve($previewId);
            return $this->redirectTo('report', ['id' => $previewId]);
        } catch (Throwable $error) {
            $this->failure($error);
            return $previewId ? $this->redirectTo('report', ['id' => $previewId]) : $this->redirectTo('history');
        }
    }
}
