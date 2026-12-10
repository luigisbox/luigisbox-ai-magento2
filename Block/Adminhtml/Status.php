<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Block\Adminhtml;

use LuigisboxAi\Integration\Controller\Adminhtml\Status\Reconciliation as ReconciliationAction;
use LuigisboxAi\Integration\Cron\Reconciliation;
use LuigisboxAi\Integration\Cron\Send;
use LuigisboxAi\Integration\Model\CatalogDocument;
use LuigisboxAi\Integration\Model\Client;
use LuigisboxAi\Integration\Model\Config;
use LuigisboxAi\Integration\Model\Config\ReconciliationCron;
use LuigisboxAi\Integration\Model\Config\Source\ReconciliationSchedule;
use LuigisboxAi\Integration\Model\DocumentBuilder;
use LuigisboxAi\Integration\Model\PriceGroups;
use LuigisboxAi\Integration\Model\ReconciliationRunner;
use LuigisboxAi\Integration\Model\ReconciliationState;
use LuigisboxAi\Integration\Model\Queue;
use LuigisboxAi\Integration\Model\RunLog;
use LuigisboxAi\Integration\Model\SentObjects;
use LuigisboxAi\Integration\Model\Sync;
use Magento\Backend\Block\Template;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Cron\Model\ResourceModel\Schedule\CollectionFactory as CronRunsFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Module\PackageInfo;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The state of the synchronization: connection and the catalog of each store view, catalogs that
 * cannot be synced from their store views, the channels each catalog needs, whether cron runs and
 * whether the send and reconciliation jobs fail, what is waiting and what is held, the
 * reconciliation and its last result per catalog and type, whether changes reach Luigi's Box at all
 * and catalogs whose changes keep failing or being refused, a wait Luigi's Box asked for, how long
 * changes have been due, changes that could not be queued, held objects about to be left out of
 * reconciliations and those Luigi's Box keeps refusing, reconciliations whose catalog rejected some of
 * their deletes, customer groups past the limit of price lists, storefront price tokens that fail
 * to be minted, storefront requests that fail unexpectedly, the latest runs, objects Luigi's Box
 * rejected, the extension's version, and where one product stands in each catalog; its documents
 * only for those who may see products. What it reads is read once per page.
 */
class Status extends Template
{
    private const SEND_JOB = 'luigisbox_ai_send';
    /** Minutes after its start a run of the send job still running without its lock is taken to have broken off. */
    private const SEND_BROKEN_OFF_MINUTES = 3;
    /** The extension, as Magento knows its module. */
    private const MODULE = 'LuigisboxAi_Integration';
    /** Statuses of a cron run that ran to its end. */
    private const FINISHED = ['success', 'error'];
    /** Who may see a product's documents. */
    private const PRODUCTS_RESOURCE = 'Magento_Catalog::products';
    /** The job that runs every minute in the reconciliation's cron group. */
    private const RECONCILIATION_DUE_JOB = 'luigisbox_ai_reconciliation_due';
    /** Every job that can run a reconciliation. */
    private const RECONCILIATION_JOBS = ['luigisbox_ai_reconciliation', self::RECONCILIATION_DUE_JOB];
    /** Minutes without a run of a job that runs every minute before the page warns that cron is not running. */
    private const CRON_STALE_MINUTES = 10;
    /** Minutes a reconciliation job may take before it starts the reconciliation. */
    private const RECONCILIATION_START_MINUTES = 10;
    /**
     * Runs of a catalog's changes in a row that failed or had none of their objects accepted before
     * the page warns, so one passing failure does not.
     */
    private const FAILING_RUNS = 3;
    /** Minutes the oldest due change may wait before the page warns that changes lag. */
    private const LAG_WARNING_MINUTES = 30;
    /** Days an object has been held before the page warns that it is to be left out of reconciliations. */
    private const HELD_WARNING_DAYS = 1;
    /** Messages of a cron run Magento's cleanup marked failed as it was still running after a day. */
    private const CRON_TIMED_OUT = 'Time out';
    /** Rows shown in each list. */
    private const LIST_SIZE = 50;
    private const RUN_FILTERS = ['kind' => 'kind', 'store' => 'store_code', 'status' => 'status'];
    /** Every kind of run, in the order the run filter offers them. */
    private const RUN_KINDS = [
        RunLog::KIND_CHANGES,
        RunLog::KIND_RECONCILIATION,
        RunLog::KIND_QUEUE,
        RunLog::KIND_TOKEN,
        RunLog::KIND_STOREFRONT,
    ];
    /** Minutes an unexpected failure of a storefront request is shown for. */
    private const STOREFRONT_FAILURE_MINUTES = 60;

    /** @var array<string, mixed> what the page read once, by what it answers */
    private array $read = [];

