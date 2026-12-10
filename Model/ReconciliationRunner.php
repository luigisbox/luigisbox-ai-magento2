<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

/**
 * The reconciliation through content-api, per catalog and object type: opens a reconciliation,
 * lists the `@id` and `@version` of every object in batches, queues the objects Luigi's Box asks
 * for, and closes the reconciliation, which deletes the objects of the type carrying a `@version`
 * that it did not list. A reconciliation whose close still runs is followed on later runs until it
 * has ended; the first close that failed is followed by one more over the same list while the
 * reconciliation takes it. A blocked reconciliation is left for Luigi's Box support to close overriding
 * its delete threshold (https://docs.luigisbox.ai/indexing/reconciliation/#the-delete-threshold): until
 * it expires, a new reconciliation of its catalog and type opens only when one replacing blocked
 * reconciliations there is requested (ReconciliationState::requestReplacingAll(),
 * ReconciliationState::requestReplacing()). So does one whose outcome the client may not read, as it
 * could be blocked.
 */
class ReconciliationRunner
{
    /** Days an object that fails to build stays listed with what it was last sent with. */
    public const HOLD_DAYS = 7;
    /** Most objects in one batch of a reconciliation. */
    private const BATCH_SIZE = 1000;
    /** Longest `Retry-After`, in seconds, waited out before a failed batch or close is sent once more. */
    private const RETRY_MAX_WAIT = 30;
    /**
     * Hours from its opening in which a blocked reconciliation can still be closed past its threshold
     * (https://docs.luigisbox.ai/indexing/reconciliation/#the-delete-threshold).
     */
    private const BLOCKED_HOURS = 24;
    /** What reconciling one catalog and type came to. */
    private const CLOSING = 'closing';
    private const FAILED = 'failed';
    private const SKIP_CATALOG = 'skip_catalog';
    private const STOP_RUN = 'stop_run';
    /** A read failed for a reason every other read shares: no answer or token, refused credentials, a rate limit. */
    private const UNREACHABLE = 'unreachable';
    private const RECONCILIATION_NOT_FOUND = 'Luigi\'s Box AI no longer knows the reconciliation';
    /** Starts the message of a reconciliation the client may not read. */
    private const OUTCOME_UNREADABLE = 'Its outcome cannot be read: ';
    /** Starts the message of a reconciliation whose close still runs and whose last read failed. */
    private const READ_FAILED = 'Reading its progress failed; it is read again on the next run: ';
    /** The close was refused: Luigi's Box received a different number of objects than were listed. */
    private const LISTED_COUNT_MISMATCH = 'reconciliation_listed_count_mismatch';
    /**
     * The close was refused: the reconciliation takes no further close, as one was already taken, a newer
     * one replaced it, it expired, or its list was removed.
     */
    private const NOT_OPEN = 'reconciliation_not_open';
    /** `status_reason`s of a failed close that its creator can close again. */
    private const CLOSE_AGAIN_REASONS = ['stall', 'interrupted', 'internal_error'];
    /** Messages of a reconciliation that failed and takes no further close, per `status_reason`. */
    private const FINAL_FAILURES = [
        'preempted' => 'A newer reconciliation replaced it before its deletes were done; the next reconciliation '
            . 'deletes what is left',
        'abandoned' => 'It expired before its deletes were done; the next reconciliation deletes what is left',
    ];
    /** The close was refused: a close of another reconciliation of the catalog and type still runs. */
    private const CLOSE_RUNNING = 'reconciliation_close_running';
    /** A followed close whose reconciliation still reads open. */
    private const CLOSE_NEVER_ARRIVED = 'The close never reached Luigi\'s Box; nothing was deleted; the next '
        . 'reconciliation replaces it';
    private const TYPE_NAMES = [
        Queue::TYPE_CATEGORY => 'categories',
        Queue::TYPE_BRAND => 'brands',
        Queue::TYPE_PRODUCT => 'products',
        Queue::TYPE_ARTICLE => 'articles',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly Client $client,
        private readonly DocumentBuilder $documentBuilder,
        private readonly Queue $queue,
        private readonly SentObjects $sentObjects,
        private readonly ReconciliationState $state,
        private readonly RunLog $runLog,
        private readonly Articles $articles,
        private readonly ContentApi $contentApi,
    ) {
    }

