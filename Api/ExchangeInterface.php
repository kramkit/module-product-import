<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Api;

use KramKit\ProductImport\Model\Exchange\Result\Delivery;
use KramKit\ProductImport\Model\Exchange\Result\Profile;
use KramKit\ProductImport\Model\Exchange\Result\Report;
use KramKit\ProductImport\Model\Exchange\Result\Run;

interface ExchangeInterface
{
    /**
     * List profiles in one website.
     * @param int $websiteId
     * @return \KramKit\ProductImport\Model\Exchange\Result\Profile[]
     */
    public function profiles(int $websiteId): array;

    /**
     * Get profile metadata.
     * @param int $profileId
     * @return \KramKit\ProductImport\Model\Exchange\Result\Profile
     */
    public function profile(int $profileId): Profile;

    /**
     * Save a local profile from a JSON definition. Editing requires the current revision.
     * @param string $definition
     * @return \KramKit\ProductImport\Model\Exchange\Result\Profile
     */
    public function save(string $definition): Profile;

    /**
     * Stage a native or converted UTF-8 delivery.
     * @param int $profileId
     * @param int $revision
     * @param string $format
     * @param string $contents
     * @param string $options
     * @return \KramKit\ProductImport\Model\Exchange\Result\Delivery
     */
    public function stage(int $profileId, int $revision, string $format, string $contents, string $options = '{}'): Delivery;

    /**
     * Stage data from a deployment-provisioned ERP or PIM connection.
     * @param int $profileId
     * @param int $revision
     * @param string $alias
     * @param string $options
     * @return \KramKit\ProductImport\Model\Exchange\Result\Delivery
     */
    public function pull(int $profileId, int $revision, string $alias, string $options = '{}'): Delivery;

    /**
     * Stage an immutable published Product Feed artifact.
     * @param int $profileId
     * @param int $revision
     * @param int $feedId
     * @param int $runId
     * @return \KramKit\ProductImport\Model\Exchange\Result\Delivery
     */
    public function stageFeed(int $profileId, int $revision, int $feedId, int $runId = 0): Delivery;

    /**
     * Queue a preview for the current profile revision.
     * @param int $profileId
     * @param int $revision
     * @return \KramKit\ProductImport\Model\Exchange\Result\Run
     */
    public function preview(int $profileId, int $revision): Run;

    /**
     * Queue a write authorized by a clean preview.
     * @param int $profileId
     * @param int $previewId
     * @return \KramKit\ProductImport\Model\Exchange\Result\Run
     */
    public function apply(int $profileId, int $previewId): Run;

    /**
     * Pause, resume or cancel a supported run.
     * @param int $runId
     * @param string $command
     * @return \KramKit\ProductImport\Model\Exchange\Result\Run
     */
    public function control(int $runId, string $command): Run;

    /**
     * List up to 100 recent runs for a profile.
     * @param int $profileId
     * @return \KramKit\ProductImport\Model\Exchange\Result\Run[]
     */
    public function runs(int $profileId): array;

    /**
     * Get the status and counters for a run.
     * @param int $runId
     * @return \KramKit\ProductImport\Model\Exchange\Result\Run
     */
    public function run(int $runId): Run;

    /**
     * Read a cursor-paginated report.
     * @param int $runId
     * @param int $after
     * @param int $limit
     * @return \KramKit\ProductImport\Model\Exchange\Result\Report
     */
    public function report(int $runId, int $after = 0, int $limit = 100): Report;

    /**
     * Assign selected applied products to an Adobe Commerce shared catalog.
     * @param int $runId
     * @param int $catalogId
     * @param string[] $skus
     * @return bool
     */
    public function assignSharedCatalog(int $runId, int $catalogId, array $skus): bool;
}
