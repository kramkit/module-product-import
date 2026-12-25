<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Model\Transport\ConnectionInputException;
use KramKit\ProductImport\Model\Transport\ManagedConnections;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Psr\Log\LoggerInterface;
use Throwable;

class ConnectionSave extends ManageAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::connections';

    public function __construct(
        Context $context,
        LoggerInterface $logger,
        private readonly ManagedConnections $connections,
        private readonly Validator $formKey
    ) {
        parent::__construct($context, $logger);
    }

    public function execute(): Redirect
    {
        $request = $this->getRequest();
        $params = [];
        try {
            if (!$this->formKey->validate($request)) {
                throw new ConnectionInputException('Refresh the page and try saving again.');
            }
            $alias = $request->getPostValue('alias');
            if (
                is_string($alias) && preg_match('/^[a-z0-9_-]{1,64}$/D', $alias)
                && filter_var($request->getPostValue('revision'), FILTER_VALIDATE_INT) > 0
            ) {
                $params = ['alias' => $alias];
            }
            $alias = $this->connections->save($alias, $request->getPostValue('revision'), $request->getPostValue('connection'));
            $params = ['alias' => $alias];
            $this->messageManager->addSuccessMessage(__('Supplier connection saved.'));
        } catch (ConnectionInputException $error) {
            $this->messageManager->addErrorMessage(__($error->getMessage()));
        } catch (Throwable) {
            $this->messageManager->addErrorMessage(__('The supplier connection could not be saved.'));
        }
        return $this->redirectTo('connections', $params);
    }
}
