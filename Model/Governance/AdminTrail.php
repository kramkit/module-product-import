<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Governance;

use Magento\Backend\App\AbstractAction;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Message\MessageInterface;

class AdminTrail
{
    private const SCOPED = ['index','history','report','download','preview','apply','approve','control','undo','upload'];

    public function __construct(
        private readonly Access $access,
        private readonly Journal $journal,
        private readonly ResourceConnection $resource,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirect
    ) {
    }

    public function aroundDispatch(AbstractAction $subject, callable $next, RequestInterface $request): mixed
    {
        if (!str_starts_with(get_class($subject), 'KramKit\\ProductImport\\Controller\\Adminhtml\\')) {
            return $next($request);
        }
        $actor = $this->access->actor();
        if ($actor === 'system') {
            return $next($request);
        }
        $action = strtolower((string)$request->getActionName());
        $controller = strtolower((string)$request->getControllerName());
        $targets = [];
        foreach (['id','profile_id','run_id','preview_id','website_id','policy_id','revision','line_id','workflow_id'] as $key) {
            $value = $request->getParam($key);
            if (is_scalar($value) && preg_match('/^[0-9]{1,18}$/D', (string)$value)) {
                $targets[$key] = (int)$value;
            }
        }
        $operation = $request->getParam('operation');
        if ($action === 'operate' && is_string($operation) && preg_match('/^[a-z-]{1,32}$/D', $operation)) {
            $targets['operation'] = $operation;
        }
        $id = $this->journal->begin($actor, $request->isPost() ? 'POST' : 'GET', $controller . '/' . $action, $targets);
        $outcome = 'exception';
        try {
            $evidence = $action === 'desk' && $request->getParam('section') === 'evidence';
            $analysis = $action === 'operate' && in_array($request->getPostValue('operation'),
                ['trace','explain','compare','rejected','repair'], true);
            if ($this->access->scope() !== null
                && ($controller !== 'manage' || (!$evidence && !$analysis && !in_array($action, self::SCOPED, true)))) {
                $outcome = 'denied';
                $this->messages->addErrorMessage(__('This operation requires unrestricted import access.'));
                return $this->redirect->create()->setPath('kkimport/manage/index');
            }
            $before = count($this->messages->getMessages()->getItemsByType(MessageInterface::TYPE_ERROR));
            $result = $next($request);
            $outcome = count($this->messages->getMessages()->getItemsByType(MessageInterface::TYPE_ERROR)) > $before
                || $subject->getResponse()->getHttpResponseCode() >= 400 ? 'error' : 'returned';
            return $result;
        } finally {
            $this->journal->finish($id, $outcome);
        }
    }

    public function page(int $before = 0): array
    {
        $this->access->global();
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('kramkit_import_audit'))->order('id DESC')->limit(100);
        if ($before) {
            $query->where('id < ?', $before);
        }
        return $db->fetchAll($query);
    }
}