    /**
     * Reconciles every synced catalog and type. Articles are reconciled only on shops with a supported
     * blog. A type that fails is recorded and skipped, so the others are still reconciled; a catalog
     * that cannot be synced from its store views (Config::catalogProblem()), or that refuses the
     * client, is skipped. When Luigi's Box AI cannot be reached, is unavailable, offers no
     * reconciliation, or refuses the credentials, the whole run stops, recording why, and the next
     * one tries again.
     */
    public function run(): void
    {
        if (!$this->config->isConnected()) {
            return;
        }
        $replaceIn = $this->state->started();
        // Still recorded from a run that ended while building them.
        $endedBuilding = $this->state->lastBuilding();
        $reconciledAny = false;
        foreach ($this->config->catalogs() as $catalogId => $storeIds) {
            // An array key: a numeric ID would come back as an int.
            $catalogId = (string)$catalogId;
            $problem = $this->config->catalogProblem($catalogId, $storeIds);
            if ($problem !== null) {
                $this->runLog->add(RunLog::KIND_RECONCILIATION, $this->config->storeCodes($storeIds), [
                    'status' => 'error',
                    'message' => $problem . '. The catalog is not reconciled until that changes',
                ]);
                continue;
            }
            $replaceBlocked = $replaceIn === null || in_array($catalogId, $replaceIn, true);
            foreach (Sync::TYPES as $type) {
                if ($type === Queue::TYPE_ARTICLE && !$this->articles->isAvailable()) {
                    continue;
                }
                $outcome = $this->reconcile($catalogId, $storeIds, $type, $replaceBlocked, $endedBuilding);
                if ($outcome === self::STOP_RUN) {
                    return;
                }
                if ($outcome === self::SKIP_CATALOG) {
                    continue 2;
                }
                $reconciledAny = $outcome === self::CLOSING || $reconciledAny;
            }
        }
        $this->state->finished($reconciledAny);
    }

    /**
     * Reads each reconciliation whose close still runs, records those that finished, and closes again
     * those whose first close failed. A read that gets no answer or no token, or has the credentials
     * refused or rate limited, leaves the rest to the next follow, as they would fail the same way.
     */
    public function follow(): void
    {
        foreach ($this->state->closingReconciliations() as $reconciliation) {
            if ($this->refresh($reconciliation) === self::UNREACHABLE) {
                return;
            }
        }
    }

