<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Objects waiting to be sent, one row per synced catalog and object.
 *
 * Queuing an object that is already waiting only bumps its revision, so a change made
 * while the object is being sent survives the send and goes out on the next run. A row
 * that failed waits longer before each new attempt, so it never blocks the rows behind it.
 *
 * A failure to queue is logged, never thrown. Queuing asked for inside an open transaction waits
 * until it commits, and is dropped when it rolls back.
 */
class Queue
{
    public const TYPE_PRODUCT = 'product';
    public const TYPE_CATEGORY = 'category';
    public const TYPE_BRAND = 'brand';
    public const TYPE_ARTICLE = 'article';
    /** Queued as a reconciliation found the object missing or outdated in Luigi's Box. */
    public const REASON_RECONCILIATION = 'reconciliation';
    /** Queued as a product naming the brand was accepted, so the catalog has the brand. */
    public const REASON_PRODUCT_BRAND = 'product_brand';
    /** Why a row is held when the process ended while building it alone, as when it ran out of memory. */
    public const BUILD_ENDED_THE_PROCESS = 'The process ended while building it';
    /** A held row's last attempt failed to build its document. */
    public const FAILURE_BUILD = 'build';
    /** A held row's last attempt was refused by Luigi's Box, or got no answer. */
    public const FAILURE_REFUSED = 'refused';

