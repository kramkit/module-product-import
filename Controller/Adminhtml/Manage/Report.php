<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use KramKit\ProductImport\Controller\Adminhtml\PageAction;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Profiles;
use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Report extends PageAction implements HttpGetActionInterface
{
    private const PAGE_SIZE = 50;

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        PageFactory $pages,
        private readonly History $history,
        private readonly \KramKit\ProductImport\Model\Governance\Access $access,
        private readonly Profiles $profiles,
        private readonly \KramKit\ProductImport\Model\Insight\Review $review,
        private readonly \KramKit\ProductImport\Model\Governance\Approval $approval
    ) {
        parent::__construct($context, $logger, $pages);
    }

    public function execute(): Page|Redirect
    {
        try {
            $id = $this->requireId($this->getRequest()->getParam('id'));
            $requestedPage = $this->requireId($this->getRequest()->getParam('row_page', 1));
            $run = $this->history->summary($id);
            $pages = max(1, (int)ceil((int)$run['total'] / self::PAGE_SIZE));
            $page = min($requestedPage, $pages);
            $rows = $this->history->slice($id, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
            try {
                $profile = $this->profiles->get((int)$run['profile_id']);
            } catch (\InvalidArgumentException) {
                $profile = ['revision' => 0, 'mode' => ''];
            }

            return $this->page(__('Import Report'), [
                'restricted' => $this->access->scope() !== null,
                'critical' => $this->approval->required($run),
                'reviewer' => $this->approval->required($run) ? $this->approval->reviewer($run) : null,
                'actor' => $this->actor(),
                'run' => $run, 'rows' => $this->review->annotate($run, $rows), 'row_page' => $page, 'row_pages' => $pages, 'profile' => $profile,
            ]);
        } catch (Throwable $error) {
            $this->failure($error);
            return $this->redirectTo('history');
        }
    }
}
