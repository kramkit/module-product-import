<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use InvalidArgumentException;
use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Model\Runner;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

class Apply extends ManageAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::apply';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly Runner $runner
    ) {
        parent::__construct($context, $logger);
    }

    public function execute(): Redirect
    {
        $previewId = 0;
        try {
            $previewId = $this->postId('preview_id');
            $profileId = $this->postId('profile_id');
            if ($this->getRequest()->getPostValue('confirm') !== '1') {
                throw new InvalidArgumentException('Confirm that you reviewed the preview before applying it.');
            }
            $run = $this->runner->apply($profileId, $previewId, $this->actor(), $this->queue());
            return $this->redirectTo('report', ['id' => (int)$run['id']]);
        } catch (Throwable $error) {
            $this->failure($error);
            return $previewId ? $this->redirectTo('report', ['id' => $previewId]) : $this->redirectTo('history');
        }
    }
}
