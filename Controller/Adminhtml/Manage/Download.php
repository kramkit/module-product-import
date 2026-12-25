<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use InvalidArgumentException;
use KramKit\ProductImport\Controller\Adminhtml\ManageAction;
use KramKit\ProductImport\Controller\Adminhtml\Response\CsvResponse;
use KramKit\ProductImport\Controller\Adminhtml\Response\CsvResponseFactory;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\History;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Psr\Log\LoggerInterface;
use Throwable;

class Download extends ManageAction implements HttpGetActionInterface
{
    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly CsvResponseFactory $responses,
        private readonly History $history
    ) {
        parent::__construct($context, $logger);
    }

    public function execute(): CsvResponse|Redirect
    {
        $stream = null;
        try {
            $id = $this->requireId($this->getRequest()->getParam('id'));
            $stream = LocalFile::temporary();
            $this->history->writeCsv($id, $stream);
            $bytes = ftell($stream);
            if ($bytes === false || $bytes === 0 || !rewind($stream)) {
                throw new InvalidArgumentException('The CSV report could not be prepared.');
            }
            return $this->responses->create()->attach($stream, $id, $bytes);
        } catch (Throwable $error) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $this->failure($error);
            return $this->redirectTo('history');
        }
    }
}