    /**
     * Reads a reconciliation and records it when its close has finished, unless it was recorded blocked
     * and still is; returns the status read, `not_found`, `forbidden`, self::UNREACHABLE when it could not
     * be read for a reason no other read escapes (no answer, no token, the credentials refused, a rate
     * limit), or null when it could not be read otherwise, as with a server error of its own. One whose close still
     * runs and could not be read keeps why as its message until a read succeeds.
     *
     * One still open was followed after a close that may have been taken, and never was.
     *
     * The first failed close of a reconciliation followed is followed by one more (self::closeAgain()),
     * unless a newer reconciliation replaced it or it expired; when that one fails too, the
     * reconciliation is recorded failed.
     *
     * One whose outcome the client may not read could still be blocked: until it can no longer be
     * closed past its threshold, it is followed like one whose close still runs (a blocked one is left
     * as recorded), and then recorded failed.
     */
    private function refresh(array $reconciliation): ?string
    {
        $response = $this->client->request(
            'GET',
            $reconciliation['catalog_id'],
            $this->reconciliationSuffix($reconciliation)
        );
        // A 403 of the client's own (no token for the catalog) is read below as content-api's.
        if ($response['error'] !== null && $response['status'] !== 403) {
            // Never asked: its status is the client's own, not content-api's answer.
            $this->noteReadFailure($reconciliation, $response);

            return self::UNREACHABLE;
        }
        if ($response['status'] === 404) {
            $this->finish($reconciliation, 'failed', self::RECONCILIATION_NOT_FOUND);

            return 'not_found';
        }
        if ($response['status'] === 403) {
            $message = self::OUTCOME_UNREADABLE
                . $this->contentApi->describeFailure($response, $reconciliation['catalog_id']);
            if (!$this->isWithinForceWindow($reconciliation)) {
                $this->finish($reconciliation, 'failed', $message);
            } elseif ($reconciliation['status'] === 'closing'
                && (empty($reconciliation['unreadable'])
                    || $this->withoutRequestId((string)$reconciliation['message'])
                        !== $this->withoutRequestId($message))
            ) {
                $reconciliation['unreadable'] = true;
                $reconciliation['message'] = $message;
                $this->state->closing($reconciliation);
            }

            return 'forbidden';
        }
        if ($response['status'] !== 200) {
            $this->noteReadFailure($reconciliation, $response);

            return in_array($response['status'], [0, 401, 429], true) ? self::UNREACHABLE : null;
        }
        $body = $response['body'];
        $status = (string)($body['status'] ?? '');
        $reconciliation['delete_sent'] = isset($body['delete_sent_count']) ? (int)$body['delete_sent_count'] : null;
        $reconciliation['delete_rejected'] = isset($body['delete_rejected_count'])
            ? (int)$body['delete_rejected_count'] : null;
        if ($reconciliation['status'] === 'closing'
            && (!empty($reconciliation['unreadable']) || $reconciliation['message'] !== null)
        ) {
            // Readable again; a close that ended is recorded below.
            $reconciliation['unreadable'] = false;
            $reconciliation['message'] = null;
            if ($status === 'closing') {
                $this->state->closing($reconciliation);
            }
        }
        $reason = (string)($body['status_reason'] ?? '');
        if ($status === 'failed' && $reconciliation['status'] === 'closing'
            && empty($reconciliation['closed_again']) && in_array($reason, self::CLOSE_AGAIN_REASONS, true)
        ) {
            return $this->closeAgain($reconciliation, $reason);
        }
        match ($status) {
            'succeeded' => $this->finish($reconciliation, 'succeeded', null),
            'partial' => $this->finish($reconciliation, 'partial', $this->counts($reconciliation)),
            'blocked' => $reconciliation['status'] === 'blocked'
                ? null : $this->finish($reconciliation, 'blocked', $this->blockedMessage($reconciliation, $body)),
            'failed' => $this->finish(
                $reconciliation,
                'failed',
                self::FINAL_FAILURES[$reason] ?? $this->failure($reason)
            ),
            'open' => $this->finish($reconciliation, 'failed', self::CLOSE_NEVER_ARRIVED),
            default => null,
        };

        return $status;
    }

    /** What a reconciliation read blocked deleted, why, and how it can still be closed. */
    private function blockedMessage(array $reconciliation, array $body): string
    {
        return sprintf(
            'Nothing was deleted: closing it would delete %d of the %d %s carrying a version, more '
            . 'than %s %%. Check that the shop still has them; if it really removed them, ask Luigi\'s Box '
            . 'support to close reconciliation %s overriding the delete threshold. Scheduled '
            . 'reconciliations leave it for that until it expires; running one from this page, or a '
            . 'market key change in the catalog agreed with Luigi\'s Box support, replaces it.',
            (int)($body['to_delete_count'] ?? 0),
            (int)($body['versioned_object_count'] ?? 0),
            self::TYPE_NAMES[$reconciliation['object_type']],
            (string)round((float)($body['delete_threshold'] ?? 0) * 100, 1),
            $reconciliation['reconciliation_id']
        );
    }

    /**
     * Follows a failed close with one more over the same list, while the reconciliation takes it; one
     * that may have been taken is followed like one that was. Otherwise the reconciliation is recorded
     * failed. Returns what self::refresh() returns.
     */
    private function closeAgain(array $reconciliation, string $reason): string
    {
        $response = $this->requestOnceMore(
            $reconciliation['catalog_id'],
            $this->reconciliationSuffix($reconciliation) . '/close',
            ['listed_count' => $reconciliation['listed']]
        );
        $status = $response['status'];
        $details = $response['body']['exception_details'] ?? [];
        // Refused as not open while closing: an earlier attempt was taken.
        $taken = $status === 202 || $response['may_be_taken'] || ($status === 409
            && ($details['error_code'] ?? '') === self::NOT_OPEN && ($details['status'] ?? '') === 'closing');
        if (!$taken) {
            $this->finish($reconciliation, 'failed', $this->failure($reason, 'closing it again was refused: '
                . $this->failureOf($reconciliation, $response)));

            return 'failed';
        }
        $reconciliation['closed_again'] = true;
        $reconciliation['delete_sent'] = null;
        $reconciliation['delete_rejected'] = null;
        $this->state->closing($reconciliation);
        $this->log($reconciliation, 'warning', sprintf(
            'Its close stopped part-way%s; %s',
            $reason === '' ? '' : ' (' . $reason . ')',
            $status === 202
                ? 'it is closed again over the same list'
                : 'closing it again over the same list failed ('
                    . $this->failureOf($reconciliation, $response)
                    . ') but may have been taken, so it is followed until it ends'
        ), null);

        return 'closing';
    }