    private const TABLE = 'luigisbox_ai_queue';
    private const CHUNK = 1000;
    /** Longest wait between two attempts at a row that failed, in minutes. */
    private const MAX_RETRY_MINUTES = 60;
    /** Reasons that ask for an object again without a change to it: a held row stays held. */
    private const REASONS_NOT_A_CHANGE = [self::REASON_RECONCILIATION, self::REASON_PRODUCT_BRAND];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly ProductResource $productResource,
        private readonly LoggerInterface $logger,
        private readonly RunLog $runLog,
        private readonly MetadataPool $metadataPool,
        private readonly ReconciliationState $reconciliationState,
        private readonly StoreManagerInterface $storeManager,
    ) {
    }

    /**
     * Queues products for every synced catalog; in a catalog none of whose store views' websites
     * has a product, it builds as a delete. A part of a configurable, grouped or bundle
     * product also queues its parents (their price and availability depend on their parts), and
     * a parent its parts (whether and how they belong in search depends on the parent).
     *
     * @param int[] $productIds
     * @param int[]|null $relatedIds the products' parents and parts, as relatedProductIds() read them
     *     earlier; read now when null
     */
    public function addProducts(array $productIds, string $reason, ?array $relatedIds = null): void
    {
        $this->safely(function () use ($productIds, $reason, $relatedIds) {
            $productIds = $this->ids($productIds);
            if ($productIds === []) {
                return;
            }
            $productIds = $this->ids([...$productIds, ...($relatedIds ?? $this->relatedIds($productIds))]);
            foreach ($this->syncedCatalogIds() as $catalogId) {
                $this->insert($catalogId, self::TYPE_PRODUCT, $productIds, $reason);
            }
        });
    }

    /**
     * Parents of the given products, and parts of the given parents, as their links are now; none
     * when they cannot be read, which is logged, and a reconciliation is requested to send them.
     *
     * @param int[] $productIds
     * @return int[]
     */
    public function relatedProductIds(array $productIds): array
    {
        $productIds = $this->ids($productIds);
        if ($productIds === []) {
            return [];
        }
        try {
            return $this->ids($this->relatedIds($productIds));
        } catch (\Throwable $e) {
            $this->logger->error(
                "Luigi's Box AI: could not read the parents and parts of products: " . $e->getMessage(),
                ['exception' => $e]
            );
            // A reconciliation sends the parents and parts the changes concern. Inside an open
            // transaction it is requested once that commits, so the request holds no lock until then.
            $request = fn () => $this->reconciliationState->requestSafely(
                'the parents and parts of changed products could not be read'
            );
            if ($this->resource->getConnection()->getTransactionLevel() > 0) {
                $this->productResource->addCommitCallback($request);
            } else {
                $request();
            }

            return [];
        }
    }

    /**
     * @param string[] $skus
     */
    public function addProductsBySku(array $skus, string $reason): void
    {
        $this->safely(function () use ($skus, $reason) {
            $skus = array_values(array_unique(array_filter(array_map('strval', $skus))));
            if ($skus !== []) {
                $this->addProducts(array_values($this->productResource->getProductsIdsBySkus($skus)), $reason);
            }
        });
    }

    /**
     * Queues categories for every synced catalog; categories outside the roots of a catalog's
     * store views go out as deletes for that catalog.
     *
     * @param int[] $categoryIds
     */
    public function addCategories(array $categoryIds, string $reason): void
    {
        $this->addToEveryCatalog(self::TYPE_CATEGORY, $categoryIds, $reason);
    }

    /**
     * Queues blog posts for every synced catalog; a post published in none of a catalog's store
     * views builds as a delete there.
     *
     * @param int[] $postIds
     */
    public function addArticles(array $postIds, string $reason): void
    {
        $this->addToEveryCatalog(self::TYPE_ARTICLE, $postIds, $reason);
    }

    /**
     * Queues objects for one catalog.
     *
     * @param int[] $objectIds
     */
    public function addForCatalog(string $catalogId, string $objectType, array $objectIds, string $reason): void
    {
        $this->safely(fn () => $this->insert($catalogId, $objectType, $this->ids($objectIds), $reason));
    }

    /**
     * Queues objects for one catalog, throwing when that fails rather than logging it. Queuing
     * chosen as a deadlock's victim is queued once more first.
     *
     * @param int[] $objectIds
     */
    public function addForCatalogOrFail(string $catalogId, string $objectType, array $objectIds, string $reason): void
    {
        $this->onceMoreOnDeadlock(fn () => $this->insert($catalogId, $objectType, $this->ids($objectIds), $reason));
    }

    /**
     * The oldest rows of one catalog and object type that are due, with how many failed attempts
     * each has had since it was last queued for a change, with how many rows a build that never
     * ended started it (0 when none did: see startBuilding()), and whether it is held, or was until
     * now, as the process ended while building it alone (built_alone 1).
     *
     * @return array<int, array{queue_id: int, object_id: int, revision: int, attempts: int, build_batch: int,
     *     built_alone: int}>
     */
    public function take(string $catalogId, string $objectType, int $limit): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(
                $this->resource->getTableName(self::TABLE),
                [
                    'queue_id', 'object_id', 'revision', 'attempts', 'build_batch',
                    'built_alone' => new \Zend_Db_Expr(
                        $connection->quoteInto('last_error <=> ?', self::BUILD_ENDED_THE_PROCESS)
                    ),
                ]
            )
            ->where('catalog_id = ?', $catalogId)
            ->where('object_type = ?', $objectType)
            ->where('retry_at IS NULL OR retry_at <= NOW()')
            ->order('queue_id')
            ->limit($limit);

        return array_map(
            fn (array $row) => array_map('intval', $row),
            $connection->fetchAll($select)
        );
    }

    /**
     * Removes rows that were sent, unless they were queued again in the meantime. Those keep their
     * row, but no longer count as failing since an earlier failure: the send ended it.
     *
     * @param array<int, array{queue_id: int, revision: int}> $rows
     */
    public function done(array $rows): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $this->onceMoreOnDeadlock(fn () => $connection->delete($table, $this->unchangedRows($chunk)));
            $this->onceMoreOnDeadlock(fn () => $connection->update(
                $table,
                ['failing_since' => null],
                ['queue_id IN (?)' => array_map(fn (array $row) => (int)$row['queue_id'], $chunk)]
            ));
        }
    }

    /**
     * Marks rows as being built, with how many are built together, until endBuilding(). A process
     * that ends while building them, as one that runs out of memory, leaves the mark, so the rows
     * it was building can be told apart from the others.
     *
     * @param array<int, array{queue_id: int}> $rows
     */
    public function startBuilding(array $rows): void
    {
        $this->markBuilding($rows, count($rows));
    }

    /**
     * Ends the mark of startBuilding().
     *
     * @param array<int, array{queue_id: int}> $rows
     */
    public function endBuilding(array $rows): void
    {
        $this->markBuilding($rows, null);
    }

    /**
     * Keeps rows that failed, with why and since when, and tries them again later: 2, 4, 8…
     * minutes after each attempt, at most an hour. A row keeps when it first failed until it is
     * sent, even when a change queues it again.
     *
     * @param array<int, array{queue_id: int, object_id: int, revision: int}> $rows
     * @param array<int, string> $errors object ID => why it failed
     * @param string $failure self::FAILURE_BUILD or self::FAILURE_REFUSED
     */
    public function retryLater(array $rows, array $errors, string $failure): void
    {
        $delay = 'LEAST(POW(2, attempts + 1), ' . self::MAX_RETRY_MINUTES . ')';
        $this->recordFailure($rows, $errors, $failure, "NOW() + INTERVAL $delay MINUTE");
    }

    /**
     * Records a failed attempt at rows, with why and since when, as retryLater() does, but leaves
     * them due: they are tried again on the next run.
     *
     * @param array<int, array{queue_id: int, object_id: int, revision: int}> $rows
     * @param array<int, string> $errors object ID => why it failed
     * @param string $failure self::FAILURE_BUILD or self::FAILURE_REFUSED
     */
    public function retryNow(array $rows, array $errors, string $failure): void
    {
        $this->recordFailure($rows, $errors, $failure, 'NOW()');
    }

    /**
     * Rows held after failed attempts, waiting for their next one, most attempted first, with
     * whether the last attempt failed to build (self::FAILURE_BUILD) or was refused (self::FAILURE_REFUSED).
     *
     * @return array<int, array{catalog_id: string, object_type: string, object_id: int, attempts: int,
     *     retry_at: string, last_error: ?string, last_failure: ?string, failing_since: ?string}>
     */
    public function held(int $limit): array
    {
        $connection = $this->resource->getConnection();

        return $connection->fetchAll(
            $connection->select()
                ->from(
                    $this->resource->getTableName(self::TABLE),
                    [
                        'catalog_id', 'object_type', 'object_id', 'attempts', 'retry_at', 'last_error',
                        'last_failure', 'failing_since',
                    ]
                )
                ->where('attempts > 0')
                ->where('retry_at > NOW()')
                ->order(['attempts DESC', 'queue_id'])
                ->limit($limit)
        );
    }

    /**
     * When each of the objects first failed (UTC), for those queued since a failed attempt.
     *
     * @param int[] $objectIds
     * @return array<int, string> object ID => when it first failed
     */
    public function failingSince(string $catalogId, string $objectType, array $objectIds): array
    {
        $connection = $this->resource->getConnection();
        $since = [];
        foreach (array_chunk($objectIds, self::CHUNK) as $chunk) {
            $since += $connection->fetchPairs(
                $connection->select()
                    ->from($this->resource->getTableName(self::TABLE), ['object_id', 'failing_since'])
                    ->where('catalog_id = ?', $catalogId)
                    ->where('object_type = ?', $objectType)
                    ->where('object_id IN (?)', $chunk)
                    ->where('failing_since IS NOT NULL')
            );
        }

        return array_map('strval', $since);
    }

    /** How many rows are held after failed attempts, waiting for their next one. */
    public function countHeld(): int
    {
        $connection = $this->resource->getConnection();

        return (int)$connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE), 'COUNT(*)')
                ->where('attempts > 0')
                ->where('retry_at > NOW()')
        );
    }

    /**
     * Rows held whose last attempt failed as $failure, waiting for their next one and failing since
     * $before (UTC, Y-m-d H:i:s) or earlier: how many, and since when the first of them fails.
     *
     * @param string $failure self::FAILURE_BUILD or self::FAILURE_REFUSED
     * @return array{count: int, first_failing_since: ?string}
     */
    public function countHeldSince(string $before, string $failure): array
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from(
                    $this->resource->getTableName(self::TABLE),
                    ['count' => 'COUNT(*)', 'first_failing_since' => 'MIN(failing_since)']
                )
                ->where('attempts > 0')
                ->where('retry_at > NOW()')
                ->where('last_failure = ?', $failure)
                ->where('failing_since <= ?', $before)
        ) ?: [];

        return [
            'count' => (int)($row['count'] ?? 0),
            'first_failing_since' => isset($row['first_failing_since']) ? (string)$row['first_failing_since'] : null,
        ];
    }

    /**
     * Since when the row due longest has been due (UTC): its queued_at when it was not yet attempted,
     * otherwise its retry_at; null when none is due. Queuing a row again resets its time.
     */
    public function oldestDueSince(): ?string
    {
        $connection = $this->resource->getConnection();
        $value = $connection->fetchOne(
            $connection->select()
                ->from(
                    $this->resource->getTableName(self::TABLE),
                    'MIN(CASE WHEN attempts = 0 THEN queued_at ELSE retry_at END)'
                )
                ->where('attempts = 0 OR retry_at <= NOW()')
        );

        return $value ? (string)$value : null;
    }

    /**
     * The object's row, if it is waiting to be sent.
     *
     * @return array{reason: string, queued_at: string, attempts: int, retry_at: ?string, last_error: ?string}|null
     */
    public function find(string $catalogId, string $objectType, int $objectId): ?array
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from(
                    $this->resource->getTableName(self::TABLE),
                    ['reason', 'queued_at', 'attempts', 'retry_at', 'last_error']
                )
                ->where('catalog_id = ?', $catalogId)
                ->where('object_type = ?', $objectType)
                ->where('object_id = ?', $objectId)
        );

        return $row ?: null;
    }

    /**
     * Drops rows of catalogs no store view has as its catalog any more. A catalog whose store views
     * are only switched off keeps its rows, to be sent once one is switched on again.
     */
    public function purgeUnsyncedCatalogs(): void
    {
        $catalogIds = array_values(array_unique(array_filter(array_map(
            fn ($store) => $this->config->catalogId((int)$store->getId()),
            $this->storeManager->getStores()
        ))));
        if ($catalogIds === []) {
            // No catalog at all is more likely a misread than a shop without any.
            return;
        }
        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['catalog_id NOT IN (?)' => $catalogIds]
        );
    }

    public function count(): int
    {
        $connection = $this->resource->getConnection();

        return (int)$connection->fetchOne(
            $connection->select()->from($this->resource->getTableName(self::TABLE), 'COUNT(*)')
        );
    }

    /**
     * @param array<int, array{queue_id: int}> $rows
     */
    private function markBuilding(array $rows, ?int $batch): void
    {
        $connection = $this->resource->getConnection();
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $this->onceMoreOnDeadlock(fn () => $connection->update(
                $this->resource->getTableName(self::TABLE),
                ['build_batch' => $batch],
                ['queue_id IN (?)' => array_map(fn (array $row) => (int)$row['queue_id'], $chunk)]
            ));
        }
    }

    /**
     * A condition matching each of the rows only while it has not been queued again.
     *
     * @param array<int, array{queue_id: int, revision: int}> $rows
     */
    private function unchangedRows(array $rows): string
    {
        $connection = $this->resource->getConnection();

        return implode(' OR ', array_map(
            fn (array $row) => $connection->quoteInto('queue_id = ?', (int)$row['queue_id'])
                . $connection->quoteInto(' AND revision = ?', (int)$row['revision']),
            $rows
        ));
    }

    /**
     * @param array<int, array{queue_id: int, object_id: int, revision: int}> $rows
     * @param array<int, string> $errors object ID => why it failed
     */
    private function recordFailure(array $rows, array $errors, string $failure, string $retryAt): void
    {
        $connection = $this->resource->getConnection();
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $cases = array_map(
                fn (array $row) => $connection->quoteInto('WHEN ? ', (int)$row['queue_id'])
                    . (isset($errors[$row['object_id']])
                        ? $connection->quoteInto('THEN ?', $errors[$row['object_id']])
                        : 'THEN NULL'),
                $chunk
            );
            $this->onceMoreOnDeadlock(fn () => $connection->update(
                $this->resource->getTableName(self::TABLE),
                [
                    'retry_at' => new \Zend_Db_Expr($retryAt),
                    'attempts' => new \Zend_Db_Expr('attempts + 1'),
                    'failing_since' => new \Zend_Db_Expr('IFNULL(failing_since, NOW())'),
                    'last_error' => new \Zend_Db_Expr('CASE queue_id ' . implode(' ', $cases) . ' END'),
                    'last_failure' => $failure,
                    'build_batch' => null,
                ],
                $this->unchangedRows($chunk)
            ));
        }
    }

    /**
     * @param int[] $objectIds
     */
    private function addToEveryCatalog(string $objectType, array $objectIds, string $reason): void
    {
        $this->safely(function () use ($objectType, $objectIds, $reason) {
            $objectIds = $this->ids($objectIds);
            foreach ($this->syncedCatalogIds() as $catalogId) {
                $this->insert($catalogId, $objectType, $objectIds, $reason);
            }
        });
    }

    /**
     * @param int[] $objectIds
     */
    private function insert(string $catalogId, string $objectType, array $objectIds, string $reason): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        foreach (array_chunk($objectIds, self::CHUNK) as $chunk) {
            $rows = array_map(
                fn (int $objectId) => [
                    'catalog_id' => $catalogId,
                    'object_type' => $objectType,
                    'object_id' => $objectId,
                    'reason' => $reason,
                ],
                $chunk
            );
            $fields = [
                'reason',
                'revision' => new \Zend_Db_Expr('revision + 1'),
                'queued_at' => new \Zend_Db_Expr('CURRENT_TIMESTAMP'),
            ];
            // A new change makes a row due again, even one waiting after failed attempts; a
            // reconciliation or an accepted product asking for the object again is no change, so a
            // held row stays held.
            if (!in_array($reason, self::REASONS_NOT_A_CHANGE, true)) {
                $fields += [
                    'attempts' => new \Zend_Db_Expr('0'),
                    'retry_at' => new \Zend_Db_Expr('NULL'),
                    'last_error' => new \Zend_Db_Expr('NULL'),
                    'last_failure' => new \Zend_Db_Expr('NULL'),
                ];
            }
            $connection->insertOnDuplicate($table, $rows, $fields);
        }
    }

    /**
     * Parents of the given products, and parts of the given parents.
     *
     * @param int[] $productIds
     * @return int[]
     */
    private function relatedIds(array $productIds): array
    {
        $connection = $this->resource->getConnection();
        $linkField = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
        $relations = $connection->select()
            ->from(['relation' => $this->resource->getTableName('catalog_product_relation')], [])
            ->join(
                ['parent' => $this->resource->getTableName('catalog_product_entity')],
                "parent.$linkField = relation.parent_id",
                []
            )
            ->distinct();
        $parents = $connection->fetchCol(
            (clone $relations)->columns('parent.entity_id')->where('relation.child_id IN (?)', $productIds)
        );
        $children = $connection->fetchCol(
            (clone $relations)->columns('relation.child_id')->where('parent.entity_id IN (?)', $productIds)
        );

        return array_map('intval', [...$parents, ...$children]);
    }

    /**
     * @return string[]
     */
    private function syncedCatalogIds(): array
    {
        return array_map('strval', array_keys($this->config->catalogs()));
    }

    private function safely(callable $queuing): void
    {
        if ($this->resource->getConnection()->getTransactionLevel() > 0) {
            // Magento runs the commit callbacks of a connection once its outermost transaction
            // commits, and drops them on a rollback. The product resource shares the default
            // connection, so the callback lands in the pool that very transaction commits.
            $this->productResource->addCommitCallback(fn () => $this->safely($queuing));

            return;
        }
        try {
            $this->onceMoreOnDeadlock($queuing);
        } catch (\Throwable $e) {
            $this->runLog->addSafely(
                RunLog::KIND_QUEUE,
                'A change could not be queued; the next reconciliation sends it',
                $e,
                $this->logger
            );
            try {
                $this->reconciliationState->request();
            } catch (\Throwable $requestFailure) {
                // The next scheduled reconciliation sends it.
                $this->logger->warning("Luigi's Box AI: could not request a reconciliation to send the change", [
                    'exception' => $requestFailure,
                ]);
            }
        }
    }

    private function onceMoreOnDeadlock(callable $queuing): void
    {
        try {
            $queuing();
        } catch (DeadlockException $e) {
            // done() deletes a row while insert() writes it, locking in the opposite order, and
            // InnoDB may roll either back as the deadlock's victim. Queuing again only bumps the
            // revision of rows it already wrote; the other writes are keyed by queue ID and revision.
            $queuing();
        }
    }

    /**
     * @return int[]
     */
    private function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }
}
