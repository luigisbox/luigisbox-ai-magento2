<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Psr\Log\LoggerInterface;

/**
 * The record of sync runs: what each sent, deleted and rejected, its status and message. Old rows
 * are pruned.
 */
class RunLog
{
    /** Runs that send the queued changes. */
    public const KIND_CHANGES = 'changes';
    /** Runs that reconcile a catalog with what Luigi's Box AI holds. */
    public const KIND_RECONCILIATION = 'reconciliation';
    /** Failures to queue a change or request a reconciliation. */
    public const KIND_QUEUE = 'queue';
    /** Minting storefront price tokens. */
    public const KIND_TOKEN = 'token';
    /** Unexpected failures of the storefront endpoints (/lbx/prices, /lbx/token). */
    public const KIND_STOREFRONT = 'storefront';

    private const TABLE = 'luigisbox_ai_run';
    private const KEEP_DAYS = 14;
    /** Longest store code list kept with a run. */
    private const STORE_CODE_LENGTH = 255;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * A delete count given as null, not reported, stays empty.
     *
     * @param array{seconds?: float, items?: int, sent?: int, deleted?: ?int, rejected?: ?int,
     *     status?: string, message?: ?string, stopped?: bool} $data stopped: whether the run's failure
     *     stopped the whole run, not only its catalog
     */
    public function add(string $kind, string $storeCode, array $data): void
    {
        $this->resource->getConnection()->insert($this->resource->getTableName(self::TABLE), [
            'kind' => $kind,
            'store_code' => mb_substr($storeCode, 0, self::STORE_CODE_LENGTH),
            'seconds' => round($data['seconds'] ?? 0, 2),
            'items' => $data['items'] ?? 0,
            'sent' => $data['sent'] ?? 0,
            'deleted' => array_key_exists('deleted', $data) ? $data['deleted'] : 0,
            'rejected' => array_key_exists('rejected', $data) ? $data['rejected'] : 0,
            'status' => $data['status'] ?? 'ok',
            'message' => $data['message'] ?? null,
            'stopped' => (int)($data['stopped'] ?? false),
        ]);
    }

    /**
     * Logs a failure as an error, then records it as an error run of the kind, with no store view;
     * never throws. A run that cannot be recorded is logged as a warning, as the database is likely
     * what failed.
     *
     * @param string $message what failed and what follows from it; the cause's message is appended
     */
    public function addSafely(string $kind, string $message, \Throwable $cause, LoggerInterface $logger): void
    {
        $message .= ': ' . $cause->getMessage();
        $logger->error("Luigi's Box AI: " . $message, ['exception' => $cause]);
        try {
            $this->add($kind, '', ['status' => 'error', 'message' => $message]);
        } catch (\Throwable $logFailure) {
            $logger->warning("Luigi's Box AI: could not record the failure as a run", ['exception' => $logFailure]);
        }
    }

    /**
     * The latest runs, optionally only of one kind, store view or status. A store code list is
     * matched as add() keeps it, cut to STORE_CODE_LENGTH.
     *
     * @param array{kind?: string, store_code?: string, status?: string} $filters
     * @return array<int, array<string, mixed>>
     */
    public function latest(int $limit = 50, array $filters = []): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE))
            ->order('run_id DESC')
            ->limit($limit);

        return $connection->fetchAll($this->filtered($select, $filters));
    }

    /**
     * How many runs there are, optionally only of one kind, store view or status, and only those
     * recorded after a time (UTC).
     *
     * @param array{kind?: string, store_code?: string, status?: string} $filters
     */
    public function count(array $filters = [], ?string $after = null): int
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->resource->getTableName(self::TABLE), 'COUNT(*)');
        if ($after !== null) {
            $select->where('created_at > ?', $after);
        }

        return (int)$connection->fetchOne($this->filtered($select, $filters));
    }

    /**
     * The earliest run, optionally only of one kind, store view or status, and only of those recorded
     * after a time (UTC); null when there is none.
     *
     * @param array{kind?: string, store_code?: string, status?: string} $filters
     * @return ?array<string, mixed>
     */
    public function first(array $filters = [], ?string $after = null): ?array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE))
            ->order('run_id ASC')
            ->limit(1);
        if ($after !== null) {
            $select->where('created_at > ?', $after);
        }
        $run = $connection->fetchRow($this->filtered($select, $filters));

        return is_array($run) ? $run : null;
    }

    /** The select narrowed to the runs of the kind, store view and status given, if any. */
    private function filtered(Select $select, array $filters): Select
    {
        foreach (['kind', 'store_code', 'status'] as $column) {
            $value = (string)($filters[$column] ?? '');
            if ($column === 'store_code') {
                $value = mb_substr($value, 0, self::STORE_CODE_LENGTH);
            }
            if ($value !== '') {
                $select->where("$column = ?", $value);
            }
        }

        return $select;
    }

    public function prune(): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['created_at < ?' => new \Zend_Db_Expr('NOW() - INTERVAL ' . self::KEEP_DAYS . ' DAY')]
        );
    }
}