    /** Why a close failed, from its `status_reason`, and why it was not closed again, if that was tried. */
    private function failure(string $reason, ?string $closeAgainFailure = null): string
    {
        return 'Its close stopped part-way' . ($reason === '' ? '' : ' (' . $reason . ')')
            . ($closeAgainFailure === null ? '' : ', and ' . $closeAgainFailure)
            . '; the next reconciliation deletes what is left';
    }

    /**
     * Reconciles one catalog and type, unless its last reconciliation still reads blocked, or cannot be
     * read, and may still be closed overriding its delete threshold, or one whose close still runs
     * cannot be read and may still be; $replaceBlocked opens one anyway. Returns self::CLOSING when
     * the reconciliation got as far as closing, self::FAILED when it did not, or self::SKIP_CATALOG
     * or self::STOP_RUN.
     *
     * The objects being built are recorded while they are (ReconciliationState::building()). Those a
     * run that ended was building ($endedBuilding) are built one at a time; one that ended it when
     * built alone is not built while it waits in the queue to be sent, and is listed as one that
     * failed to build, with what it was last sent with.
     *
     * @param int[] $storeIds the catalog's store views
     * @param ?array{catalog_id: string, object_type: string, object_ids: int[]} $endedBuilding
     */
    private function reconcile(
        string $catalogId,
        array $storeIds,
        string $type,
        bool $replaceBlocked,
        ?array $endedBuilding = null
    ): string {
        $reconciliation = [
            'reconciliation_id' => null,
            'binding' => $this->config->storeCodes($storeIds),
            'catalog_id' => $catalogId,
            'object_type' => $type,
            'created_at' => $this->now(),
            'finished_at' => null,
            'status' => 'closing',
            'listed' => 0,
            'sent' => 0,
            'delete_sent' => null,
            'delete_rejected' => null,
            'message' => null,
        ];
        $blocked = $this->state->lastReconciliations()[$catalogId . '/' . $type] ?? null;
        if (!$replaceBlocked && $this->isForceable($blocked)
            && in_array($this->refresh($blocked), [null, self::UNREACHABLE, 'blocked', 'closing', 'forbidden'], true)
        ) {
            $this->log($reconciliation, 'warning', sprintf(
                'Skipped: the last reconciliation, %s, is blocked; a new one would replace it before '
                . 'Luigi\'s Box support can close it overriding the delete threshold. Running a reconciliation '
                . 'from the status page, or a market key change in the catalog agreed with Luigi\'s Box support, '
                . 'opens one anyway',
                $blocked['reconciliation_id']
            ), null);

            return self::FAILED;
        }
        $unreadable = $this->unreadableClosing($catalogId, $type);
        if (!$replaceBlocked && $unreadable !== null) {
            $this->log($reconciliation, 'warning', sprintf(
                'Skipped: the outcome of reconciliation %s cannot be read, and if it is blocked a new one '
                . 'would replace it before Luigi\'s Box support can close it overriding the delete threshold. '
                . 'Running a reconciliation from the status page, or a market key change in the catalog agreed '
                . 'with Luigi\'s Box support, opens one anyway',
                $unreadable['reconciliation_id']
            ), null);

            return self::FAILED;
        }
        $started = microtime(true);
        // Opened before the objects are read: closing keeps objects changed in the 60 minutes before
        // it was created (https://docs.luigisbox.ai/indexing/reconciliation/).
        $opened = $this->client->request('POST', $catalogId, '/reconciliations', ['object_type' => $type]);
        if ($opened['status'] !== 201) {
            $reason = $this->contentApi->describeFailure($opened, $catalogId, 'the reconciliation is not available');
            $failure = 'Opening the reconciliation failed: ' . $reason;
            $outcome = self::FAILED;
            if ($this->contentApi->stopsTheRun($opened) || $opened['status'] === 404) {
                $this->state->stopped(sprintf(
                    'opening the %s reconciliation of catalog %s failed: %s',
                    self::TYPE_NAMES[$type],
                    $catalogId,
                    $reason
                ));
                $failure .= '. The reconciliation stopped; the next one tries again';
                $outcome = self::STOP_RUN;
            } elseif ($opened['status'] === 403) {
                $failure .= '. Catalog ' . $catalogId . ' is skipped; the other catalogs are still reconciled';
                $outcome = self::SKIP_CATALOG;
            }
            $this->finish($reconciliation, 'failed', $failure, $started);

            return $outcome;
        }
        $reconciliation['reconciliation_id'] = (string)$opened['body']['reconciliation_id'];
        $ended = $endedBuilding !== null && $endedBuilding['catalog_id'] === $catalogId
            && $endedBuilding['object_type'] === $type ? $endedBuilding['object_ids'] : [];
        $skip = $this->notBuilt($reconciliation, count($ended) === 1 ? $ended : []);
        $oneAtATime = count($ended) > 1 ? $ended : [];
        // Listed page by page as the objects are built, so only their `@id`s are kept across pages.
        $listed = [];
        $pending = [];
        $building = true;
        try {
            $pages = $this->documentBuilder->fingerprints(
                $storeIds,
                $type,
                beforePage: fn (array $objectIds) => $this->state->building($catalogId, $type, $objectIds),
                skip: $skip,
                oneAtATime: $oneAtATime
            );
            foreach ($pages as $page) {
                // Built: a run that ends while the page is listed did not end building it.
                if ($this->state->lastBuilding() !== null) {
                    $this->state->built();
                }
                $building = false;
                $pending = [...$pending, ...$this->listing($catalogId, $type, $page, $listed)];
                while (count($pending) >= self::BATCH_SIZE) {
                    if (!$this->listBatch($reconciliation, array_splice($pending, 0, self::BATCH_SIZE), $started)) {
                        return self::FAILED;
                    }
                }
                $building = true;
            }
        } catch (\Throwable $e) {
            if (!$building) {
                throw $e;
            }
            // Left open, the reconciliation expires and deletes nothing, whatever batches it took.
            $failure = self::TYPE_NAMES[$type] . ' failed to build: ' . $e->getMessage();
            $this->finish($reconciliation, 'failed', $failure, $started);

            return self::FAILED;
        } finally {
            $this->state->built();
        }
        if ($pending !== [] && !$this->listBatch($reconciliation, $pending, $started)) {
            return self::FAILED;
        }

        return $this->close($reconciliation, $started) ? self::CLOSING : self::FAILED;
    }

