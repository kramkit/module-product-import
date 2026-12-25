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

class Undo extends ManageAction implements HttpPostActionInterface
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
            $rows = $this->getRequest()->getPostValue('rows', []);
            $positions = $this->getRequest()->getPostValue('positions', '');
            if (!is_array($rows) || !array_is_list($rows) || !is_string($positions) || strlen($positions) > 50000) {
                throw new InvalidArgumentException('Select report rows or enter their row numbers.');
            }
            if (trim($positions) !== '') {
                array_push($rows, ...preg_split('/[\s,]+/', trim($positions), -1, PREG_SPLIT_NO_EMPTY));
            }
            if (!$rows) {
                throw new InvalidArgumentException('Select at least one applied update for the rollback preview.');
            }
            $run = $this->runner->undo($id, $rows, $this->actor(), $this->queue());
            return $this->redirectTo('report', ['id' => (int)$run['id']]);
        } catch (Throwable $error) {
            $this->failure($error);
            return $id ? $this->redirectTo('report', ['id' => $id]) : $this->redirectTo('history');
        }
    }
}
