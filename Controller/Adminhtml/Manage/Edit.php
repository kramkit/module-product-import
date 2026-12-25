<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use KramKit\ProductImport\Controller\Adminhtml\PageAction;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Transport\ManagedConnections;
use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Edit extends PageAction implements HttpGetActionInterface
{
    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        PageFactory $pages,
        private readonly Profiles $profiles,
        private readonly ManagedConnections $connections,
        private readonly DataPersistorInterface $formData
    ) {
        parent::__construct($context, $logger, $pages);
    }

    public function execute(): Page|Redirect
    {
        try {
            $requestedId = $this->getRequest()->getParam('id');
            $profile = $requestedId === null ? [] : $this->profiles->get($this->requireId($requestedId));
            $id = (int)($profile['id'] ?? 0);
            if (!$id && !$this->_authorization->isAllowed('KramKit_ProductImport::manage')) {
                throw new \InvalidArgumentException('You need Manage Profiles permission to create a profile.');
            }

            $formKey = 'kramkit_product_import_profile_' . $id;
            $pending = $this->formData->get($formKey);
            $this->formData->clear($formKey);
            return $this->page(
                $id ? __('Import Profile') : __('New Import Profile'),
                ['profile' => $profile, 'pending' => is_array($pending) ? $pending : [],
                    'aliases' => $this->canApply() && $this->_authorization->isAllowed('KramKit_ProductImport::connections')
                        ? array_column($this->connections->listing(), 'alias') : []]
            );
        } catch (Throwable $error) {
            $this->failure($error);
            return $this->redirectTo('index');
        }
    }
}