    /**
     * The objects of the reconciliation's catalog and type that are not built: those whose build ended
     * the process when built alone, kept while they wait in the queue to be sent, and $endedAlone, which
     * just did and is recorded as a failed build.
     *
     * @param int[] $endedAlone
     * @return int[]
     */
    private function notBuilt(array $reconciliation, array $endedAlone): array
    {
        $catalogId = $reconciliation['catalog_id'];
        $type = $reconciliation['object_type'];
        $known = $this->state->endedBuilds($catalogId, $type);
        $notBuilt = array_values(array_unique([
            ...$endedAlone,
            // A handful at most: one per run that ended building alone.
            ...array_filter($known, fn (int $objectId) => $this->queue->find($catalogId, $type, $objectId) !== null),
        ]));
        if ($notBuilt !== $known) {
            $this->state->setEndedBuilds($catalogId, $type, $notBuilt);
        }
        foreach ($endedAlone as $objectId) {
            $this->log($reconciliation, 'error', sprintf(
                '%s/%d failed to build: %s; it is not built until it no longer fails to build when sent, and is '
                . 'listed as it was last sent meanwhile',
                $type,
                $objectId,
                Queue::BUILD_ENDED_THE_PROCESS
            ), null);
        }

        return $notBuilt;
    }

    /**
     * Sends one batch; when it fails, records the reconciliation failed and returns false.
     *
     * @param array<int, array{0: string, 1: string, 2: int}> $batch
     */
    private function listBatch(array &$reconciliation, array $batch, float $started): bool
    {
        $failure = $this->sendBatch($reconciliation, $batch);
        if ($failure === null) {
            return true;
        }
        // Left open, the reconciliation expires and deletes nothing.
        $this->finish($reconciliation, 'failed', 'Listing the objects failed: ' . $failure, $started);

        return false;
    }

