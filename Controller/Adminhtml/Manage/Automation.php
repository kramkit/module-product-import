<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use InvalidArgumentException;
use KramKit\ProductImport\Controller\Adminhtml\PageAction;
use KramKit\ProductImport\Model\Automation\Health;
use KramKit\ProductImport\Model\Automation\Storage;
use KramKit\ProductImport\Model\Governance\Access;
use KramKit\ProductImport\Model\Profiles;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Automation extends PageAction implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::apply';

    public function __construct(
        Context $context,
        private readonly LoggerInterface $logger,
        PageFactory $pages,
        private readonly Storage $storage,
        private readonly Profiles $profiles,
        private readonly Access $access,
        private readonly Health $health
    ) {
        parent::__construct($context, $logger, $pages);
    }

    public function execute(): Page
    {
        $this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
        $data = ['authorized' => false, 'workflows' => [], 'workflow' => [], 'profiles' => [], 'runs' => [], 'health' => []];
        try {
            $this->access->global();
            $data['authorized'] = true;
            $data['workflows'] = $this->storage->listing();
            $data['profiles'] = $this->profiles->all();
            $id = $this->getRequest()->getParam('id');
            $selected = $id === null ? 0 : $this->requireId($id);
            if ($selected) {
                $workflow = $this->storage->workflow($selected);
                unset($workflow['credentials'], $workflow['watermarks']);
                $data['workflow'] = $workflow;
            }
            $data['runs'] = $this->storage->recent($selected);
        } catch (InvalidArgumentException $error) {
            $this->messageManager->addErrorMessage(__($error->getMessage()));
        } catch (Throwable $error) {
            $this->logger->warning('Could not open product import workflows ({type}).', ['type' => $error::class]);
            $this->messageManager->addErrorMessage(__('The workflow settings could not be opened.'));
        }
        if ($data['authorized']) {
            try {
                $data['health'] = $this->health->inspect();
            } catch (Throwable $error) {
                $this->logger->warning('Could not inspect product import integration health ({type}).', ['type' => $error::class]);
                $this->messageManager->addWarningMessage(__('Integration health data is unavailable.'));
            }
        }
        return $this->page(__('Import Automation'), $data);
    }
}
