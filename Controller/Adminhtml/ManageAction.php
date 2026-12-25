<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml;

use InvalidArgumentException;
use Magento\Backend\App\Action;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

abstract class ManageAction extends Action
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::view';

    public function __construct(Action\Context $context, private readonly LoggerInterface $logger)
    {
        parent::__construct($context);
    }

    protected function redirectTo(string $action, array $params = []): Redirect
    {
        return $this->resultRedirectFactory->create()->setPath('kkimport/manage/' . $action, $params);
    }

    protected function postId(string $key): int
    {
        return $this->requireId($this->getRequest()->getPostValue($key));
    }

    protected function requireId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('Select a valid product import profile or run.');
        }
        return $id;
    }

    protected function actor(): string
    {
        return 'admin:' . (int)$this->_auth->getUser()->getId();
    }

    protected function canApply(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductImport::apply');
    }

    protected function queue(): bool
    {
        $queue = $this->getRequest()->getPostValue('queue') === '1';
        if ($queue && !$this->canApply()) {
            throw new InvalidArgumentException('Apply Imports permission is required to queue an import job.');
        }
        return $queue;
    }

    protected function failure(Throwable $error): void
    {
        if ($error instanceof InvalidArgumentException) {
            $this->messageManager->addErrorMessage(__($error->getMessage()));
            return;
        }
        $this->logger->error('Product import admin request failed.', ['exception' => $error]);
        $this->messageManager->addErrorMessage(__('The product import request could not be completed.'));
    }
}