    /**
     * What a reconciliation lists of a page of objects: each object with its `@id` and `@version`,
     * and the Magento ID of each `@id`. An object that failed to build is listed with the `@id` and
     * `@version` it was last sent with until it has been failing for self::HOLD_DAYS, so Luigi's Box
     * keeps it meanwhile; after that, or when it was never sent, it is left out. One whose failure the
     * queue has not recorded is queued, so the next send records when it started failing. An `@id`
     * already in $listed is left out, and each one listed is added there.
     *
     * @param array<string, array{id: ?string, fingerprint: ?string}> $entries
     * @param array<string, true> $listed `@id`s listed so far by the reconciliation
     * @return array<int, array{0: string, 1: string, 2: int}> [`@id`, `@version`, object ID]
     */
    private function listing(string $catalogId, string $type, array $entries, array &$listed): array
    {
        $failedIds = [];
        foreach ($entries as $key => $entry) {
            if ($entry['id'] === null) {
                $failedIds[] = (int)substr($key, strlen($type) + 1);
            }
        }
        $failingSince = $this->queue->failingSince($catalogId, $type, $failedIds);
        $unrecorded = array_values(array_diff($failedIds, array_keys($failingSince)));
        if ($unrecorded !== []) {
            $this->queue->addForCatalog($catalogId, $type, $unrecorded, Queue::REASON_RECONCILIATION);
        }
        $heldIds = array_values(array_filter(
            $failedIds,
            fn (int $objectId) => !isset($failingSince[$objectId])
                || strtotime($failingSince[$objectId] . ' UTC') > time() - self::HOLD_DAYS * 86400
        ));
        $lastSent = $this->sentObjects->versions($catalogId, $type, $heldIds);
        $listing = [];
        foreach ($entries as $key => $entry) {
            $objectId = (int)substr($key, strlen($type) + 1);
            [$id, $version] = $entry['id'] !== null
                ? [$entry['id'], $entry['fingerprint']]
                : [$lastSent[$objectId]['identity'] ?? null, $lastSent[$objectId]['fingerprint'] ?? null];
            // Each object once per reconciliation, even when two share an @id.
            if ($id === null || isset($listed[$id])) {
                continue;
            }
            $listed[$id] = true;
            $listing[] = [$id, (string)$version, $objectId];
        }

        return $listing;
    }

    /**
     * Lists one batch and queues the objects Luigi's Box asks for; returns why it failed, or null.
     *
     * @param array<int, array{0: string, 1: string, 2: int}> $batch
     */
    private function sendBatch(array &$reconciliation, array $batch): ?string
    {
        $payload = ['objects' => array_map(fn (array $item) => ['@id' => $item[0], '@version' => $item[1]], $batch)];
        $response = $this->requestOnceMore(
            $reconciliation['catalog_id'],
            $this->reconciliationSuffix($reconciliation) . '/objects',
            $payload
        );
        if ($response['status'] !== 200) {
            return $this->failureOf($reconciliation, $response);
        }
        $objectIds = array_combine(array_column($batch, 0), array_column($batch, 2));
        $send = [];
        foreach ($response['body']['objects_to_index'] ?? [] as $object) {
            if (isset($objectIds[$object['@id'] ?? ''])) {
                $send[] = $objectIds[$object['@id']];
            }
        }
        try {
            $this->queue->addForCatalogOrFail(
                $reconciliation['catalog_id'],
                $reconciliation['object_type'],
                $send,
                Queue::REASON_RECONCILIATION
            );
        } catch (\Throwable $e) {
            return 'Queuing the objects to send failed: ' . $e->getMessage();
        }
        $reconciliation['listed'] += count($batch);
        $reconciliation['sent'] += count($send);

        return null;
    }

