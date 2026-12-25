<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use InvalidArgumentException;
use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Model\Inbox;
use KramKit\ProductImport\Model\Profiles;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

class Upload extends ManageAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::manage';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly \KramKit\ProductImport\Model\Governance\Access $access,
        private readonly Profiles $profiles,
        private readonly Inbox $inbox
    ) {
        parent::__construct($context, $logger);
    }

    public function execute(): Redirect
    {
        $id = 0;
        try {
            $id = $this->postId('id');
            $profile = $this->profiles->get($id);
            if ((int)$profile['revision'] !== $this->postId('revision')) {
                throw new InvalidArgumentException('The profile changed. Review the current settings before uploading.');
            }

            $file = $this->getRequest()->getFiles('import_file');
            if (!is_array($file)) {
                throw new InvalidArgumentException('Select an import file to upload.');
            }
            $this->inbox->upload($profile, $file, $this->canApply());
            $this->messageManager->addSuccessMessage(__('Import file uploaded.'));
        } catch (Throwable $error) {
            $this->failure($error);
        }
        return $id && $this->access->scope() === null ? $this->redirectTo('edit', ['id' => $id]) : $this->redirectTo('index');
    }
}
