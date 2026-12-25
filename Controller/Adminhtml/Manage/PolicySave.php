<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use InvalidArgumentException;
use JsonException;
use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Model\Mutex;
use KramKit\ProductImport\Model\Supplier\Hub;
use KramKit\ProductImport\Model\Supplier\Policy;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

class PolicySave extends ManageAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::apply';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly Hub $hub,
        private readonly Policy $policy,
        private readonly Mutex $mutex,
        private readonly DataPersistorInterface $formData
    ) {
        parent::__construct($context, $logger);
    }

    public function execute(): Redirect
    {
        $id = 0;
        try {
            $request = $this->getRequest();
            $id = $this->policy->integer($request->getPostValue('id'), 'policy ID', 0, 4294967295);
            $revision = $this->policy->integer($request->getPostValue('revision'), 'policy revision', 0, 4294967294);
            $json = $request->getPostValue('policy');
            if (!is_string($json) || strlen($json) > 8 * 1024 * 1024) {
                throw new InvalidArgumentException('Enter a sourcing policy JSON document of up to 8 MiB.');
            }
            $persistKey = 'kramkit_product_import_policy_' . $id;
            $this->formData->set($persistKey, ['json' => $json, 'revision' => $revision]);
            try {
                $definition = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new InvalidArgumentException('Check the sourcing policy JSON for errors.');
            }
            if (!is_array($definition) || array_is_list($definition)) {
                throw new InvalidArgumentException('Enter a sourcing policy as a JSON object.');
            }

            $data = ['id' => $id, 'revision' => $revision] + $definition;
            $saved = $this->mutex->exclusive(
                fn () => $this->mutex->exclusive(fn () => $this->hub->save($data), 'policy_' . $id)
            );
            $this->formData->clear($persistKey);
            $this->messageManager->addSuccessMessage(__('Sourcing policy saved.'));
            return $this->redirectTo('policies', ['id' => (int)$saved['id']]);
        } catch (Throwable $error) {
            $this->failure($error);
            return $this->redirectTo('policies', $id ? ['id' => $id] : []);
        }
    }
}
