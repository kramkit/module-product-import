<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use InvalidArgumentException;
use JsonException;
use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Model\Profiles;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

class Save extends ManageAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::manage';

    private const FIELDS = [
        'name', 'filename', 'mode', 'website_id', 'store_id', 'default_source', 'delimiter', 'encoding',
        'record_path', 'version_column', 'allow_zero_price', 'schedule', 'connection', 'policy_id', 'supplier',
        'feed_id', 'webhook_id', 'export_id', 'seo_check', 'max_changes', 'max_price_change', 'max_zero_stock',
        'max_unavailable', 'max_disabled', 'max_shrink', 'min_rows', 'max_age_minutes', 'max_qty_change', 'batch_size',
        'shadow', 'shadow_days', 'cutover_run', 'skip_invalid', 'adaptive', 'workers', 'after_profile_id', 'identifier',
        'html', 'media_connection', 'trigger_enabled', 'stock_operation', 'manifest_column', 'preserve_edits',
        'identity_create', 'group_related', 'forecast', 'filters_json',
    ];

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly Profiles $profiles,
        private readonly DataPersistorInterface $formData
    ) {
        parent::__construct($context, $logger);
    }

    public function execute(): Redirect
    {
        $id = 0;
        try {
            $request = $this->getRequest();
            $submittedId = $request->getPostValue('id');
            $id = in_array($submittedId, ['0', 0], true) ? 0 : $this->requireId($submittedId);
            $revision = $id ? $this->postId('revision') : 0;
            $input = $request->getPostValue('profile');
            if (!is_array($input)) {
                throw new InvalidArgumentException('Enter the import profile settings.');
            }

            $draft = $this->draft($input) + ['id' => $id, 'revision' => $revision];
            $persistKey = 'kramkit_product_import_profile_' . $id;
            $this->formData->set($persistKey, $draft);
            $existing = $id ? $this->profiles->get($id) : [];
            $data = $draft + $existing;
            if (isset($draft['mapping_rows'])) {
                $data['mapping'] = $this->mapping($draft['mapping_rows']);
            }
            if (isset($draft['filters_json'])) {
                $data['filters'] = $this->jsonObject($draft['filters_json'], 'Check the source filter conditions.');
            }
            if (isset($draft['transforms_json'])) {
                $data['transforms'] = $this->transformations($draft['transforms_json']);
            }
            if (isset($draft['join_json'])) {
                $data['join'] = $this->jsonObject($draft['join_json'], 'Use a JSON object to configure the secondary file join.');
            }
            $canApply = $this->canApply();
            if (!$canApply) {
                $existingSeo = $existing['seo_check'] ?? 0;
                if (isset($data['seo_check']) && (string)$data['seo_check'] !== (string)$existingSeo) {
                    throw new InvalidArgumentException('Apply Imports permission is required to change the SEO integration.');
                }
                $data['seo_check'] = $existingSeo;
            }
            $saved = $this->profiles->save($data, $canApply);
            $this->formData->clear($persistKey);
            $this->messageManager->addSuccessMessage(__('Import profile saved.'));
            return $this->redirectTo('edit', ['id' => (int)$saved['id']]);
        } catch (Throwable $error) {
            $this->failure($error);
            return $this->redirectTo('edit', $id ? ['id' => $id] : []);
        }
    }

    private function draft(array $input): array
    {
        $data = array_intersect_key($input, array_flip(self::FIELDS));
        foreach ($data as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('Check the import profile settings.');
            }
        }
        $data += ['allow_zero_price' => '0'];
        if (isset($input['mapping_json'])) {
            if (!is_string($input['mapping_json']) || strlen($input['mapping_json']) > 524288) {
                throw new InvalidArgumentException('Check the submitted field mapping.');
            }
            try {
                $input['mapping_rows'] = json_decode($input['mapping_json'], true, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new InvalidArgumentException('Check the submitted field mapping.');
            }
            if (!is_array($input['mapping_rows'])) {
                throw new InvalidArgumentException('Supply the complete field mapping.');
            }
        }
        if (isset($input['mapping_rows']) || ($input['mapping_editor'] ?? null) === '1') {
            $rows = $input['mapping_rows'] ?? [];
            if (!is_array($rows) || count($rows) > 512) {
                throw new InvalidArgumentException('Check the source field mappings.');
            }
            foreach ($rows as $row) {
                if (
                    !is_array($row) || !is_string($row['target'] ?? null) || !is_string($row['source'] ?? null)
                    || strlen($row['target']) > 256 || strlen($row['source']) > 1024
                ) {
                    throw new InvalidArgumentException('Check the source field mappings.');
                }
            }
            $data['mapping_rows'] = array_values($rows);
        } elseif (isset($input['mapping'])) {
            $data['mapping'] = $input['mapping'];
        }
        if (array_key_exists('transforms_json', $input)) {
            $json = $input['transforms_json'];
            if (!is_string($json) || strlen($json) > 131072) {
                throw new InvalidArgumentException('The transformation JSON is too large.');
            }
            $data['transforms_json'] = $json;
        }
        if (array_key_exists('join_json', $input)) {
            $json = $input['join_json'];
            if (!is_string($json) || strlen($json) > 4096) {
                throw new InvalidArgumentException('Check the secondary file join JSON.');
            }
            $data['join_json'] = $json;
        }
        return $data;
    }

    private function mapping(array $rows): array
    {
        $mapping = [];
        foreach ($rows as $row) {
            $target = trim($row['target']);
            $source = $row['source'];
            if ($source === '') {
                continue;
            }
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $target) || isset($mapping[$target])) {
                throw new InvalidArgumentException('Give each mapped source a unique Magento target field code.');
            }
            $mapping[$target] = $source;
        }
        return $mapping;
    }

    private function transformations(string $json): array
    {
        return $this->jsonObject($json, 'Use a JSON object with target field codes and ordered lists of transformation steps.');
    }

    private function jsonObject(string $json, string $message): array
    {
        try {
            $rules = json_decode(trim($json) === '' ? '{}' : $json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException($message);
        }
        if (!is_array($rules) || ($rules && array_is_list($rules))) {
            throw new InvalidArgumentException($message);
        }
        return $rules;
    }
}
