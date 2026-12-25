<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use InvalidArgumentException;
use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Model\Automation\Engine;
use KramKit\ProductImport\Model\Automation\Workflows;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Psr\Log\LoggerInterface;
use Throwable;

class Automate extends ManageAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::apply';

    public function __construct(
        Context $context,
        private readonly LoggerInterface $logger,
        private readonly Validator $formKeys,
        private readonly Workflows $workflows,
        private readonly Engine $engine
    ) {
        parent::__construct($context, $logger);
    }

    public function execute(): Redirect
    {
        $request = $this->getRequest();
        if (!$this->formKeys->validate($request)) {
            $this->messageManager->addErrorMessage(__('Refresh the page and try again.'));
            return $this->redirectTo('automation');
        }
        $id = 0;
        try {
            $operation = $request->getPostValue('operation');
            $rawId = $request->getPostValue('id');
            $id = $operation === 'save' && $rawId === '0' ? 0 : $this->requireId($rawId);
            $revision = $request->getPostValue('revision');
            if ($operation === 'save' && $request->getPostValue('confirm') === '1') {
                $input = $request->getPostValue('workflow');
                if (!is_array($input)) {
                    throw new InvalidArgumentException('Enter the workflow settings.');
                }
                $id = $this->workflows->save($id, $revision === '0' ? 0 : $this->requireId($revision), $input);
                $this->messageManager->addSuccessMessage(__('The import workflow was saved.'));
            } elseif ($operation === 'run' && $request->getPostValue('confirm') === '1') {
                $run = $this->engine->enqueue($id, $this->actor(), time(), false, $this->requireId($revision));
                $this->messageManager->addSuccessMessage(__('Workflow run #%1 was queued.', $run));
            } elseif ($operation === 'stop' && $request->getPostValue('confirm') === '1') {
                $this->engine->stop($id, $this->postId('run_id'), time());
                $this->messageManager->addSuccessMessage(__('The workflow stop was requested.'));
            } elseif ($operation === 'resume' && $request->getPostValue('confirm') === '1') {
                $run = $this->engine->resume($id, $this->postId('run_id'), $this->actor(), time());
                $this->messageManager->addSuccessMessage(__('Workflow continuation #%1 was queued.', $run));
            } else {
                throw new InvalidArgumentException('Choose a workflow operation and select its confirmation.');
            }
        } catch (InvalidArgumentException $error) {
            $this->messageManager->addErrorMessage(__($error->getMessage()));
        } catch (Throwable $error) {
            $this->logger->warning('Product import workflow request failed ({type}).', ['type' => $error::class]);
            $this->messageManager->addErrorMessage(__('The workflow operation could not be completed.'));
        }
        return $this->redirectTo('automation', $id ? ['id' => $id] : []);
    }
}