    public function __construct(
        Template\Context $context,
        private readonly Config $config,
        private readonly Queue $queue,
        private readonly RunLog $runLog,
        private readonly ReconciliationSchedule $schedules,
        private readonly CronRunsFactory $cronRuns,
        private readonly ReconciliationState $reconciliationState,
        private readonly LockManagerInterface $lockManager,
        private readonly SentObjects $sentObjects,
        private readonly DocumentBuilder $documentBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly ProductResource $productResource,
        private readonly ReconciliationCron $reconciliationCron,
        private readonly CatalogDocument $catalogDocument,
        private readonly PriceGroups $priceGroups,
        private readonly Client $client,
        private readonly PackageInfo $packageInfo,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    /** The version of the extension installed. */
    public function getVersion(): string
    {
        return (string)$this->packageInfo->getVersion(self::MODULE);
    }

    public function isConnected(): bool
    {
        return $this->config->isConnected();
    }

    /** Whether an enabled store view has a catalog, so something is synced. */
    public function hasSyncedCatalog(): bool
    {
        return $this->config->catalogs() !== [];
    }

    /**
     * Every store view with its catalog; one without a catalog, or switched off, is not synced.
     *
     * @return array<int, array{code: string, name: string, active: bool, catalog_id: string}>
     */
    public function getCatalogs(): array
    {
        $catalogs = [];
        foreach ($this->storeManager->getStores() as $store) {
            $catalogs[] = [
                'code' => (string)$store->getCode(),
                'name' => (string)$store->getName(),
                'active' => (bool)$store->isActive(),
                'catalog_id' => $this->config->catalogId((int)$store->getId()),
            ];
        }

        return $catalogs;
    }

    /**
     * Why a catalog cannot be synced from its store views, for each such catalog.
     *
     * @return array<string, string> catalog ID => why
     */
    public function getCatalogProblems(): array
    {
        if (!array_key_exists('catalog_problems', $this->read)) {
            $problems = [];
            foreach ($this->config->catalogs() as $catalogId => $storeIds) {
                $problem = $this->config->catalogProblem((string)$catalogId, $storeIds);
                if ($problem !== null) {
                    $problems[(string)$catalogId] = $problem;
                }
            }
            $this->read['catalog_problems'] = $problems;
        }

        return $this->read['catalog_problems'];
    }

    /**
     * The channel each store view of a catalog needs in Luigi's Box, as the platform API takes it:
     * the products of the store view's market, with its own values under the usual names.
     *
     * @return array<int, array{store_code: string, channel: array}>
     */
    public function getChannels(): array
    {
        $channels = [];
        foreach ($this->config->catalogs() as $catalogId => $storeIds) {
            $catalogId = (string)$catalogId;
            if (isset($this->getCatalogProblems()[$catalogId])) {
                continue;
            }
            foreach ($storeIds as $storeId) {
                $store = $this->storeManager->getStore($storeId);
                $market = $this->config->marketKey($storeId);
                $aliases = [];
                foreach (CatalogDocument::PRODUCT_STORE_VIEW_FIELDS as $field) {
                    $aliases[$field] = $this->catalogDocument->suffixed($field, $market);
                }
                $channels[] = ['store_code' => (string)$store->getCode(), 'channel' => [
                    'catalog_id' => $catalogId,
                    'name' => (string)$store->getName(),
                    'visibility_filter' => ['operator' => 'and', 'conditions' => [
                        ['field' => CatalogDocument::MARKETS, 'operator' => 'in', 'value' => [$market]],
                    ]],
                    'attribute_aliases' => $aliases,
                ]];
            }
        }

        return $channels;
    }

    /**
     * The last reconciliation of each catalog and type, and those whose close still runs.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getReconciliations(): array
    {
        $reconciliations = [
            ...array_values($this->lastReconciliations()),
            ...$this->reconciliationState->closingReconciliations(),
        ];
        usort($reconciliations, fn (array $a, array $b) => [$a['binding'], $a['object_type'], $a['created_at']]
            <=> [$b['binding'], $b['object_type'], $b['created_at']]);

        return $reconciliations;
    }

    /**
     * The last finished reconciliation of each catalog and type.
     *
     * @return array<string, array<string, mixed>>
     */
    private function lastReconciliations(): array
    {
        return $this->read['last_reconciliations'] ??= $this->reconciliationState->lastReconciliations();
    }

    /**
     * Last reconciliations that deleted nothing because they would have deleted too much.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getBlockedReconciliations(): array
    {
        return array_values(array_filter(
            $this->lastReconciliations(),
            fn (array $reconciliation) => $reconciliation['status'] === 'blocked'
        ));
    }

    /**
     * Last reconciliations whose close the catalog carried out only in part, rejecting some deletes.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPartialReconciliations(): array
    {
        return array_values(array_filter(
            $this->lastReconciliations(),
            fn (array $reconciliation) => $reconciliation['status'] === 'partial'
        ));
    }

    /**
     * Last reconciliations that failed.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getFailedReconciliations(): array
    {
        return array_values(array_filter(
            $this->lastReconciliations(),
            fn (array $reconciliation) => $reconciliation['status'] === 'failed'
        ));
    }

    /**
     * Each catalog whose last few runs of changes all failed, or had none of their objects accepted
     * (nothing sent or deleted, objects rejected or held), with what the latest run says and how many
     * of the catalog's objects Luigi's Box rejects. A catalog that cannot be synced from its store
     * views is left out, as is one whose latest run stopped the whole run: the page says why.
     *
     * @return array<string, array{store_code: string, message: string, at: string, rejected: int}> catalog ID
     *     => state, `at` when the latest run was recorded (UTC)
     */
    public function getFailingCatalogs(): array
    {
        $stoppedRunId = $this->runStop()['run_id'] ?? null;
        $rejected = $this->countRejected();
        $failing = [];
        foreach ($this->config->catalogs() as $catalogId => $storeIds) {
            $catalogId = (string)$catalogId;
            if (isset($this->getCatalogProblems()[$catalogId])) {
                continue;
            }
            $storeCodes = $this->config->storeCodes($storeIds);
            $runs = $this->runLog->latest(
                self::FAILING_RUNS,
                ['kind' => RunLog::KIND_CHANGES, 'store_code' => $storeCodes]
            );
            if (count($runs) < self::FAILING_RUNS
                || array_filter($runs, fn (array $run) => !$this->acceptedNothing($run)) !== []
                || ($stoppedRunId !== null && (string)($runs[0]['run_id'] ?? '') === (string)$stoppedRunId)
            ) {
                continue;
            }
            $failing[$catalogId] = [
                'store_code' => $storeCodes,
                'message' => trim((string)$runs[0]['message']) ?: (string)__('no message'),
                'at' => (string)$runs[0]['created_at'],
                'rejected' => $rejected[$catalogId] ?? 0,
            ];
        }

        return $failing;
    }

    /**
     * Why changes reach no catalog: the failure that stopped the latest run of changes, and when that
     * run was recorded (UTC); null when it did not stop.
     *
     * @return ?array{message: string, at: string}
     */
    public function getConnectionFailure(): ?array
    {
        $run = $this->runStop();

        return $run === null ? null : [
            'message' => explode(Sync::MESSAGE_SEPARATOR, (string)$run['message'])[0],
            'at' => (string)$run['created_at'],
        ];
    }

    /**
     * How many objects Luigi's Box rejects in each catalog that has any, with its store views.
     *
     * @return array<int, array{store_code: string, catalog_id: string, rejected: int}>
     */
    public function getRejectedCounts(): array
    {
        $counts = [];
        foreach ($this->countRejected() as $catalogId => $rejected) {
            $catalogId = (string)$catalogId;
            $counts[] = [
                'store_code' => $this->storeCodes($catalogId),
                'catalog_id' => $catalogId,
                'rejected' => $rejected,
            ];
        }

        return $counts;
    }

    /**
     * How many objects Luigi's Box rejects in each catalog that has any.
     *
     * @return array<string, int> catalog ID => rejected
     */
    private function countRejected(): array
    {
        return $this->read['rejected'] ??= $this->sentObjects->countRejected();
    }

    /** The latest run of changes of the shop if it failed in a way that stopped the whole run; otherwise null. */
    private function runStop(): ?array
    {
        if (!array_key_exists('run_stop', $this->read)) {
            $run = $this->runLog->latest(1, ['kind' => RunLog::KIND_CHANGES])[0] ?? null;
            $this->read['run_stop'] = $run !== null && (int)($run['stopped'] ?? 0) === 1 ? $run : null;
        }

        return $this->read['run_stop'];
    }

    /** Whether a run of changes failed, or sent and deleted nothing while it rejected or held objects. */
    private function acceptedNothing(array $run): bool
    {
        return $run['status'] === 'error'
            || ($run['status'] === 'warning' && (int)$run['sent'] === 0 && (int)($run['deleted'] ?? 0) === 0);
    }

    /** Whether the admin user may ask for a reconciliation. */
    public function canRequestReconciliation(): bool
    {
        return $this->_authorization->isAllowed(ReconciliationAction::ADMIN_RESOURCE);
    }

    public function getSettingsUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => 'luigisbox_ai']);
    }

    public function getWaiting(): int
    {
        return $this->queue->count();
    }

    /**
     * Since when the change due longest has been due (UTC), how many minutes that is, and whether
     * that is long enough to warn; null when none is due. Queuing an object again resets its time.
     *
     * @return ?array{since: string, minutes: int, lagging: bool}
     */
    public function getOldestDue(): ?array
    {
        $since = $this->queue->oldestDueSince();
        if ($since === null) {
            return null;
        }
        $minutes = max(0, intdiv(time() - strtotime($since . ' UTC'), 60));

        return [
            'since' => $since,
            'minutes' => $minutes,
            'lagging' => $minutes > self::LAG_WARNING_MINUTES,
        ];
    }

    /** Until when Luigi's Box asked to wait before changes are sent again (HH:MM UTC), or null. */
    public function getWaitUntil(): ?string
    {
        $seconds = $this->client->waitSeconds();

        return $seconds > 0 ? gmdate('H:i', time() + $seconds) : null;
    }

    public function getHeldCount(): int
    {
        return $this->queue->countHeld();
    }

    /**
     * How many changes could not be queued, or could not request a reconciliation, since the last
     * reconciliation that reconciled anything started (or ever, when none did), with when that was
     * (UTC); null when every change was queued.
     *
     * @return ?array{count: int, since: ?string}
     */
    public function getUnqueuedChanges(): ?array
    {
        $since = $this->reconciliationState->lastReconciledStartedAt();
        $count = $this->runLog->count(['kind' => RunLog::KIND_QUEUE, 'status' => 'error'], $since);

        return $count === 0 ? null : ['count' => $count, 'since' => $since];
    }

    /**
     * The customer groups past the limit of price lists when group prices are sent, whose customers
     * get the prices of NOT LOGGED IN; empty otherwise.
     *
     * @return array<int, string> group ID => code
     */
    public function getPriceGroupsLeftOut(): array
    {
        return $this->config->isGroupPricesEnabled() ? $this->priceGroups->leftOut() : [];
    }

    /**
     * The store views of each catalog whose store views hand out storefront price tokens and whose
     * latest mint in the run log failed, since when (UTC) and why its tokens fail: since its first
     * failed mint after its latest successful one, or its oldest kept failed mint.
     *
     * @return array<int, array{store_code: string, since: string, reason: string}>
     */
    public function getTokenFailures(): array
    {
        $failures = [];
        foreach ($this->config->catalogs() as $storeIds) {
            if (array_filter($storeIds, fn (int $storeId) => $this->config->isTokenEndpointEnabled($storeId)) === []) {
                continue;
            }
            $storeCodes = $this->config->storeCodes($storeIds);
            $filters = ['kind' => RunLog::KIND_TOKEN, 'store_code' => $storeCodes];
            $latest = $this->runLog->latest(1, $filters)[0] ?? null;
            if ($latest === null || $latest['status'] !== 'error') {
                continue;
            }
            $minted = $this->runLog->latest(1, $filters + ['status' => 'ok'])[0] ?? null;
            $first = $this->runLog->first(
                $filters + ['status' => 'error'],
                $minted === null ? null : (string)$minted['created_at']
            ) ?? $latest;
            $failures[] = [
                'store_code' => $storeCodes,
                'since' => (string)$first['created_at'],
                'reason' => (string)$latest['message'],
            ];
        }

        return $failures;
    }

    /**
     * Each synced store view whose storefront requests (customer prices, price tokens) failed
     * unexpectedly within the last STOREFRONT_FAILURE_MINUTES, with when the first of them was
     * recorded (UTC) and what the latest says.
     *
     * @return array<int, array{store_code: string, since: string, reason: string}>
     */
    public function getStorefrontFailures(): array
    {
        $after = gmdate('Y-m-d H:i:s', time() - self::STOREFRONT_FAILURE_MINUTES * 60);
        $failures = [];
        foreach ($this->config->catalogs() as $storeIds) {
            foreach ($storeIds as $storeId) {
                $storeCode = $this->config->storeCodes([$storeId]);
                $filters = ['kind' => RunLog::KIND_STOREFRONT, 'store_code' => $storeCode, 'status' => 'error'];
                $first = $this->runLog->first($filters, $after);
                if ($first === null) {
                    continue;
                }
                $latest = $this->runLog->latest(1, $filters)[0] ?? $first;
                $failures[] = [
                    'store_code' => $storeCode,
                    'since' => (string)$first['created_at'],
                    'reason' => (string)$latest['message'],
                ];
            }
        }

        return $failures;
    }

    /** How many customer groups have price lists. */
    public function getPriceGroupsLimit(): int
    {
        return PriceGroups::LIMIT;
    }

    /** Minutes without a run of a job that runs every minute before cron is taken not to run it. */
    public function getCronStaleMinutes(): int
    {
        return self::CRON_STALE_MINUTES;
    }

    /** Minutes after its start before a requested reconciliation that stopped before its end tries again. */
    public function getStoppedRetryMinutes(): int
    {
        return ReconciliationState::RETRY_STOPPED_MINUTES;
    }

    /** Days Luigi's Box keeps an object that fails to build as it was last sent. */
    public function getHoldDays(): int
    {
        return ReconciliationRunner::HOLD_DAYS;
    }

    /**
     * Rows held after failed attempts, with their catalog's store views, last error, when they first
     * failed, and when reconciliations leave them out, as the page says it: for those whose last
     * attempt failed to build, the time (UTC) they are left out if they still fail to build; the
     * others are never left out.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getHeld(): array
    {
        return array_map(
            fn (array $row) => $row + [
                'store_code' => $this->storeCodes((string)$row['catalog_id']),
                'left_out' => $row['failing_since'] === null || $row['last_failure'] !== Queue::FAILURE_BUILD
                    ? (string)__('Not left out: reconciliations keep listing it')
                    : $this->leftOutAt((string)$row['failing_since']),
            ],
            $this->queue->held(self::LIST_SIZE)
        );
    }

    /**
     * How many rows whose last attempt failed to build have been failing for over a day, and when the
     * first of them is left out of reconciliations if it still fails to build (UTC); null when none has.
     *
     * @return ?array{count: int, first_left_out_at: string}
     */
    public function getHeldLongest(): ?array
    {
        $held = $this->queue->countHeldSince($this->heldWarningSince(), Queue::FAILURE_BUILD);
        if ($held['count'] === 0 || $held['first_failing_since'] === null) {
            return null;
        }

        return [
            'count' => $held['count'],
            'first_left_out_at' => $this->leftOutAt($held['first_failing_since']),
        ];
    }

    /**
     * How many rows whose last attempt Luigi's Box refused, or left unanswered, have been failing for
     * over a day.
     */
    public function getRefusedLongestCount(): int
    {
        return $this->queue->countHeldSince($this->heldWarningSince(), Queue::FAILURE_REFUSED)['count'];
    }

    /** Failing since when (UTC) a held row is warned about. */
    private function heldWarningSince(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::HELD_WARNING_DAYS * 86400);
    }

    /** When reconciliations leave out an object failing to build since the time (UTC). */
    private function leftOutAt(string $failingSince): string
    {
        return gmdate('Y-m-d H:i:s', strtotime($failingSince . ' UTC') + ReconciliationRunner::HOLD_DAYS * 86400);
    }

    /**
     * Objects Luigi's Box most recently rejected, with the reason.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRejected(): array
    {
        return array_map(
            fn (array $row) => $row + ['store_code' => $this->storeCodes((string)$row['catalog_id'])],
            $this->sentObjects->rejected(self::LIST_SIZE)
        );
    }

    /** The latest runs, filtered by the request's `kind`, `store` and `status`. */
    public function getRuns(): array
    {
        $filters = [];
        foreach (self::RUN_FILTERS as $param => $column) {
            $filters[$column] = (string)$this->getRequest()->getParam($param, '');
        }

        return $this->runLog->latest(self::LIST_SIZE, $filters);
    }

    /**
     * The choices of each run filter, value => label.
     *
     * @return array<string, array<string, string>>
     */
    public function getRunFilterOptions(): array
    {
        $kinds = [];
        foreach (self::RUN_KINDS as $kind) {
            $kinds[$kind] = $this->getKindLabel($kind);
        }
        $stores = [];
        foreach ($this->config->catalogs() as $storeIds) {
            $codes = $this->config->storeCodes($storeIds);
            $stores[$codes] = $codes;
        }

        return [
            'kind' => $kinds,
            'store' => $stores,
            'status' => ['ok' => 'ok', 'warning' => 'warning', 'error' => 'error'],
        ];
    }

    public function getFilterValue(string $param): string
    {
        return (string)$this->getRequest()->getParam($param, '');
    }

    public function getPageUrl(): string
    {
        return $this->getUrl('*/*/index');
    }

    public function getReconciliationUrl(): string
    {
        return $this->getUrl('*/*/reconciliation');
    }

    public function isReconciliationRequested(): bool
    {
        return $this->reconciliationState->isRequested();
    }

    /**
     * When the requested reconciliation starts, as the page says it: once the shop is connected, after
     * the one running now, once Magento cron runs the reconciliation's jobs again, not while the
     * every-minute reconciliation job fails, within a minute, or at its time; null when none is
     * requested.
     */
    public function getRequestedReconciliationLabel(): ?string
    {
        if (!$this->isReconciliationRequested()) {
            return null;
        }
        $startsAt = $this->getReconciliationStartsAt();

        return (string)match (true) {
            !$this->isConnected() => __('requested, starts once the shop is connected'),
            $this->isReconciliationRunning() => __('requested, starts after the one running now'),
            $this->isReconciliationCronStale()
                => __('requested, starts once Magento cron runs the reconciliation jobs again'),
            $this->getReconciliationJobError() !== null
                => __('requested, does not start while the reconciliation job fails'),
            $startsAt === null => __('requested, starts within a minute'),
            default => __('requested, starts at %1 UTC', $startsAt),
        };
    }

    /**
     * When the requested reconciliation starts (HH:MM UTC) if it waits for longer than a minute;
     * null when it starts within a minute or none is requested.
     */
    public function getReconciliationStartsAt(): ?string
    {
        $dueAt = $this->reconciliationState->requestDueAt();
        if ($dueAt === null) {
            return null;
        }
        $due = strtotime($dueAt . ' UTC');

        return $due > time() + 60 ? gmdate('H:i', $due) : null;
    }

    /** The product the merchant asked about, as typed: a SKU or a product ID. */
    public function getProductQuery(): string
    {
        return trim((string)$this->getRequest()->getParam('product', ''));
    }

    /**
     * Where the product asked about stands in each synced catalog: why it is left out, or its
     * document now, in the catalog and in each of its store views; whether it waits or is held (failed
     * and not due again yet), and why; what was last sent and whether Luigi's Box rejected it. Its
     * documents are null for an admin user who may not see products. Null when nothing was asked; an
     * empty list for an unknown product.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function getProductCheck(): ?array
    {
        $query = $this->getProductQuery();
        if ($query === '') {
            return null;
        }
        $productId = (int)($this->productResource->getIdBySku($query) ?: (ctype_digit($query) ? $query : 0));
        if ($productId === 0) {
            return [];
        }
        $canSeeDocuments = $this->canSeeDocuments();
        $result = [];
        foreach ($this->config->catalogs() as $catalogId => $storeIds) {
            $now = $this->documentBuilder->inspect($storeIds, $productId);
            if (!$canSeeDocuments) {
                $now['document'] = null;
                foreach (array_keys($now['store_views']) as $code) {
                    $now['store_views'][$code]['document'] = null;
                }
            }
            $queued = $this->queue->find((string)$catalogId, Queue::TYPE_PRODUCT, $productId);
            $result[] = [
                'store_code' => $this->config->storeCodes($storeIds),
                'catalog_id' => (string)$catalogId,
                'product_id' => $productId,
                'now' => $now,
                'queued' => $queued,
                'held' => $queued !== null && (int)$queued['attempts'] > 0
                    && strtotime($queued['retry_at'] . ' UTC') > time(),
                'sent' => $this->sentObjects->get((string)$catalogId, Queue::TYPE_PRODUCT, $productId),
            ];
        }

        return $result;
    }

    /** Whether the admin user may see a product's documents, which hold every private field. */
    public function canSeeDocuments(): bool
    {
        return $this->_authorization->isAllowed(self::PRODUCTS_RESOURCE);
    }

    /** The codes of the catalog's store views, or the catalog's ID when no store view syncs to it. */
    private function storeCodes(string $catalogId): string
    {
        $storeIds = $this->config->catalogs()[$catalogId] ?? [];

        return $storeIds === [] ? $catalogId : $this->config->storeCodes($storeIds);
    }

    /**
     * When Magento's cron last ran the send job (UTC), whether it succeeded or failed, from
     * cron's own history.
     */
    public function getLastCronRun(): ?string
    {
        return $this->lastJobRun([self::SEND_JOB]);
    }

    /** The error of the send job's latest finished run when it failed and did not break off, or null. */
    public function getCronError(): ?string
    {
        $run = $this->latestJobRun([self::SEND_JOB]);

        return $this->brokeOff($run) ? null : $this->jobError($run);
    }

    /**
     * When the send job's latest run, or else its latest finished run, started (UTC) if it broke off
     * without finishing, killed or out of memory; otherwise null.
     */
    public function getSendBrokenOffAt(): ?string
    {
        foreach ([$this->latestSendRun(), $this->latestJobRun([self::SEND_JOB])] as $run) {
            if ($this->brokeOff($run)) {
                return (string)$run['executed_at'];
            }
        }

        return null;
    }

    /**
     * The send job's latest run that started, running or not.
     *
     * @return ?array{status: string, messages: ?string, executed_at: string}
     */
    private function latestSendRun(): ?array
    {
        return $this->latestJobRun([self::SEND_JOB], statuses: ['running', ...self::FINISHED]);
    }

    /**
     * Whether a run of the send job broke off: it still counts as running a few minutes after it
     * started while no run holds the job's lock, or Magento's cron killed it (see wasKilled()).
     */
    private function brokeOff(?array $run): bool
    {
        if ($run === null) {
            return false;
        }
        if ($run['status'] === 'running') {
            return strtotime($run['executed_at'] . ' UTC') < time() - self::SEND_BROKEN_OFF_MINUTES * 60
                && !$this->isSending();
        }

        return $this->wasKilled($run);
    }

    /**
     * Whether Magento's cron marked a run failed that broke off: without a message, as it marks a run
     * still counted as running when the job's next run starts (a job that throws always leaves its
     * message), or because it still counted as running after a day.
     */
    private function wasKilled(array $run): bool
    {
        return $run['status'] === 'error'
            && in_array(trim((string)$run['messages']), ['', self::CRON_TIMED_OUT], true);
    }

    /**
     * When Magento's cron last ran the job of the reconciliation's group that runs every minute
     * (UTC), whether it succeeded or failed.
     */
    public function getLastReconciliationCronRun(): ?string
    {
        return $this->lastJobRun([self::RECONCILIATION_DUE_JOB]);
    }

    /**
     * The error of the latest finished run of the job of the reconciliation's group that runs every
     * minute when it failed and was not killed (see wasKilled()), or null. While it fails, requested
     * reconciliations do not start and closes are not followed.
     */
    public function getReconciliationJobError(): ?string
    {
        $run = $this->latestJobRun([self::RECONCILIATION_DUE_JOB]);

        return $run === null || $this->wasKilled($run) ? null : $this->jobError($run);
    }

    /**
     * Whether no reconciliation runs and cron has not run the reconciliation's group for a while, so
     * none starts.
     */
    public function isReconciliationCronStale(): bool
    {
        // A long reconciliation runs inside the every-minute job, whose next runs wait for it.
        return $this->read['reconciliation_cron_stale'] ??= !$this->isReconciliationRunning()
            && $this->isStale($this->getLastReconciliationCronRun());
    }

    /**
     * What became of the last reconciliation if it is not running and never finished: when it started
     * (UTC), and that it `stopped` before its end (with why, and whether one runs again within
     * minutes), `failed` as the cron job that started it failed (with the job's error), or else
     * `broke_off`. A job Magento's cron marked failed only because it still ran after a day, or
     * without a message, was killed: that is no error of the job. Null otherwise.
     *
     * @return ?array{outcome: string, started_at: string, reason?: string, retries_soon?: bool, error?: string}
     */
    public function getLastReconciliationOutcome(): ?array
    {
        $started = $this->reconciliationState->lastStartedAt();
        $finished = $this->reconciliationState->lastFinishedAt();
        if ($started === null || $this->isReconciliationRunning() || ($finished !== null && $finished >= $started)) {
            return null;
        }
        $stop = $this->reconciliationState->lastStop();
        if ($stop !== null) {
            return ['outcome' => 'stopped', 'started_at' => $started] + $stop;
        }
        $from = gmdate('Y-m-d H:i:s', strtotime($started . ' UTC') - self::RECONCILIATION_START_MINUTES * 60);
        $run = $this->latestJobRun(self::RECONCILIATION_JOBS, $from, $started);
        $error = $run === null || $this->wasKilled($run) ? null : $this->jobError($run);

        return $error === null
            ? ['outcome' => 'broke_off', 'started_at' => $started]
            : ['outcome' => 'failed', 'started_at' => $started, 'error' => $error];
    }

    /** When cron last ran one of the jobs (UTC), whether it succeeded or failed. */
    private function lastJobRun(array $jobCodes): ?string
    {
        return $this->latestJobRun($jobCodes)['executed_at'] ?? null;
    }

    /**
     * The status, messages and start (UTC) of the latest run of the jobs in one of the statuses (by
     * default those that succeeded or failed), optionally only of those executed between two times
     * (UTC); a failed one first among runs executed in the same second.
     *
     * @param string[] $statuses
     * @return ?array{status: string, messages: ?string, executed_at: string}
     */
    private function latestJobRun(
        array $jobCodes,
        ?string $from = null,
        ?string $to = null,
        array $statuses = self::FINISHED,
    ): ?array {
        $key = 'job_run ' . json_encode([$jobCodes, $from, $to, $statuses]);
        if (!array_key_exists($key, $this->read)) {
            $runs = $this->cronRuns->create()
                ->addFieldToFilter('job_code', ['in' => $jobCodes])
                ->addFieldToFilter('status', ['in' => $statuses]);
            if ($from !== null) {
                $runs->addFieldToFilter('executed_at', ['gteq' => $from]);
            }
            if ($to !== null) {
                $runs->addFieldToFilter('executed_at', ['lteq' => $to]);
            }
            $runs->getSelect()->order(['executed_at DESC', new \Zend_Db_Expr("status = 'error' DESC")]);
            $run = $runs->setPageSize(1)->getFirstItem();
            $this->read[$key] = $run->getId() === null ? null : [
                'status' => (string)$run->getData('status'),
                'messages' => $run->getData('messages'),
                'executed_at' => (string)$run->getData('executed_at'),
            ];
        }

        return $this->read[$key];
    }

    /** The error of a run of a job when it failed, or null. */
    private function jobError(?array $run): ?string
    {
        if ($run === null || $run['status'] !== 'error') {
            return null;
        }

        return trim((string)$run['messages']) ?: (string)__('no message');
    }

    /** When the last reconciliation finished (UTC), or null if none ever did. */
    public function getReconciliationFinishedAt(): ?string
    {
        return $this->reconciliationState->lastFinishedAt();
    }

    /** Whether a reconciliation is running now, not only following closes. */
    public function isReconciliationRunning(): bool
    {
        return $this->read['reconciliation_running'] ??= $this->lockManager->isLocked(Reconciliation::RUN_LOCK);
    }

    /** Whether a run of the send job holds its lock. */
    private function isSending(): bool
    {
        return $this->read['sending'] ??= $this->lockManager->isLocked(Send::LOCK);
    }

    /** Whether the last reconciliation ran to the end without reconciling any catalog or type. */
    public function didReconciliationReconcileNothing(): bool
    {
        $finished = $this->reconciliationState->lastFinishedAt();

        return $finished !== null && $this->reconciliationState->lastReconciledAt() !== $finished;
    }

    /**
     * Whether no run of the send job ever started, or the latest started too long ago, so cron does
     * not run it; a run still running, holding the job's lock, is not stale.
     */
    public function isCronStale(): bool
    {
        $run = $this->latestSendRun();
        if ($run !== null && $run['status'] === 'running' && $this->isSending()) {
            return false;
        }

        return $this->isStale($run['executed_at'] ?? null);
    }

    /** Whether a job that runs every minute last ran (UTC) too long ago, or never. */
    private function isStale(?string $lastRun): bool
    {
        return $lastRun === null || strtotime($lastRun . ' UTC') < time() - self::CRON_STALE_MINUTES * 60;
    }

    /** The chosen reconciliation schedule, with the cron expression it runs on in this shop. */
    public function getScheduleLabel(): string
    {
        $value = (string)$this->_scopeConfig->getValue(ReconciliationCron::SCHEDULE_PATH);
        $cron = (string)$this->_scopeConfig->getValue(ReconciliationCron::PATH);
        foreach ($this->schedules->toOptionArray() as $option) {
            if ($option['value'] === $value) {
                return $option['label'] . ' (' . $cron . ')';
            }
        }

        return $cron;
    }

    public function getKindLabel(string $kind): string
    {
        return match ($kind) {
            RunLog::KIND_CHANGES => (string)__('Changes sent'),
            RunLog::KIND_RECONCILIATION => (string)__('Reconciliation'),
            RunLog::KIND_QUEUE => (string)__('Queuing'),
            RunLog::KIND_TOKEN => (string)__('Storefront price tokens'),
            RunLog::KIND_STOREFRONT => (string)__('Storefront requests'),
            default => $kind,
        };
    }

    /**
     * The customer groups left out of price lists, as the page names them.
     *
     * @param array<int, string> $groups group ID => code
     */
    public function getPriceGroupsLeftOutLabel(array $groups): string
    {
        return implode(', ', array_map(fn (int $id, string $code) => "$code ($id)", array_keys($groups), $groups));
    }

    /**
     * How many objects Luigi's Box rejects in each catalog, as the page says it.
     *
     * @param array<int, array{store_code: string, catalog_id: string, rejected: int}> $counts
     */
    public function getRejectedCountsLabel(array $counts): string
    {
        return implode('; ', array_map(
            fn (array $count) => (string)__(
                '%1 in store views %2 (catalog %3)',
                $count['rejected'],
                $count['store_code'],
                $count['catalog_id']
            ),
            $counts
        ));
    }

    /**
     * What became of the last reconciliation that never finished, as the page says it.
     *
     * @param array{outcome: string, started_at: string, reason?: string, retries_soon?: bool, error?: string} $outcome
     *     getLastReconciliationOutcome()
     */
    public function getOutcomeLabel(array $outcome): string
    {
        return (string)match (true) {
            $outcome['outcome'] === 'stopped' && $outcome['retries_soon'] => __(
                'the one started at %1 UTC stopped: %2. It is tried again %3 minutes after it started',
                $outcome['started_at'],
                $outcome['reason'],
                $this->getStoppedRetryMinutes()
            ),
            $outcome['outcome'] === 'stopped' => __(
                'the one started at %1 UTC stopped: %2. The next scheduled reconciliation tries again',
                $outcome['started_at'],
                $outcome['reason']
            ),
            $outcome['outcome'] === 'failed' => __(
                'the one started at %1 UTC failed: %2. Details are in var/log/cron.log',
                $outcome['started_at'],
                $outcome['error']
            ),
            default => __(
                'the one started at %1 UTC broke off without finishing, for example out of memory '
                    . 'or killed; see the PHP error log',
                $outcome['started_at']
            ),
        };
    }

    /**
     * What was last sent of a checked product, as the page says it.
     *
     * @param array{status: string, identity: ?string, message: ?string} $sent
     */
    public function getSentLabel(array $sent): string
    {
        return (string)match ($sent['status']) {
            'deleted' => __('as a delete of %1', (string)$sent['identity']),
            'rejected' => __(
                '%1 rejected by Luigi\'s Box: %2',
                (string)$sent['identity'],
                (string)$sent['message']
            ),
            default => __('accepted as %1', (string)$sent['identity']),
        };
    }

    /**
     * Where a checked product stands in one store view, as the page says it.
     *
     * @param array{error: ?string, reason: ?string} $inStoreView
     */
    public function getStoreViewCheckLabel(string $code, array $inStoreView): string
    {
        return (string)match (true) {
            $inStoreView['error'] !== null => __('In %1: fails to build: %2', $code, $inStoreView['error']),
            $inStoreView['reason'] !== null => __('In %1: no: %2', $code, $inStoreView['reason']),
            default => __('In %1', $code),
        };
    }

    /** The choice of a run filter that filters nothing. */
    public function getAnyFilterLabel(string $param): string
    {
        return (string)match ($param) {
            'kind' => __('Any run'),
            'store' => __('Any store views'),
            default => __('Any status'),
        };
    }
}