    /**
     * Closes the reconciliation with the number of objects it listed, which works out and sends its
     * deletes in the background; returns whether the close is followed. A close refused because
     * Luigi's Box received a different number or a close of another reconciliation was running leaves
     * the reconciliation open, even when an earlier attempt may have been taken, so it finishes as
     * failed. Otherwise a close that may have been taken (an attempt got no answer or a server error,
     * or it was refused as the reconciliation takes no further close) is followed like one that was;
     * one that never arrived leaves the reconciliation open until it expires, which deletes nothing. A
     * refused close, one never sent, deletes nothing either, and the next reconciliation replaces it.
     */
    private function close(array $reconciliation, float $started): bool
    {
        $response = $this->requestOnceMore(
            $reconciliation['catalog_id'],
            $this->reconciliationSuffix($reconciliation) . '/close',
            ['listed_count' => $reconciliation['listed']]
        );
        $status = $response['status'];
        $errorCode = $response['body']['exception_details']['error_code'] ?? '';
        if ($status === 409 && $errorCode === self::LISTED_COUNT_MISMATCH) {
            $this->finish($reconciliation, 'failed', sprintf(
                'Nothing was deleted: Luigi\'s Box received %d %s, not the %d listed; the next '
                . 'reconciliation lists them again',
                (int)($response['body']['exception_details']['listed_count'] ?? 0),
                self::TYPE_NAMES[$reconciliation['object_type']],
                $reconciliation['listed']
            ), $started);

            return false;
        }
        if ($status === 409 && $errorCode === self::CLOSE_RUNNING) {
            $this->finish($reconciliation, 'failed', sprintf(
                'Nothing was deleted: an earlier reconciliation of the %s was still closing; the next '
                . 'reconciliation replaces it',
                self::TYPE_NAMES[$reconciliation['object_type']]
            ), $started);

            return false;
        }
        if ($status !== 202 && ($response['may_be_taken'] || ($status === 409 && $errorCode === self::NOT_OPEN))) {
            $this->state->closing($reconciliation);
            $this->log($reconciliation, 'warning', sprintf(
                '%d %s to send; closing failed (%s) but may have been taken, so it is followed until it ends',
                $reconciliation['sent'],
                self::TYPE_NAMES[$reconciliation['object_type']],
                $this->failureOf($reconciliation, $response)
            ), $started);

            return true;
        }
        if ($status !== 202) {
            $this->finish($reconciliation, 'failed', 'Closing the reconciliation failed: '
                . $this->failureOf($reconciliation, $response)
                . '. Nothing was deleted; the next reconciliation replaces it', $started);

            return false;
        }
        $this->state->closing($reconciliation);
        $this->log($reconciliation, 'ok', sprintf(
            '%d %s to send; deleting in the background',
            $reconciliation['sent'],
            self::TYPE_NAMES[$reconciliation['object_type']]
        ), $started);

        return true;
    }

    /**
     * Posts to a reconciliation; one Luigi's Box AI could not take for now is posted once more,
     * after the `Retry-After` it asked for when that is short; `may_be_taken` says whether any
     * attempt may have been taken.
     *
     * @return array{status: int, body: array, error: ?string, sent: bool, may_be_taken: bool}
     */
    private function requestOnceMore(string $catalogId, string $suffix, array $payload): array
    {
        $response = $this->client->request('POST', $catalogId, $suffix, $payload);
        $mayBeTaken = $this->mayBeTaken($response);
        $status = $response['status'];
        if ($status === 0 || $status === 429 || $status >= 500) {
            $wait = $this->client->waitSeconds();
            if ($wait <= self::RETRY_MAX_WAIT) {
                // phpcs:ignore Magento2.Functions.DiscouragedFunction -- waits the Retry-After asked for, RETRY_MAX_WAIT s at most
                sleep(max($wait, 1));
                $response = $this->client->request('POST', $catalogId, $suffix, $payload);
                $mayBeTaken = $mayBeTaken || $this->mayBeTaken($response);
            }
        }

        return ['may_be_taken' => $mayBeTaken] + $response;
    }

