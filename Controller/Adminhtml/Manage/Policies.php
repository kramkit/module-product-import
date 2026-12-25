<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use KramKit\ProductImport\Controller\Adminhtml\PageAction;
use KramKit\ProductImport\Model\Supplier\Hub;
use KramKit\ProductImport\Model\Supplier\Policy;
use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Policies extends PageAction implements HttpGetActionInterface
{
    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        PageFactory $pages,
        private readonly Hub $hub,
        private readonly Policy $policy,
        private readonly DataPersistorInterface $formData
    ) {
        parent::__construct($context, $logger, $pages);
    }

    public function execute(): Page
    {
        $data = ['policies' => [], 'overview' => [], 'policy' => [], 'forecast' => null, 'forecast_input' => []];
        try {
            $data['policies'] = $this->hub->all();
            $data['overview'] = $this->hub->overview();
            $request = $this->getRequest();
            if ($request->getParam('id') !== null) {
                $data['policy'] = $this->hub->get($this->requireId($request->getParam('id')));
            }
            $selectedId = $data['policy']['id'] ?? 0;
            $draftKey = 'kramkit_product_import_policy_' . $selectedId;
            $data['draft'] = $this->formData->get($draftKey);
            $this->formData->clear($draftKey);
            if ($request->getParam('forecast') === '1') {
                $input = [];
                foreach (['sku', 'source', 'website', 'quantity', 'availability'] as $key) {
                    $value = $request->getParam($key);
                    $input[$key] = is_string($value) ? mb_substr($value, 0, 255) : '';
                }
                $data['forecast_input'] = $input;
                $data['forecast'] = $this->estimate($input);
            }
        } catch (Throwable $error) {
            $this->failure($error);
        }

        return $this->page(__('Supplier Sourcing'), $data);
    }

    private function estimate(array $input): array
    {
        $sku = $this->policy->sku($input['sku']);
        $source = $input['source'];
        if (!preg_match('/^[A-Za-z0-9_.-]{1,255}$/D', $source)) {
            throw new \InvalidArgumentException('Enter a Magento inventory source code.');
        }
        $website = $this->policy->integer($input['website'], 'website ID', 1, 65535);
        $quantity = $this->policy->decimal($input['quantity'], 'proposed source quantity', 4, 8) / 10000;
        $availability = match ($input['availability']) {
            'auto' => null,
            '1' => true,
            '0' => false,
            default => throw new \InvalidArgumentException('Choose a forecast stock status.'),
        };

        return $this->hub->forecast($sku, $source, $quantity, $website, $availability);
    }
}
