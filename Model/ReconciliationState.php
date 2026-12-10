<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * When the reconciliation last started, when it last ran to the end, and when it last reconciled at
 * least one catalog and type. A start later than the last end is a reconciliation running,
 * stopped (with why), or broken off. A reconciliation can also be requested: at once, also replacing
 * blocked reconciliations in every catalog or in some, or otherwise once a cooldown after the last run
 * has passed, so a burst of requests runs one reconciliation rather than one after another.
 *
 * It also keeps the reconciliations of each catalog and type: those whose close still runs in
 * Luigi's Box, and the last finished one; the objects being built, so a run that ends while building
 * them leaves them for the next; and the objects whose build ended the process when built alone.
 *
 * A reconciliation is an array{reconciliation_id: ?string, binding: string (the codes of the
 * catalog's store views), catalog_id: string, object_type: string, created_at: string, finished_at: ?string, status:
 * string, listed: int, sent: int, delete_sent: ?int, delete_rejected: ?int, message: ?string,
 * unreadable?: bool (its outcome cannot be read), closed_again?: bool (it was closed again after a failed close)},
 * its status `closing` while its close runs, then `succeeded`, `partial`, `blocked` or `failed`, and its times in
 * ISO 8601 UTC.
 *
 * Each change is made to the state read under a lock, so changes made at the same time do not overwrite
 * each other. The state is read once until it is changed, so what is read meanwhile agrees.
 */
class ReconciliationState
{
    private const FLAG = 'luigisbox_ai_reconciliation';
    /** Minutes after a start before a shop that was never reconciled tries again. */
    private const RETRY_UNRECONCILED_MINUTES = 60;
    /** Minutes after a start before a requested reconciliation that stopped before its end tries again. */
    public const RETRY_STOPPED_MINUTES = 10;
    /** Minutes after the last run before a request not asked to run at once runs. */
    private const REQUEST_COOLDOWN_MINUTES = 30;
    /** Held while the state is read, changed and saved. */
    private const LOCK = 'luigisbox_ai_reconciliation_state';
    /** Longest wait, in seconds, for another change to the state to end. */
    private const LOCK_SECONDS = 10;

    /** The state as last read or saved by this process, until it is changed. */
    private ?array $read = null;

    public function __construct(
        private readonly FlagManager $flagManager,
        private readonly LockManagerInterface $lockManager,
        private readonly RunLog $runLog,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Records that a reconciliation started; returns the catalogs in which it replaces blocked
     * reconciliations: null for every catalog.
     *
     * The requests it takes stay with it until it runs to the end: one that stops before (Luigi's
     * Box AI unavailable, the credentials refused, the process killed) leaves them to the next.
     *
     * @return ?string[] catalog IDs
     */
    public function started(): ?array
    {
        $taken = null;
        $this->change(function (array $state) use (&$taken) {
            $taken = $state['taken'] ?? null;
            if (!empty($state['requested'])) {
                $taken = [
                    'replace_all' => !empty($taken['replace_all']) || !empty($state['replace_all']),
                    'replace_in' => ($taken['replace_in'] ?? []) + ($state['replace_in'] ?? []),
                ];
            }

            return [
                'started_at' => $this->now(),
                'requested' => false,
                'replace_all' => false,
                'requested_now' => false,
                'replace_in' => [],
                'taken' => $taken,
            ] + $state;
        });

        // Array keys: a numeric ID would come back as an int.
        return empty($taken['replace_all'])
            ? array_map('strval', array_keys($taken['replace_in'] ?? []))
            : null;
    }

    /**
     * Records that the reconciliation ran to the end, and whether it reconciled anything; one that
     * did also keeps when it started.
     */
    public function finished(bool $reconciledAny): void
    {
        $now = $this->now();
        $this->change(
            fn (array $state) => ['finished_at' => $now, 'taken' => null]
                + ($reconciledAny
                    ? ['reconciled_at' => $now, 'reconciled_started_at' => $state['started_at'] ?? null] : [])
                + $state
        );
    }

    /**
     * Records why the reconciliation last started stopped before its end. The requests it took stay
     * for the next.
     */
    public function stopped(string $reason): void
    {
        $this->change(
            fn (array $state) => ['stopped' => ['started_at' => $state['started_at'] ?? null, 'reason' => $reason]]
                + $state
        );
    }

    /**
     * Why the reconciliation last started stopped before its end, and whether one runs again within
     * minutes, as it was requested; null if it did not stop.
     *
     * @return ?array{reason: string, retries_soon: bool}
     */
    public function lastStop(): ?array
    {
        $state = $this->load();
        $stopped = $state['stopped'] ?? null;
        if ($stopped === null || !isset($state['started_at']) || $stopped['started_at'] !== $state['started_at']) {
            return null;
        }

        return ['reason' => $stopped['reason'], 'retries_soon' => !empty($state['taken'])];
    }

    /**
     * Asks for a reconciliation that runs once the cooldown after the last run has passed, together
     * with every request made meanwhile.
     */
    public function request(): void
    {
        $this->change(fn (array $state) => ['requested' => true] + $state);
    }

    /**
     * Asks for a reconciliation that runs at once and opens reconciliations in every catalog and type,
     * also where the last one is blocked.
     */
    public function requestReplacingAll(): void
    {
        $this->change(fn (array $state) => ['requested' => true, 'replace_all' => true] + $state);
    }

    /**
     * Asks for a reconciliation as request() does, and never throws: a request that fails is logged
     * and recorded as a failed queuing run, and the next scheduled reconciliation sends the change.
     *
     * @param string $after what changed, as it completes "after …"
     */
    public function requestSafely(string $after): void
    {
        $this->safely(fn () => $this->request(), $after);
    }

    /** Asks for a reconciliation to run as soon as possible, without the cooldown. */
    public function requestNow(): void
    {
        $this->change(fn (array $state) => ['requested' => true, 'requested_now' => true] + $state);
    }

    /** Asks for a reconciliation to run as soon as possible that replaces blocked ones in the catalog. */
    public function requestReplacing(string $catalogId): void
    {
        $this->change(function (array $state) use ($catalogId) {
            $state['requested'] = true;
            $state['replace_in'][$catalogId] = true;

            return $state;
        });
    }

    /**
     * Makes a request, such as `fn () => $state->requestNow()`; one that fails is logged and recorded
     * as a failed queuing run instead of thrown, and the next scheduled reconciliation sends the
     * change.
     *
     * @param callable(): void $request
     * @param string $after what changed, as it completes "after …"
     */
    public function safely(callable $request, string $after): void
    {
        try {
            $request();
        } catch (\Throwable $e) {
            $this->runLog->addSafely(
                RunLog::KIND_QUEUE,
                "A reconciliation could not be requested after $after; the next scheduled one sends the change",
                $e,
                $this->logger
            );
        }
    }

    /**
     * Whether a reconciliation is due now: never run on this shop, requested at once or replacing
     * blocked reconciliations, requested otherwise and the last run ended (or started, when it
     * did not end) over 30 minutes ago, requested and stopped before its end over 10 minutes ago, or
     * never able to reconcile anything and last tried over an hour ago.
     */
    public function isDue(): bool
    {
        $state = $this->load();
        if (!isset($state['started_at'])) {
            return true;
        }
        $startedAt = strtotime($state['started_at'] . ' UTC');
        $requestDueAt = $this->requestDueTime($state);
        if ($requestDueAt !== null && $requestDueAt <= time()) {
            return true;
        }
        if (!empty($state['taken']) && $startedAt < time() - self::RETRY_STOPPED_MINUTES * 60) {
            return true;
        }

        return !isset($state['reconciled_at']) && $startedAt < time() - self::RETRY_UNRECONCILED_MINUTES * 60;
    }

    public function isRequested(): bool
    {
        return !empty($this->load()['requested']);
    }

    /**
     * When the requested reconciliation is due (UTC): now when it was requested at once or replacing
     * blocked reconciliations, or when no reconciliation ever started; otherwise once the
     * cooldown after the last run (its end, or its start when it did not end) has passed, or now if
     * it has. Null when none is requested.
     */
    public function requestDueAt(): ?string
    {
        $dueAt = $this->requestDueTime($this->load());

        return $dueAt === null ? null : gmdate('Y-m-d H:i:s', max(time(), $dueAt));
    }

    /** When the request in the state is due (Unix time), possibly in the past; null when none is requested. */
    private function requestDueTime(array $state): ?int
    {
        if (empty($state['requested'])) {
            return null;
        }
        if (!isset($state['started_at']) || !empty($state['replace_all'])
            || !empty($state['requested_now']) || !empty($state['replace_in'])) {
            return time();
        }
        $lastRun = max(
            strtotime($state['started_at'] . ' UTC'),
            strtotime(($state['finished_at'] ?? $state['started_at']) . ' UTC')
        );

        return $lastRun + self::REQUEST_COOLDOWN_MINUTES * 60;
    }

    /** When the last reconciliation started (UTC), or null if none ever did. */
    public function lastStartedAt(): ?string
    {
        return $this->load()['started_at'] ?? null;
    }

    /** When the last reconciliation ran to the end (UTC), or null if none ever did. */
    public function lastFinishedAt(): ?string
    {
        return $this->load()['finished_at'] ?? null;
    }

    /** When a reconciliation last reconciled at least one catalog and type (UTC), or null. */
    public function lastReconciledAt(): ?string
    {
        return $this->load()['reconciled_at'] ?? null;
    }

    /**
     * When the last reconciliation that reconciled at least one catalog and type started (UTC), or
     * null: it read every object as it was then.
     */
    public function lastReconciledStartedAt(): ?string
    {
        return $this->load()['reconciled_started_at'] ?? null;
    }

    /**
     * Records the objects of a catalog and type about to be built together, so a run that ends while
     * building them leaves them for the next to find (lastBuilding()).
     *
     * @param int[] $objectIds
     */
    public function building(string $catalogId, string $objectType, array $objectIds): void
    {
        $this->change(fn (array $state) => [
            'building' => ['catalog_id' => $catalogId, 'object_type' => $objectType, 'object_ids' => $objectIds],
        ] + $state);
    }

    /** Records that no object is being built. */
    public function built(): void
    {
        $this->change(function (array $state) {
            unset($state['building']);

            return $state;
        });
    }

    /**
     * The objects being built when the last record was made, and still recorded: those a run that ended
     * was building, unless a run builds now. Null when none is.
     *
     * @return ?array{catalog_id: string, object_type: string, object_ids: int[]}
     */
    public function lastBuilding(): ?array
    {
        return $this->load()['building'] ?? null;
    }

    /**
     * Objects of a catalog and type whose build ended the process when built alone, which
     * reconciliations do not build.
     *
     * @return int[]
     */
    public function endedBuilds(string $catalogId, string $objectType): array
    {
        return $this->load()['ended_builds'][$catalogId . '/' . $objectType] ?? [];
    }

    /**
     * Sets the objects of a catalog and type whose build ended the process when built alone.
     *
     * @param int[] $objectIds
     */
    public function setEndedBuilds(string $catalogId, string $objectType, array $objectIds): void
    {
        $this->change(function (array $state) use ($catalogId, $objectType, $objectIds) {
            $key = $catalogId . '/' . $objectType;
            if ($objectIds === []) {
                unset($state['ended_builds'][$key]);
            } else {
                $state['ended_builds'][$key] = $objectIds;
            }

            return $state;
        });
    }

    /** Keeps a reconciliation whose close still runs, to follow it until it finishes. */
    public function closing(array $reconciliation): void
    {
        $this->change(function (array $state) use ($reconciliation) {
            $state['closing'][(string)$reconciliation['reconciliation_id']] = $reconciliation;

            return $state;
        });
    }

    /**
     * Reconciliations whose close still runs.
     *
     * @return array<int, array<string, mixed>>
     */
    public function closingReconciliations(): array
    {
        return array_values($this->load()['closing'] ?? []);
    }

    /**
     * Records a finished reconciliation as the last of its catalog and type, unless one started
     * later is already recorded.
     */
    public function finishedReconciliation(array $reconciliation): void
    {
        $this->change(function (array $state) use ($reconciliation) {
            unset($state['closing'][(string)$reconciliation['reconciliation_id']]);

            return $this->withLast($state, $reconciliation);
        });
    }

    /**
     * The last finished reconciliation of each catalog and type.
     *
     * @return array<string, array<string, mixed>> "{catalog ID}/{type}" => reconciliation
     */
    public function lastReconciliations(): array
    {
        return $this->load()['last'] ?? [];
    }

    /**
     * @return array{started_at?: string, finished_at?: string, reconciled_at?: string,
     *     reconciled_started_at?: ?string, requested?: bool,
     *     replace_all?: bool, requested_now?: bool, replace_in?: array<string, true>,
     *     taken?: ?array{replace_all: bool, replace_in: array<string, true>},
     *     stopped?: array{started_at: ?string, reason: string},
     *     closing?: array, last?: array,
     *     building?: array{catalog_id: string, object_type: string, object_ids: int[]},
     *     ended_builds?: array<string, int[]>}
     */
    private function load(): array
    {
        return $this->read ??= $this->stored();
    }

    /** The state as saved now. */
    private function stored(): array
    {
        $data = $this->flagManager->getFlagData(self::FLAG);

        return is_array($data) ? $data : [];
    }

    /** The state with the reconciliation as the last of its catalog and type, unless one started later is. */
    private function withLast(array $state, array $reconciliation): array
    {
        $key = $reconciliation['catalog_id'] . '/' . $reconciliation['object_type'];
        if (!isset($state['last'][$key]) || $state['last'][$key]['created_at'] <= $reconciliation['created_at']) {
            $state['last'][$key] = $reconciliation;
        }

        return $state;
    }

    /**
     * Saves the state the change makes of the state read under the lock. A change that waited out the
     * lock is saved anyway.
     *
     * @param callable(array): array $change
     */
    private function change(callable $change): void
    {
        $locked = $this->lockManager->lock(self::LOCK, self::LOCK_SECONDS);
        $this->read = null;
        try {
            $this->flagManager->saveFlag(self::FLAG, $change($this->stored()));
        } finally {
            if ($locked) {
                $this->lockManager->unlock(self::LOCK);
            }
        }
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
