<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * What was last sent for each object and catalog: its `@id` in the catalog, its fingerprint,
 * and whether Luigi's Box accepted it.
 */
class SentObjects
{
    public const STATUS_SENT = 'sent';
    public const STATUS_DELETED = 'deleted';
    public const STATUS_REJECTED = 'rejected';

    private const TABLE = 'luigisbox_ai_sent';
    private const CHUNK = 1000;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Records what was sent now for each object.
     *
     * @param array<string, array{identity: ?string, fingerprint: ?string, status: string, message: ?string}> $objects
     *     object key (`product/123`) => what was sent and how Luigi's Box took it
     */
    public function record(string $catalogId, array $objects): void
    {
        $connection = $this->resource->getConnection();
        foreach (array_chunk($objects, self::CHUNK, true) as $chunk) {
            $rows = [];
            foreach ($chunk as $key => $object) {
                [$type, $objectId] = explode('/', (string)$key, 2);
                $rows[] = [
                    'catalog_id' => $catalogId,
                    'object_type' => $type,
                    'object_id' => (int)$objectId,
                    'identity' => $object['identity'],
                    'identity_hash' => $object['identity'] === null ? null : $this->hash($object['identity']),
                    'fingerprint' => $object['fingerprint'],
                    'status' => $object['status'],
                    'message' => $object['message'],
                ];
            }
            $connection->insertOnDuplicate(
                $this->resource->getTableName(self::TABLE),
                $rows,
                [
                    'identity', 'identity_hash', 'fingerprint', 'status', 'message',
                    'sent_at' => new \Zend_Db_Expr('CURRENT_TIMESTAMP'),
                ]
            );
        }
    }

    /**
     * The `@id` each of the objects was last sent with, for those the catalog may still hold: sent
     * with one and not deleted since. With $acceptedOnly, only for those Luigi's Box accepted then.
     *
     * @param int[] $objectIds
     * @return array<int, string> object ID => `@id`
     */
    public function identities(
        string $catalogId,
        string $objectType,
        array $objectIds,
        bool $acceptedOnly = false
    ): array {
        if ($objectIds === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $identities = [];
        $status = $acceptedOnly ? ['status = ?', self::STATUS_SENT] : ['status <> ?', self::STATUS_DELETED];
        foreach (array_chunk($objectIds, self::CHUNK) as $chunk) {
            $identities += $connection->fetchPairs(
                $connection->select()
                    ->from($this->resource->getTableName(self::TABLE), ['object_id', 'identity'])
                    ->where('catalog_id = ?', $catalogId)
                    ->where('object_type = ?', $objectType)
                    ->where('object_id IN (?)', $chunk)
                    ->where('identity IS NOT NULL')
                    ->where(...$status)
            );
        }

        return array_map('strval', $identities);
    }

    /**
     * The `@id` and `@version` each of the objects was last sent with, for those the catalog may
     * still hold: sent with both and not deleted since.
     *
     * @param int[] $objectIds
     * @return array<int, array{identity: string, fingerprint: string}> object ID => what was last sent
     */
    public function versions(string $catalogId, string $objectType, array $objectIds): array
    {
        if ($objectIds === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $versions = [];
        foreach (array_chunk($objectIds, self::CHUNK) as $chunk) {
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($this->resource->getTableName(self::TABLE), ['object_id', 'identity', 'fingerprint'])
                    ->where('catalog_id = ?', $catalogId)
                    ->where('object_type = ?', $objectType)
                    ->where('object_id IN (?)', $chunk)
                    ->where('identity IS NOT NULL')
                    ->where('fingerprint IS NOT NULL')
                    ->where('status <> ?', self::STATUS_DELETED)
            );
            foreach ($rows as $row) {
                $versions[(int)$row['object_id']] = [
                    'identity' => (string)$row['identity'],
                    'fingerprint' => (string)$row['fingerprint'],
                ];
            }
        }

        return $versions;
    }

    /**
     * The objects the catalog holds under the given `@id`s: last sent with them, and accepted.
     * Found by the hashes of the `@id`s (an index), or by key when the caller can tell the object
     * IDs from the `@id`s.
     *
     * @param string[] $identities
     * @param int[]|null $objectIds the objects the `@id`s can belong to, when known
     * @return array<string, int> `@id` => object ID
     */
    public function objectIds(
        string $catalogId,
        string $objectType,
        array $identities,
        ?array $objectIds = null
    ): array {
        if ($identities === [] || $objectIds === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), ['identity', 'object_id'])
            ->where('catalog_id = ?', $catalogId)
            ->where('object_type = ?', $objectType)
            ->where('identity_hash IN (?)', array_map(fn (string $identity) => $this->hash($identity), $identities))
            // The hashes find the rows, the `@id`s themselves tell them apart.
            ->where('identity IN (?)', $identities)
            ->where('status = ?', self::STATUS_SENT);
        if ($objectIds !== null) {
            $select->where('object_id IN (?)', $objectIds);
        }

        return array_map('intval', $connection->fetchPairs($select));
    }

