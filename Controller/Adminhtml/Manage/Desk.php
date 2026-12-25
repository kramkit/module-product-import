<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use KramKit\ProductImport\Controller\Adminhtml\PageAction;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Studio\Operations;
use KramKit\ProductImport\Model\Supplier\Hub;
use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Desk extends PageAction implements HttpGetActionInterface
{
    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        PageFactory $pages,
        private readonly Operations $operations,
        private readonly \KramKit\ProductImport\Model\Governance\Access $access,
        private readonly Profiles $profiles,
        private readonly History $history,
        private readonly Hub $hub
    ) {
        parent::__construct($context, $logger, $pages);
    }

    public function execute(): Page
    {
        $request = $this->getRequest();
        $section = $request->getParam('section', 'profiles');
        $sections = ['profiles', 'evidence', 'sourcing'];
        if ($this->_authorization->isAllowed('KramKit_ProductImport::fulfill')) {
            $sections[] = 'fulfillment';
        }
        $section = in_array($section, $sections, true) ? $section : 'profiles';
        $data = ['section' => $section, 'restricted' => $this->access->scope() !== null];
        try {
            if ($section === 'profiles') {
                $data['templates'] = $this->operations->execute('templates', 0, []);
            }
            if ($section === 'profiles' || $section === 'evidence') {
                $data['profiles'] = $this->profiles->all();
                if ($request->getParam('profile_id') !== null) {
                    $id = $this->requireId($request->getParam('profile_id'));
                    $data['profile'] = $this->profiles->get($id);
                    $operation = $section === 'profiles' ? 'versions' : 'compare';
                    $data[$operation] = $this->operations->execute($operation, $id, []);
                }
            }
            if ($section === 'sourcing') {
                $data['policies'] = $this->hub->all();
                if ($request->getParam('policy_id') !== null) {
                    $data['policy_id'] = $this->requireId($request->getParam('policy_id'));
                }
            }
            if ($section === 'evidence' && $request->getParam('run_id') !== null) {
                $id = $this->requireId($request->getParam('run_id'));
                $data['run_id'] = $id;
                if (!in_array($request->getParam('position'), [null, ''], true)) {
                    $position = $this->requireId($request->getParam('position'));
                    $data['position'] = $position;
                    $data['explain'] = $this->operations->execute('explain', $id, ['position' => $position]);
                } else {
                    $page = $this->requireId($request->getParam('row_page', 1));
                    $data['run'] = $this->history->summary($id);
                    $pages = max(1, (int)ceil((int)$data['run']['quarantined'] / 100));
                    $data['rejected'] = $this->operations->execute('rejected', $id, ['page' => min($page, $pages)]);
                }
            }
        } catch (Throwable $error) {
            $this->failure($error);
        }
        $page = $this->page(__('Import Operations'), $data);
        $page->setHeader('Cache-Control', 'private, no-store', true);
        return $page;
    }
}
