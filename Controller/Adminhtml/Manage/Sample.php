<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use InvalidArgumentException;
use JsonException;
use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Model\Onboarding\Sample as FileSample;
use Magento\Backend\App\Action;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Psr\Log\LoggerInterface;
use Throwable;

class Sample extends ManageAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::manage';

    public function __construct(
        Action\Context $context,
        private readonly LoggerInterface $logger,
        private readonly JsonFactory $json,
        private readonly Validator $formKeys,
        private readonly \KramKit\ProductImport\Model\Profiles $profiles,
        private readonly \KramKit\ProductImport\Model\Inbox $inbox,
        private readonly FileSample $sample,
        private readonly \KramKit\ProductImport\Model\Insight\Review $review,
        private readonly Config $eav
    ) {
        parent::__construct($context, $logger);
    }

    public function execute(): Json
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'private, no-store', true);
        $request = $this->getRequest();
        if (!$this->formKeys->validate($request)) {
            return $result->setHttpResponseCode(403)->setData(['message' => (string)__('Refresh the page and try again.')]);
        }
        try {
            $evaluation = $request->getPostValue('evaluation');
            if ($evaluation !== null) {
                return $result->setData($this->evaluate($evaluation));
            }
            if ($request->getPostValue('inbox_id') !== null) {
                if (!$this->canApply()) {
                    throw new InvalidArgumentException('Apply permission is required to inspect an existing delivery.');
                }
                $profile = $this->profiles->get($this->postId('inbox_id'));
                if ($profile['revision'] !== $this->postId('revision')) {
                    throw new InvalidArgumentException('Reload the profile and check its current revision.');
                }
                $attributes = $this->attributes();
                $data = $this->sample->read($this->inbox->pathFor($profile), $profile['filename'],
                    $profile['delimiter'], $profile['encoding'], $profile['record_path'], $attributes);
                $data['insights'] = $this->review->sample($data['source_rows'], $attributes);
                $data['drift'] = $this->review->drift($data, $profile);
                return $result->setData($data);
            }
            $file = $request->getFiles('sample_file');
            if (
                !is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
                || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
            ) {
                throw new InvalidArgumentException('Select a local file within the server upload limit.');
            }
            $keys = ['filename' => '', 'delimiter' => 'auto', 'encoding' => 'auto', 'record_path' => ''];
            foreach ($keys as $key => $default) {
                $value = $request->getPostValue($key, $default);
                if (!is_string($value)) {
                    throw new InvalidArgumentException('Check the sample file settings.');
                }
                $keys[$key] = $value;
            }

            $keys['attributes'] = $this->attributes();
            $data = $this->sample->read($file['tmp_name'], ...array_values($keys));
            $data['insights'] = $this->review->sample($data['source_rows'], $keys['attributes']);
            return $result->setData($data);
        } catch (InvalidArgumentException $error) {
            return $result->setHttpResponseCode(422)->setData(['message' => (string)__($error->getMessage())]);
        } catch (Throwable $error) {
            $this->logger->error('Product import file sample failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData(['message' => (string)__('The sample could not be read.')]);
        }
    }

    private function evaluate(mixed $json): array
    {
        if (!is_string($json) || strlen($json) > 2 * 1024 * 1024) {
            throw new InvalidArgumentException('The sample row and rule settings exceed the preview limit.');
        }
        try {
            $payload = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Check the sample row and rule settings.');
        }
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Check the sample row and rule settings.');
        }
        $result = $this->sample->evaluate($payload);
        $result['errors'] = array_map(static fn (string $error): string => (string)__($error), $result['errors']);
        foreach ($result['fields'] as &$field) {
            if (isset($field['error'])) {
                $field['error'] = (string)__($field['error']);
            }
            foreach ($field['steps'] as &$step) {
                if (isset($step['error'])) {
                    $step['error'] = (string)__($step['error']);
                }
            }
            unset($step);
        }
        unset($field);
        return $result;
    }

    private function attributes(): array
    {
        $attributes = [];
        foreach ($this->eav->getEntityAttributes(Product::ENTITY) as $attribute) {
            $code = (string)$attribute->getAttributeCode();
            if ($attribute->getIsUserDefined() || in_array($code, ['manufacturer', 'color', 'country_of_manufacture'], true)) {
                $attributes[$code] = (string)$attribute->getFrontendLabel();
            }
        }
        return $attributes;
    }
}