    /**
     * Which of the `@id`s the catalog holds for objects other than the given ones: last sent with
     * them for another object, and accepted. With $evenRejected, also those last sent with them and
     * rejected, which a later send of theirs may yet take.
     *
     * @param string[] $identities
     * @param int[] $objectIds the objects not to count
     * @return string[] the `@id`s held for other objects
     */
    public function heldByOthers(
        string $catalogId,
        string $objectType,
        array $identities,
        array $objectIds,
        bool $evenRejected = false
    ): array {
        if ($identities === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $held = [];
        foreach (array_chunk($identities, self::CHUNK) as $chunk) {
            $select = $connection->select()
                ->from($this->resource->getTableName(self::TABLE), ['identity'])
                ->where('catalog_id = ?', $catalogId)
                ->where('object_type = ?', $objectType)
                ->where('identity_hash IN (?)', array_map(fn (string $identity) => $this->hash($identity), $chunk))
                // The hashes find the rows, the `@id`s themselves tell them apart.
                ->where('identity IN (?)', $chunk)
                ->where(...($evenRejected ? ['status <> ?', self::STATUS_DELETED] : ['status = ?', self::STATUS_SENT]));
            if ($objectIds !== []) {
                $select->where('object_id NOT IN (?)', $objectIds);
            }
            $held = [...$held, ...$connection->fetchCol($select)];
        }

        return array_values(array_unique(array_map('strval', $held)));
    }

    /** The hash an `@id` is found by: SHA-1 in hex, as MySQL's SHA1() computes it. */
    private function hash(string $identity): string
    {
        return sha1($identity);
    }

    /** Whether anything was ever sent to the catalog, or to any catalog without one. */
    public function hasAny(?string $catalogId = null): bool
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), [new \Zend_Db_Expr('1')])
            ->limit(1);
        if ($catalogId !== null) {
            $select->where('catalog_id = ?', $catalogId);
        }

        return (bool)$connection->fetchOne($select);
    }

    /**
     * @return array{identity: ?string, fingerprint: ?string, status: string, message: ?string,
     *     sent_at: string}|null
     */
    public function get(string $catalogId, string $objectType, int $objectId): ?array
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from(
                    $this->resource->getTableName(self::TABLE),
                    ['identity', 'fingerprint', 'status', 'message', 'sent_at']
                )
                ->where('catalog_id = ?', $catalogId)
                ->where('object_type = ?', $objectType)
                ->where('object_id = ?', $objectId)
        );

        return $row ?: null;
    }

    /**
     * How many objects Luigi's Box rejected when they were last sent, per catalog that has any.
     *
     * @return array<string, int> catalog ID => rejected objects
     */
    public function countRejected(): array
    {
        $connection = $this->resource->getConnection();

        return array_map('intval', $connection->fetchPairs(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE), ['catalog_id', 'COUNT(*)'])
                ->where('status = ?', self::STATUS_REJECTED)
                ->group('catalog_id')
        ));
    }

    /**
     * Rejected objects, the most recently sent first.
     *
     * @return array<int, array{catalog_id: string, object_type: string, object_id: int, identity: ?string,
     *     message: ?string, sent_at: string}>
     */
    public function rejected(int $limit): array
    {
        $connection = $this->resource->getConnection();

        return $connection->fetchAll(
            $connection->select()
                ->from(
                    $this->resource->getTableName(self::TABLE),
                    ['catalog_id', 'object_type', 'object_id', 'identity', 'message', 'sent_at']
                )
                ->where('status = ?', self::STATUS_REJECTED)
                ->order('sent_at DESC')
                ->limit($limit)
        );
    }
}
