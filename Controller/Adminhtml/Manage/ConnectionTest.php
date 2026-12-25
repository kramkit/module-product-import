<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Model\Mutex;
use KramKit\ProductImport\Model\Transport\ConnectionInputException;
use KramKit\ProductImport\Model\Transport\ManagedConnections;
use KramKit\ProductImport\Model\Transport\RemoteFeed;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Psr\Log\LoggerInterface;
use Throwable;

class ConnectionTest extends ManageAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::connections';

    public function __construct(
        Context $context,
        LoggerInterface $logger,
        private readonly ManagedConnections $connections,
        private readonly RemoteFeed $remote,
        private readonly Mutex $mutex,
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
                throw new ConnectionInputException('Refresh the page and try testing again.');
            }
            $alias = $request->getPostValue('alias');
            if (is_string($alias) && preg_match('/^[a-z0-9_-]{1,64}$/D', $alias)) {
                $params = ['alias' => $alias];
            }
            $settings = $this->connections->testSettings($alias, $request->getPostValue('revision'));
            $this->mutex->exclusive(fn () => $this->remote->probe($settings), 'connection_probe');
            $this->messageManager->addSuccessMessage(__('Connection verified. The saved endpoint returned supplier file data.'));
        } catch (ConnectionInputException $error) {
            $this->messageManager->addErrorMessage(__($error->getMessage()));
        } catch (Throwable) {
            $this->messageManager->addErrorMessage(__('Connection test failed. Check the destination, credential, and read permissions, then try again.'));
        }
        return $this->redirectTo('connections', $params);
    }
}
