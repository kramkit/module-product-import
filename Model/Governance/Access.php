<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Governance;

use InvalidArgumentException;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;

class Access
{
    public function __construct(
        private readonly DeploymentConfig $config,
        private readonly State $state,
        private readonly Session $session,
        private readonly UserContextInterface $user,
        private readonly ResourceConnection $resource
    ) {
    }

    public function actor(): string
    {
        try {
            $area = $this->state->getAreaCode();
        } catch (LocalizedException) {
            $area = '';
        }
        if ($area === 'webapi_rest' || $area === 'webapi_soap') {
            $type = match ((int)$this->user->getUserType()) {
                UserContextInterface::USER_TYPE_ADMIN => 'admin:',
                UserContextInterface::USER_TYPE_INTEGRATION => 'integration:',
                default => throw new InvalidArgumentException('An authenticated integration or administrator is required.')
            };
            return $type . (int)$this->user->getUserId();
        }
        if ($area === 'adminhtml' && $this->session->getUser()) {
            return 'admin:' . (int)$this->session->getUser()->getId();
        }
        return 'system';
    }

    public function scope(): ?array
    {
        $accounts = $this->config->get('kramkit_import_controls/accounts', []);
        if (!$accounts) {
            return null;
        }
        $actor = $this->actor();
        if (!is_array($accounts)) {
            throw new InvalidArgumentException('Check the import account configuration.');
        }
        if ($actor === 'system' || !array_key_exists($actor, $accounts)) {
            return null;
        }
        return is_array($accounts[$actor]) ? $accounts[$actor] : [];
    }

    public function global(): void
    {
        if ($this->scope() !== null) {
            throw new InvalidArgumentException('This operation requires access to all import profiles.');
        }
    }

    public function website(int $website): void
    {
        $scope = $this->scope();
        if ($scope !== null && !in_array($website, (array)($scope['websites'] ?? []), true)) {
            throw new InvalidArgumentException('Website outside your import scope.');
        }
    }

    public function allows(array $profile): bool
    {
        $scope = $this->scope();
        if ($scope === null) {
            return true;
        }
        // Only a fixed source is knowable before reading a delivery. A chain can expand the scope.
        return in_array((int)($profile['id'] ?? 0), (array)($scope['profiles'] ?? []), true)
            && in_array((int)$profile['website_id'], (array)($scope['websites'] ?? []), true)
            && empty($profile['join']) && empty($profile['after_profile_id'])
            && empty($profile['feed_id']) && empty($profile['webhook_id']) && empty($profile['export_id'])
            && in_array($profile['mode'], ['prices','stock','update'], true)
            && !isset($profile['mapping']['source_code'])
            && (!isset($profile['mapping']['qty'])
                || in_array($profile['default_source'], (array)($scope['sources'] ?? []), true));
    }

    public function profile(array $profile): void
    {
        if (!$this->allows($profile)) {
            throw new InvalidArgumentException('Profile, website or inventory source outside your import scope.');
        }
    }

    public function visible(array $run): bool
    {
        $scope = $this->scope();
        if ($scope === null) {
            return true;
        }
        $id = (int)$run['profile_id'];
        if (!in_array($id, (array)($scope['profiles'] ?? []), true)) {
            return false;
        }
        $db = $this->resource->getConnection();
        $definition = $db->fetchOne($db->select()->from(
            $this->resource->getTableName('kramkit_import_revision'), 'definition'
        )->where('profile_id = ?', $id)->where('revision = ?', (int)$run['revision']));
        return $definition && $this->allows(['id' => $id] + json_decode($definition, true, 64, JSON_THROW_ON_ERROR));
    }

    public function critical(int $id): bool
    {
        $ids = $this->config->get('kramkit_import_controls/dual_approval', []);
        return $ids === true || in_array($id, array_map('intval', (array)$ids), true);
    }
}
