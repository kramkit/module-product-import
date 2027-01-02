<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use InvalidArgumentException;
use JsonException;
use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Studio\Operations;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Psr\Log\LoggerInterface;
use Throwable;

class Operate extends ManageAction implements HttpPostActionInterface
{
    private const MAX_CORRECTION_BYTES = 4_194_304;
    private const WRITES = ['clone', 'restore-profile', 'migrate', 'cutover', 'reevaluate', 'repair',
        'allocate', 'dispatch', 'responses', 'reconcile'];
    private const OPTIONS = [
        'template' => ['template'],
        'sample-file' => ['revision'],
        'versions' => ['revision'],
        'export' => ['revision'],
        'clone' => ['revision', 'filename', 'name'],
        'restore-profile' => ['revision', 'current'],
        'cutover' => ['reviewed'],
        'trace' => ['sku', 'before'],
        'explain' => ['position'],
        'rejected' => ['page'],
        'cost-history' => ['supplier', 'before'],
        'offers' => ['supplier', 'version-id', 'page'],
        'correction' => ['supplier', 'version-id', 'next-version', 'page'],
        'dispatch' => ['website', 'supplier'],
        'responses' => ['website', 'supplier', 'inbox'],
        'reconcile' => ['website', 'supplier', 'purchase', 'qty', 'evidence'],
        'profit' => ['website', 'days', 'country'],
    ];
    private const NUMBERS = [
        'revision' => 4294967295, 'current' => 4294967295, 'reviewed' => PHP_INT_MAX,
        'before' => PHP_INT_MAX, 'position' => 4294967295, 'page' => 8589935,
        'version-id' => 999999999999999999, 'next-version' => 999999999999999999,
        'website' => 65535, 'days' => 365,
    ];
    private const OPTIONAL = ['revision', 'before', 'page', 'country'];
    private const NO_ID = ['templates', 'template', 'inspect', 'migrate', 'trace', 'dispatch', 'responses', 'profit'];

    public function __construct(
        Action\Context $context,
        private readonly LoggerInterface $logger,
        private readonly JsonFactory $json,
        private readonly Validator $formKeys,
        private readonly Operations $operations
    ) {
        parent::__construct($context, $logger);
    }

    public function execute(): Json
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'private, no-store', true);
        $request = $this->getRequest();
        if (!$this->formKeys->validate($request)) {
            return $this->error($result, 403, __('Refresh the page and try again.'));
        }

        $action = $request->getPostValue('operation');
        $fulfillment = in_array($action, Operations::FULFILLMENT, true);
        if (!$fulfillment && !in_array($action, Operations::PROFILE, true)) {
            return $this->error($result, 422, __('Choose a listed operation.'));
        }
        $write = in_array($action, self::WRITES, true);
        if (
            ($fulfillment && !$this->_authorization->isAllowed('KramKit_ProductImport::fulfill'))
            || ($write && !$this->canApply())
            || ($write && !$fulfillment && !$this->_authorization->isAllowed('KramKit_ProductImport::manage'))
        ) {
            return $this->error($result, 403, __('Your role cannot perform this operation.'));
        }
        if ($write && $request->getPostValue('confirm') !== '1') {
            return $this->error($result, 422, __('Review the operation and select its confirmation.'));
        }

        try {
            $id = in_array($action, self::NO_ID, true) ? 0 : $this->postId('id');
            $input = in_array($action, ['inspect', 'migrate'], true) ? $this->profileInput() : [];
            $options = $this->options($action);
            if ($action === 'repair') {
                $options['actor'] = $this->actor();
                if ($request->getPostValue('subset') === '1') {
                    $file = $request->getFiles('rejections');
                    $json = $request->getPostValue('correction');
                    if (is_string($json) && strlen($json) <= 1048576) {
                        $row = json_decode($json, true, 4);
                        $input = is_array($row) ? [$row] : [];
                    } elseif (is_array($file) && ($file['error'] ?? null) === UPLOAD_ERR_OK
                        && is_string($file['tmp_name'] ?? null) && is_uploaded_file($file['tmp_name'])
                        && filesize($file['tmp_name']) <= self::MAX_CORRECTION_BYTES) {
                        $csv = @file_get_contents($file['tmp_name'], false, null, 0, self::MAX_CORRECTION_BYTES + 1);
                        if ($csv !== false && strlen($csv) <= self::MAX_CORRECTION_BYTES) {
                            $input = (new Reader())->read($csv, 'csv');
                        }
                    }
                    if (!$input) {
                        throw new InvalidArgumentException('Choose a correction CSV up to 4 MiB or edit one rejected record.');
                    }
                }
            }
            $data = $this->operations->execute($action, $id, $options, $input);
            $payload = ['operation' => $action, 'data' => $this->preserveIntegers($data)];
            if (in_array($action, ['clone', 'restore-profile', 'migrate', 'cutover'], true)) {
                $payload['profile_url'] = $this->getUrl('kkimport/manage/edit', ['id' => (int)$data['id']]);
                $payload['versions_url'] = $this->getUrl('kkimport/manage/desk', ['profile_id' => (int)$data['id']]);
            }
            if ($action === 'repair') {
                $payload['report_url'] = $this->getUrl('kkimport/manage/report', ['id' => (int)$data['id']]);
            }
            return $result->setData($payload);
        } catch (InvalidArgumentException $error) {
            return $this->error($result, 422, __($error->getMessage()));
        } catch (Throwable $error) {
            $this->logger->error('Import operation failed.', ['operation' => $action, 'exception' => $error]);
            return $this->error($result, 500, __('The import operation could not be completed.'));
        }
    }

    private function options(string $action): array
    {
        $options = [];
        foreach (self::OPTIONS[$action] ?? [] as $key) {
            $value = $this->getRequest()->getPostValue($key, '');
            if ($value === '' && in_array($key, self::OPTIONAL, true)) {
                continue;
            }
            if ($value === '' || !is_string($value) || strlen($value) > 256 || !mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidArgumentException('Complete the operation fields with valid values.');
            }
            if (isset(self::NUMBERS[$key])) {
                $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => [
                    'min_range' => 1, 'max_range' => self::NUMBERS[$key],
                ]]);
                if ($number === false) {
                    throw new InvalidArgumentException('Enter positive whole numbers within the field limits.');
                }
                $value = $number;
            }
            $options[$key] = $value;
        }
        return $options;
    }

    private function profileInput(): array
    {
        $json = $this->getRequest()->getPostValue('profile_json');
        if (!is_string($json) || strlen($json) > 262144 || !str_starts_with(ltrim($json), '{')) {
            throw new InvalidArgumentException('Enter a profile as a JSON object of up to 256 KiB.');
        }
        try {
            return json_decode($json, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new InvalidArgumentException('Check the profile JSON syntax and nesting.');
        }
    }

    private function preserveIntegers(array $data): array
    {
        foreach ($data as &$value) {
            if (is_int($value) && ($value > 9007199254740991 || $value < -9007199254740991)) {
                $value = (string)$value;
            } elseif (is_array($value)) {
                $value = $this->preserveIntegers($value);
            }
        }
        unset($value);
        return $data;
    }

    private function error(Json $result, int $status, \Magento\Framework\Phrase $message): Json
    {
        return $result->setHttpResponseCode($status)->setData(['message' => (string)$message]);
    }
}
