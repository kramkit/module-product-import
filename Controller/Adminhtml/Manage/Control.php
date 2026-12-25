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

class Control extends ManageAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::apply';

    public function __construct(Action\Context $context, LoggerInterface $logger, private readonly Runner $runner)
    {
        parent::__construct($context, $logger);
    }

    public function execute(): Redirect
    {
        $id = 0;
        try {
            $id = $this->postId('id');
            $command = $this->getRequest()->getPostValue('command');
            if (!in_array($command, ['pause', 'resume', 'cancel'], true)) {
                throw new InvalidArgumentException('Choose Pause, Resume or Cancel for this job.');
            }
            $this->runner->control($id, $command);
            $this->messageManager->addSuccessMessage(match ($command) {
                'pause' => __('Pause requested. A running job stops at its next checkpoint.'),
                'resume' => __('The job was queued to resume.'),
                'cancel' => __('Cancellation requested. Review any rows already applied.'),
            });
        } catch (Throwable $error) {
            $this->failure($error);
        }
        return $id ? $this->redirectTo('report', ['id' => $id]) : $this->redirectTo('history');
    }
}
