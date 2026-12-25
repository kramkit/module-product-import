<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Portal;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Fulfillment\Portal;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey\Validator;

class Update implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Validator $formKey,
        private readonly Access $access,
        private readonly Portal $portal,
        private readonly RedirectFactory $redirect,
        private readonly RawFactory $raw
    ) {
    }

    public function execute(): ResultInterface
    {
        if (!$this->access->secure() || !$this->formKey->validate($this->request)) {
            return Access::protect($this->raw->create()->setHttpResponseCode(403)->setContents((string)__('The supplier request could not be authorized.')));
        }
        try {
            $action = $this->field('operation');
            $website = $this->access->website();
            if ($action === 'login') {
                $grant = $this->portal->login($website, $this->field('reference'), $this->field('access_code'));
                $this->access->start($grant);
            } elseif ($action === 'logout') {
                $this->access->close();
            } else {
                $grant = $this->access->grant();
                $this->portal->response($website, $grant, $this->event($action, $grant));
                $this->access->notice((string)__('The supplier response was recorded.'));
            }
        } catch (InvalidArgumentException $error) {
            $this->access->notice((string)__($error->getMessage()));
        } catch (\Throwable) {
            $this->access->notice((string)__('The supplier response could not be completed.'));
        }
        return Access::protect($this->redirect->create()->setPath('kksupplier/portal/index', ['_secure' => true]));
    }

    private function event(string $action, array $grant): string
    {
        if (!in_array($action, ['ack', 'reject', 'shipment', 'cancel'], true)) {
            throw new InvalidArgumentException('Choose a supported supplier response.');
        }
        $base = [
            'schema' => 1, 'type' => $action, 'purchase_ref' => $grant['reference'] ?? '',
            'event_id' => 'portal-' . $this->field('event_id'),
        ];
        if ($action === 'cancel') {
            return json_encode($base + ['message_ref' => $this->field('message_ref')], JSON_THROW_ON_ERROR);
        }
        $line = ['line_id' => (int)$this->field('line_id')];
        $tracks = [];
        if ($action === 'shipment') {
            $quantity = $this->field('quantity');
            if (!preg_match('/^\d{1,12}(?:\.\d{1,4})?$/D', $quantity)) {
                throw new InvalidArgumentException('Enter a shipment quantity with at most four decimal places.');
            }
            $line['quantity'] = (float)$quantity;
            $number = $this->field('tracking');
            $carrier = $this->field('carrier');
            if ($number !== '' || $carrier !== '') {
                $tracks[] = ['title' => $carrier, 'number' => $number];
            }
            $base['tracks'] = $tracks;
        }
        return json_encode($base + ['lines' => [$line]], JSON_THROW_ON_ERROR);
    }

    private function field(string $name): string
    {
        $value = $this->request->getPostValue($name);
        if ($value === null) {
            return '';
        }
        if (!is_string($value) || strlen($value) > 256) {
            throw new InvalidArgumentException('Check the supplier form fields.');
        }
        return trim($value);
    }
}