    /**
     * Whether Luigi's Box may have taken a request: one that went out and got no answer, or a server
     * error, which may come after it was taken. A request that never went out was not.
     *
     * @param array{status: int, body: array, error: ?string, sent: bool} $response
     */
    private function mayBeTaken(array $response): bool
    {
        return $response['sent'] && ($response['status'] === 0 || $response['status'] >= 500);
    }

    /** Why a request about a reconciliation failed, a 404 meaning Luigi's Box no longer knows it. */
    private function failureOf(array $reconciliation, array $response): string
    {
        return $this->contentApi->describeFailure(
            $response,
            $reconciliation['catalog_id'],
            self::RECONCILIATION_NOT_FOUND
        );
    }

    /** Keeps why a reconciliation whose close still runs could not be read, unless it says so already. */
    private function noteReadFailure(array $reconciliation, array $response): void
    {
        $message = self::READ_FAILED . $this->failureOf($reconciliation, $response);
        if ($reconciliation['status'] === 'closing'
            && $this->withoutRequestId((string)$reconciliation['message']) !== $this->withoutRequestId($message)
        ) {
            $reconciliation['message'] = $message;
            $this->state->closing($reconciliation);
        }
    }

    /** A failure without the ID content-api gave its request, which differs on every request. */
    private function withoutRequestId(string $failure): string
    {
        return (string)preg_replace('/ \(request [^()]*\)$/', '', $failure);
    }

    /** Whether a reconciliation ended blocked and can still be closed past its threshold. */
    private function isForceable(?array $reconciliation): bool
    {
        return $reconciliation !== null && $reconciliation['status'] === 'blocked'
            && $this->isWithinForceWindow($reconciliation);
    }

    /** Whether a reconciliation, were it blocked, could still be closed past its threshold. */
    private function isWithinForceWindow(array $reconciliation): bool
    {
        return strtotime($reconciliation['created_at']) > time() - self::BLOCKED_HOURS * 3600;
    }

    /** The catalog and type's reconciliation whose close still runs and whose outcome cannot be read, if any. */
    private function unreadableClosing(string $catalogId, string $type): ?array
    {
        foreach ($this->state->closingReconciliations() as $closing) {
            if ($closing['catalog_id'] === $catalogId && $closing['object_type'] === $type
                && !empty($closing['unreadable']) && $this->isWithinForceWindow($closing)
            ) {
                return $closing;
            }
        }

        return null;
    }

    private function finish(array $reconciliation, string $status, ?string $message, ?float $started = null): void
    {
        $reconciliation['status'] = $status;
        $reconciliation['message'] = $message;
        $reconciliation['finished_at'] = $this->now();
        $this->state->finishedReconciliation($reconciliation);
        $this->log(
            $reconciliation,
            match ($status) {
                'succeeded' => 'ok',
                'blocked', 'partial' => 'warning',
                default => 'error',
            },
            $message ?? $this->counts($reconciliation),
            $started
        );
    }

    /** What a finished reconciliation sent, leaving out the delete counts Luigi's Box did not report. */
    private function counts(array $reconciliation): string
    {
        $counts = sprintf('%d %s to send', $reconciliation['sent'], self::TYPE_NAMES[$reconciliation['object_type']]);
        if ($reconciliation['delete_sent'] !== null) {
            $counts .= sprintf(', %d deletes sent', $reconciliation['delete_sent']);
            if ($reconciliation['delete_rejected'] !== null) {
                $counts .= sprintf(', %d of them rejected by the catalog', $reconciliation['delete_rejected']);
            }
        }

        return $counts;
    }

    private function log(array $reconciliation, string $status, string $message, ?float $started): void
    {
        $this->runLog->add(RunLog::KIND_RECONCILIATION, $reconciliation['binding'], [
            'seconds' => $started === null ? 0 : microtime(true) - $started,
            'items' => $reconciliation['listed'],
            'sent' => $reconciliation['sent'],
            'deleted' => $reconciliation['delete_sent'],
            'rejected' => $reconciliation['delete_rejected'],
            'status' => $status,
            'message' => $message,
        ]);
    }

    /** The reconciliation's path under its catalog's. */
    private function reconciliationSuffix(array $reconciliation): string
    {
        return '/reconciliations/' . rawurlencode($reconciliation['reconciliation_id']);
    }

    private function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
