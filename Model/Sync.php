<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Framework\App\CacheInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends queued objects to their catalog through content-api: upserts with
 * `@version` set to the document's fingerprint, and deletes by the `@id` last sent, also of an
 * object whose `@id` an accepted upsert changed.
 */
class Sync
{
    /** Categories and brands first, so products rarely reference one the catalog does not have yet. */
    public const TYPES = [Queue::TYPE_CATEGORY, Queue::TYPE_BRAND, Queue::TYPE_PRODUCT, Queue::TYPE_ARTICLE];

    private const BATCH = 500;
    /**
     * Objects times customer groups built at once when products carry group prices: building costs
     * about the same per object and group, so at 100 groups 20 objects are built between two checks
     * of the time budget.
     */
    private const BUILD_GROUP_UNITS = 2000;
    /** Seconds a catalog that refuses the client or is not found is skipped before it is tried again. */
    private const REFUSED_CATALOG_SECONDS = 300;
    private const REFUSED_CATALOG_KEY = 'luigisbox_ai_refused_catalog_';
    /** Largest request body, safely under content-api's 1 MB per object, so a batch of long documents is split. */
    private const MAX_REQUEST_BYTES = 900_000;
    /** Seconds one send run may take, so it never overlaps the next minute's run. */
    private const TIME_BUDGET = 50;
    /** A rejection that is not about the object: sending it again later may succeed. */
    private const INTERNAL_ERROR = 'internal_error';
    /** The catalog failed; the other catalogs are still sent. */
    private const STOP_CATALOG = 'catalog';
    /** No request can succeed until later; the run stops. */
    private const STOP_RUN = 'run';
    /** Ends the message of a failure that stopped the run. */
    private const RUN_STOPPED = '. The run stopped; the next one tries again';
    /** Joins the lines of a run's message. */
    public const MESSAGE_SEPARATOR = ' | ';
    /**
     * Failed statuses that concern the credentials, the catalog or the request rate, not the
     * objects sent: a part refused with one is not held.
     */
    private const STATUSES_NOT_ABOUT_THE_BATCH = [401, 403, 404, 429];
    /** Failed statuses of a gateway or an unavailable API: the part is treated as one that got no answer. */
    private const STATUSES_OF_NO_ANSWER = [502, 503, 504];

    public function __construct(
        private readonly Queue $queue,
        private readonly DocumentBuilder $documentBuilder,
        private readonly Client $client,
        private readonly Config $config,
        private readonly RunLog $runLog,
        private readonly SentObjects $sentObjects,
        private readonly LoggerInterface $logger,
        private readonly ContentApi $contentApi,
        private readonly CacheInterface $cache,
        private readonly PriceGroups $priceGroups,
    ) {
    }

    /**
     * Sends queued objects in batches per catalog and type until the queue is empty or the time
     * budget is spent. Objects Luigi's Box rejects are recorded with the reason; objects it refuses
     * as malformed or fails internally are held and tried again later. A catalog that cannot be
     * synced from its store views (Config::catalogProblem()) is skipped for this run, and one that
     * refuses the client or is not found for REFUSED_CATALOG_SECONDS; refused credentials, no token,
     * an unreachable or unavailable API stop the run. Rows are never dropped then: a batch that got
     * no answer, or that of a gateway or an unavailable API (502, 503, 504), stays due, and is held
     * on its second attempt in a row. While Luigi's Box asked to wait, nothing is built or sent.
     */
    public function sendChanges(): void
    {
        if (!$this->config->isConnected()) {
            return;
        }
        $this->queue->purgeUnsyncedCatalogs();
        $this->runLog->prune();
        if ($this->client->waitSeconds() > 0) {
            return;
        }
        $started = microtime(true);
        $skipped = [];
        foreach ($this->config->catalogs() as $catalogId => $storeIds) {
            // An array key: a numeric ID would come back as an int.
            $catalogId = (string)$catalogId;
            if ($this->cache->load($this->refusedCatalogKey($catalogId))) {
                $skipped[$catalogId] = true;
                continue;
            }
            $problem = $this->config->catalogProblem($catalogId, $storeIds);
            if ($problem !== null) {
                $skipped[$catalogId] = true;
                $this->logOnce(
                    $this->config->storeCodes($storeIds),
                    $problem . '. The catalog is not synced until that changes'
                );
            }
        }
        do {
            $sentAny = false;
            foreach ($this->config->catalogs() as $catalogId => $storeIds) {
                $catalogId = (string)$catalogId;
                if (isset($skipped[$catalogId])) {
                    continue;
                }
                foreach (self::TYPES as $type) {
                    if (microtime(true) - $started > self::TIME_BUDGET) {
                        return;
                    }
                    $rows = $this->queue->take($catalogId, $type, self::BATCH);
                    if ($rows === []) {
                        continue;
                    }
                    $stop = $this->sendBatch($catalogId, $storeIds, $type, $rows, $started);
                    if ($stop === self::STOP_RUN) {
                        return;
                    }
                    if ($stop === self::STOP_CATALOG) {
                        $skipped[$catalogId] = true;
                        continue 2;
                    }
                    $sentAny = true;
                }
            }
        } while ($sentAny);
    }

    /** A refused catalog is tried again at once when any connection setting changes. */
    private function refusedCatalogKey(string $catalogId): string
    {
        return self::REFUSED_CATALOG_KEY . sha1(implode('|', [
            $catalogId,
            $this->config->apiUrl(),
            $this->config->authUrl(),
            $this->config->clientId(),
            $this->config->clientSecret(),
        ]));
    }

    /** Logs an error, unless it is already the last run of the store views. */
    private function logOnce(string $storeCodes, string $message): void
    {
        $last = $this->runLog->latest(1, ['kind' => RunLog::KIND_CHANGES, 'store_code' => $storeCodes])[0] ?? null;
        if (($last['message'] ?? null) !== $message) {
            $this->runLog->add(RunLog::KIND_CHANGES, $storeCodes, ['status' => 'error', 'message' => $message]);
        }
    }

    /**
     * Builds one batch and sends its upserts and deletes; returns self::STOP_CATALOG or
     * self::STOP_RUN when sending must stop, or null. Products carrying customer group prices are built
     * in chunks, and once the run started at $runStarted spends its time budget, only what was built
     * is sent: the other rows stay due. Rows a build that ended the process left marked are each built
     * alone and sent together, and one that ended it alone is held (afterEndedBuilds()); once due again,
     * it is built alone, before the others.
     *
     * @param int[] $storeIds the catalog's store views
     * @param array<int, array{queue_id: int, object_id: int, revision: int, attempts: int, build_batch?: int}> $rows
     */
    private function sendBatch(
        string $catalogId,
        array $storeIds,
        string $type,
        array $rows,
        float $runStarted
    ): ?string {
        $started = microtime(true);
        [$rows, $ended] = $this->afterEndedBuilds($rows);
        $built = [];
        $builtRows = $ended;
        foreach ($ended as $row) {
            $built[$type . '/' . $row['object_id']] = ['error' => Queue::BUILD_ENDED_THE_PROCESS];
        }
        $alone = fn (array $row) => (int)($row['built_alone'] ?? 0) === 1 || (int)($row['build_batch'] ?? 0) > 1;
        $chunks = [
            ...array_chunk(array_filter($rows, $alone), 1),
            ...array_chunk(array_filter($rows, fn (array $row) => !$alone($row)), $this->buildChunk($type)),
        ];
        foreach ($chunks as $chunk) {
            if ($builtRows !== [] && microtime(true) - $runStarted > self::TIME_BUDGET) {
                break;
            }
            $this->queue->startBuilding($chunk);
            try {
                $built += $this->documentBuilder->build($storeIds, $type, array_column($chunk, 'object_id'));
            } catch (\Throwable $e) {
                // Every object of the chunk is held, as one that failed to build.
                $built += array_fill_keys(
                    array_map(fn (array $row) => $type . '/' . $row['object_id'], $chunk),
                    ['error' => get_class($e) . ': ' . $e->getMessage()]
                );
            } finally {
                $this->endBuilding($chunk);
            }
            $builtRows = [...$builtRows, ...$chunk];
        }
        $rows = $builtRows;
        $identities = $this->sentObjects->identities($catalogId, $type, array_column($rows, 'object_id'));
        ['upserts' => $upserts, 'deletes' => $deletes, 'failed' => $failed, 'errors' => $errors,
            'unknown' => $unknown] = $this->classify($type, $rows, $built, $identities);
        // Read before the upserts are recorded, which replaces the `@id`s they were last sent with.
        $formers = $this->formerAcceptedIdentities($catalogId, $type, $upserts, $identities);
        $outcome = ['sent' => 0, 'deleted' => 0, 'rejected' => [], 'held' => [], 'accepted' => []];
        $failure = null;
        foreach (['POST', 'DELETE'] as $method) {
            // Deletes after the upserts, so only those Luigi's Box accepted take an `@id` over.
            $items = $method === 'POST' ? $upserts : [
                ...$this->withoutIdentitiesTakenOver($catalogId, $type, $deletes, $outcome),
                ...$this->formerIdentities($catalogId, $type, $upserts, $formers, $outcome),
            ];
            foreach ($this->partsBySize($items) as $part) {
                $failure = $this->sendPart($catalogId, $method, $part, $outcome);
                if ($failure !== null) {
                    break 2;
                }
            }
        }
        $stop = null;
        if ($failure !== null) {
            [$stop, $failure['message']] = $this->stop($catalogId, $failure);
        }
        // A document that failed to build is kept with its error and tried again later.
        $this->queue->retryLater($failed, $errors, Queue::FAILURE_BUILD);
        if ($unknown !== []) {
            $this->queue->done($unknown);
            $this->logger->info("Luigi's Box AI: " . count($unknown) . " deleted $type objects are not in "
                . "catalog $catalogId; nothing to delete");
        }
        $this->runLog->add(RunLog::KIND_CHANGES, $this->config->storeCodes($storeIds), [
            'seconds' => microtime(true) - $started,
            'items' => count($rows),
            'sent' => $outcome['sent'],
            'deleted' => $outcome['deleted'],
            'rejected' => count($outcome['rejected']),
            'status' => $stop !== null ? 'error'
                : ($errors === [] && $outcome['rejected'] === [] && $outcome['held'] === [] ? 'ok' : 'warning'),
            'message' => $this->summary($type, $failure['message'] ?? null, $errors, $outcome) ?: null,
            'stopped' => $stop === self::STOP_RUN,
        ]);

        return $stop;
    }

    /**
     * The rows to build now, and those to hold, after a build that ended the process left rows
     * marked (Queue::startBuilding()). A row it was building alone is held, as the object that
     * ended it; the rows it was building together are built now, each alone, to tell which of them
     * ended it, and the rows no build left marked wait for later batches. Without rows built
     * together, the rows no build left marked are built as they are.
     *
     * @param array<int, array{queue_id: int, object_id: int, revision: int, attempts: int, build_batch?: int}> $rows
     * @return array{0: array<int, array>, 1: array<int, array>} the rows to build, the rows to hold
     */
    private function afterEndedBuilds(array $rows): array
    {
        $batch = fn (array $row) => (int)($row['build_batch'] ?? 0);
        $ended = array_values(array_filter($rows, fn (array $row) => $batch($row) === 1));
        $together = array_values(array_filter($rows, fn (array $row) => $batch($row) > 1));
        if ($together !== []) {
            return [$together, $ended];
        }

        return [array_values(array_filter($rows, fn (array $row) => $batch($row) === 0)), $ended];
    }

    /**
     * Sorts built rows into upserts, deletes, rows that failed to build (with their errors) and
     * deletes of objects the catalog cannot hold, as they were never sent or already deleted.
     *
     * @param array<int, array{queue_id: int, object_id: int, revision: int, attempts: int}> $rows
     * @param array<string, ?array> $built object key => what DocumentBuilder::build() made of it
     * @param array<int, string> $identities object ID => the `@id` it was last sent with
     * @return array{upserts: array, deletes: array, failed: array, errors: array<int, string>, unknown: array}
     */
    private function classify(string $type, array $rows, array $built, array $identities): array
    {
        $sorted = ['upserts' => [], 'deletes' => [], 'failed' => [], 'errors' => [], 'unknown' => []];
        foreach ($rows as $row) {
            $key = $type . '/' . $row['object_id'];
            $entry = $built[$key] ?? null;
            if (isset($entry['error'])) {
                $sorted['failed'][] = $row;
                $sorted['errors'][$row['object_id']] = $entry['error'];
            } elseif ($entry !== null) {
                $object = $entry['document'] + ['@version' => $entry['fingerprint']];
                // Two levels less than JSON's default 512: the request wraps it in {"objects": [...]}.
                $json = json_encode($object, Client::JSON_FLAGS, 510);
                if ($json === false) {
                    $sorted['failed'][] = $row;
                    $sorted['errors'][$row['object_id']] = 'It cannot be sent as JSON: ' . json_last_error_msg();
                    continue;
                }
                $bytes = strlen($json) + 1;
                $sorted['upserts'][] = ['row' => $row, 'key' => $key, 'object' => $object, 'bytes' => $bytes];
            } else {
                $identity = $identities[$row['object_id']] ?? null;
                if ($identity === null) {
                    $sorted['unknown'][] = $row;
                    continue;
                }
                $sorted['deletes'][] = $this->deleteOf($row, $key, $identity, $type);
            }
        }

        return $sorted;
    }

    /**
     * @return array{row: array, key: string, object: array, bytes: int}
     */
    private function deleteOf(array $row, string $key, string $identity, string $type): array
    {
        $object = ['@id' => $identity, '@type' => $type];

        return [
            'row' => $row,
            'key' => $key,
            'object' => $object,
            'bytes' => strlen((string)json_encode($object, Client::JSON_FLAGS)) + 1,
        ];
    }

    /**
     * What a failure that stopped a batch stops, the run or only its catalog, and its message saying
     * so. A catalog that refused the client or was not found is skipped for REFUSED_CATALOG_SECONDS.
     *
     * @param array{message: string, stops_run: bool, status: int} $failure
     * @return array{0: string, 1: string} self::STOP_RUN or self::STOP_CATALOG, and the message
     */
    private function stop(string $catalogId, array $failure): array
    {
        $stop = $failure['stops_run'] ? self::STOP_RUN : self::STOP_CATALOG;
        $refusedCatalog = in_array($failure['status'], [403, 404], true);
        if ($stop === self::STOP_CATALOG && $refusedCatalog) {
            $this->cache->save('1', $this->refusedCatalogKey($catalogId), [], self::REFUSED_CATALOG_SECONDS);
        }

        return [$stop, $failure['message'] . match (true) {
            $stop === self::STOP_RUN => self::RUN_STOPPED,
            $refusedCatalog => '. Catalog ' . $catalogId . ' is skipped for '
                . intdiv(self::REFUSED_CATALOG_SECONDS, 60) . ' minutes',
            default => '. Catalog ' . $catalogId . ' is skipped until the next run',
        }];
    }

    /**
     * The `@id` Luigi's Box last accepted for each upserted object whose `@id` is now another (a URL
     * key or a SKU changed). None for categories: products naming a category by its former `@id`
     * may not be sent again yet, so a reconciliation removes it.
     *
     * @param array<int, array{row: array, key: string, object: array}> $upserts
     * @param array<int, string> $identities object ID => the `@id` it was last sent with
     * @return array<int, string> object ID => its former `@id`
     */
    private function formerAcceptedIdentities(string $catalogId, string $type, array $upserts, array $identities): array
    {
        if ($type === Queue::TYPE_CATEGORY) {
            return [];
        }
        $changed = [];
        foreach ($upserts as $item) {
            $objectId = $item['row']['object_id'];
            if (isset($identities[$objectId]) && $identities[$objectId] !== $item['object']['@id']) {
                $changed[] = $objectId;
            }
        }
        if ($changed === []) {
            return [];
        }
        $formers = $this->sentObjects->identities($catalogId, $type, $changed, true);
        foreach ($upserts as $item) {
            $objectId = $item['row']['object_id'];
            if (($formers[$objectId] ?? null) === $item['object']['@id']) {
                unset($formers[$objectId]);
            }
        }

        return $formers;
    }

    /**
     * Deletes of the former `@id`s of upserts Luigi's Box accepted: the catalog would otherwise hold
     * the object under both until a reconciliation. An `@id` another object was last sent with, even
     * rejected, is not deleted, and each `@id` is deleted once. They are marked `former`: the
     * object's row and record are its upsert's.
     *
     * @param array<int, array{row: array, key: string, object: array}> $upserts
     * @param array<int, string> $formers object ID => its former `@id` (formerAcceptedIdentities())
     * @return array<int, array{row: array, key: string, object: array, bytes: int, former: true}>
     */
    private function formerIdentities(
        string $catalogId,
        string $type,
        array $upserts,
        array $formers,
        array $outcome
    ): array {
        $deletes = [];
        foreach ($upserts as $item) {
            $former = $formers[$item['row']['object_id']] ?? null;
            if ($former !== null && isset($outcome['accepted'][$item['key']])) {
                $deletes[$former] = ['former' => true] + $this->deleteOf($item['row'], $item['key'], $former, $type);
            }
        }
        if ($deletes === []) {
            return [];
        }
        $deletes = array_values($deletes);
        $taken = $this->sentObjects->heldByOthers(
            $catalogId,
            $type,
            array_map(fn (array $item) => $item['object']['@id'], $deletes),
            [],
            true
        );

        return array_values(array_filter(
            $deletes,
            fn (array $item) => !in_array($item['object']['@id'], $taken, true)
        ));
    }

    /** Ends the build mark of rows; a failure to is logged, as the rows were built all the same. */
    private function endBuilding(array $rows): void
    {
        try {
            $this->queue->endBuilding($rows);
        } catch (\Throwable $e) {
            $this->logger->warning(
                "Luigi's Box AI: could not unmark rows built; the next run builds them one at a time: "
                    . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }

    /**
     * The deletes whose `@id` no other object holds now. content-api deletes by `@id` alone, so a
     * delete of an `@id` another object was last sent with and accepted would delete that object:
     * such a delete is not sent, and the object it concerns is recorded and counted as deleted.
     *
     * @param array<int, array{row: array, key: string, object: array}> $deletes
     * @return array<int, array{row: array, key: string, object: array}>
     */
    private function withoutIdentitiesTakenOver(
        string $catalogId,
        string $type,
        array $deletes,
        array &$outcome
    ): array {
        if ($deletes === []) {
            return [];
        }
        $taken = array_fill_keys($this->sentObjects->heldByOthers(
            $catalogId,
            $type,
            array_map(fn (array $item) => $item['object']['@id'], $deletes),
            array_map(fn (array $item) => $item['row']['object_id'], $deletes)
        ), true);
        $kept = [];
        $dropped = [];
        $recorded = [];
        foreach ($deletes as $item) {
            if (!isset($taken[$item['object']['@id']])) {
                $kept[] = $item;
                continue;
            }
            $dropped[] = $item['row'];
            $recorded[$item['key']] = [
                'identity' => $item['object']['@id'],
                'fingerprint' => null,
                'status' => SentObjects::STATUS_DELETED,
                'message' => null,
            ];
        }
        if ($dropped !== []) {
            $this->sentObjects->record($catalogId, $recorded);
            $this->queue->done($dropped);
            $outcome['deleted'] += count($dropped);
        }

        return $kept;
    }

    /**
     * Sends one part of a batch and records what Luigi's Box took; returns why sending must stop,
     * and whether for the whole run or only this catalog, or null. A part Luigi's Box answered with
     * a failure that may concern its objects is held, to be tried again later; one that never
     * went out (no token, a wait it asked for) is not. A part that went out and got no answer, or
     * the answer of a gateway or an unavailable API (502, 503, 504), is held on its second attempt
     * in a row: a short outage holds nothing, and a part that never gets an answer stops two runs,
     * not every run.
     *
     * @param array<int, array{row: array, key: string, object: array}> $part
     * @return array{message: string, stops_run: bool, status: int}|null
     */
    private function sendPart(string $catalogId, string $method, array $part, array &$outcome): ?array
    {
        $objects = array_column($part, 'object');
        $response = $this->client->request($method, $catalogId, '/index/', ['objects' => $objects]);
        $status = $response['status'];
        if ($response['error'] !== null) {
            $failure = $this->contentApi->describeFailure($response, $catalogId);
            if ($status === 0 && $response['sent']) {
                $this->noAnswer($part, $failure);
            }

            $stopsRun = $this->contentApi->stopsTheRun($response);

            return ['message' => $failure, 'stops_run' => $stopsRun, 'status' => $status];
        }
        // 207 lists the objects that were not accepted; 422 does when none was.
        $rejected = match (true) {
            $status === 202, $status === 207 => $response['body']['rejected_objects'] ?? [],
            $status === 422 => $response['body']['exception_details']['rejected_objects'] ?? null,
            default => null,
        };
        if ($rejected !== null) {
            $rejections = [];
            foreach ($rejected as $rejection) {
                $rejections[(int)$rejection['index']] = $rejection;
            }
            $request = $this->contentApi->requestSuffix($response);
            $this->recordPart($catalogId, $method, $part, $rejections, $outcome, $request);

            return null;
        }
        $failure = $this->contentApi->describeFailure($response, $catalogId);
        if ($status === 422) {
            // Malformed, which a new version of the extension has to fix: held, not dropped. When
            // the problems name the objects, only those are held and the others are sent again.
            $problems = $this->problemsByPosition($response, $part);
            if ($problems === []) {
                $this->holdPart($part, $failure);
                $outcome['held'][] = $failure;

                return null;
            }
            $errors = [];
            foreach ($problems as $position => $objectProblems) {
                if ($part[$position]['former'] ?? false) {
                    // Its row and record are its upsert's; a reconciliation removes the `@id`.
                    continue;
                }
                $body = ['exception_details' => ['validation_errors' => $objectProblems]] + $response['body'];
                $error = $this->contentApi->describeFailure(['body' => $body] + $response, $catalogId);
                $errors[$part[$position]['row']['object_id']] = $error;
                $outcome['held'][] = $part[$position]['key'] . ': ' . $error;
            }
            $this->queue->retryLater(
                $this->rowsOf(array_intersect_key($part, $problems)),
                $errors,
                Queue::FAILURE_REFUSED
            );
            $rest = array_values(array_diff_key($part, $problems));

            return $rest === [] ? null : $this->sendPart($catalogId, $method, $rest, $outcome);
        }

        if (in_array($status, self::STATUSES_OF_NO_ANSWER, true)) {
            $this->noAnswer($part, $failure);
        } elseif (!in_array($status, self::STATUSES_NOT_ABOUT_THE_BATCH, true)) {
            // Refused, failed or answered unexpectedly (a 200 or a redirect from something other than
            // content-api) in a way that may concern this batch: held, so the next run starts
            // with the next one rather than being stopped by this one again.
            $this->holdPart($part, $failure);
        }

        return ['message' => $failure, 'stops_run' => $this->contentApi->stopsTheRun($response), 'status' => $status];
    }

    /**
     * Records that a part got no answer, or that of a gateway or an unavailable API: held when any
     * of its objects already failed an attempt, otherwise left due for the next run.
     *
     * @param array<int, array{row: array, key: string, object: array}> $part
     */
    private function noAnswer(array $part, string $failure): void
    {
        $rows = $this->rowsOf($part);
        if ($rows === []) {
            return;
        }
        if (max(array_column($rows, 'attempts')) > 0) {
            $this->holdPart($part, $failure);
        } else {
            $this->queue->retryNow(
                $rows,
                array_fill_keys(array_column($rows, 'object_id'), $failure),
                Queue::FAILURE_REFUSED
            );
        }
    }

    /**
     * Holds the rows of a part as refused, each with the same failure, to be tried again later.
     *
     * @param array<int, array{row: array, key: string, object: array}> $part
     */
    private function holdPart(array $part, string $failure): void
    {
        $rows = $this->rowsOf($part);
        $this->queue->retryLater(
            $rows,
            array_fill_keys(array_column($rows, 'object_id'), $failure),
            Queue::FAILURE_REFUSED
        );
    }

    /**
     * The queue rows of a part's items, but for deletes of a former `@id`, whose rows are their upserts'.
     *
     * @param array<int, array{row: array, former?: bool}> $part
     * @return array<int, array{queue_id: int, object_id: int, revision: int, attempts: int}>
     */
    private function rowsOf(array $part): array
    {
        return array_values(array_column(
            array_filter($part, fn (array $item) => !($item['former'] ?? false)),
            'row'
        ));
    }

    /**
     * The validation problems of a refused part by the position of the object they concern, or
     * none when any problem concerns no object of the part.
     *
     * @param array<int, array{row: array, key: string, object: array}> $part
     * @return array<int, array<int, array>> position in the part => its problems
     */
    private function problemsByPosition(array $response, array $part): array
    {
        $problems = [];
        foreach ((array)($response['body']['exception_details']['validation_errors'] ?? []) as $problem) {
            $loc = (array)($problem['loc'] ?? []);
            $position = $loc[2] ?? null;
            if (($loc[0] ?? null) !== 'body' || ($loc[1] ?? null) !== 'objects' || !is_int($position)
                || !isset($part[$position])) {
                return [];
            }
            $problems[$position][] = $problem;
        }

        return $problems;
    }

    /**
     * Records how Luigi's Box took each object of a part: the objects it accepted or rejected are
     * recorded, then their rows done; those it failed internally are held. A delete of a former
     * `@id` records nothing, as its object's upsert did. Rejections and failures name the request
     * when the answer has an ID.
     *
     * @param array<int, array{row: array, key: string, object: array, former?: bool}> $part
     * @param array<int, array{code: string, message: string}> $rejections position in the part => rejection
     * @param string $request " (request <ID>)" naming the request the answer came from, or ''
     */
    private function recordPart(
        string $catalogId,
        string $method,
        array $part,
        array $rejections,
        array &$outcome,
        string $request
    ): void {
        $done = [];
        $retry = [];
        $retryErrors = [];
        $sent = [];
        $brandIds = [];
        foreach ($part as $position => $item) {
            if ($item['former'] ?? false) {
                continue;
            }
            $object = $item['object'];
            $rejection = $rejections[$position] ?? null;
            $message = $rejection !== null ? $rejection['code'] . ': ' . $rejection['message'] . $request : null;
            if (($rejection['code'] ?? '') === self::INTERNAL_ERROR) {
                $retry[] = $item['row'];
                $retryErrors[$item['row']['object_id']] = $message;
                $outcome['held'][] = $item['key'] . ': ' . $message;
                continue;
            }
            $done[] = $item['row'];
            $sent[$item['key']] = [
                'identity' => $object['@id'],
                'fingerprint' => $object['@version'] ?? null,
                'status' => $rejection !== null ? SentObjects::STATUS_REJECTED
                    : ($method === 'DELETE' ? SentObjects::STATUS_DELETED : SentObjects::STATUS_SENT),
                'message' => $message,
            ];
            if ($rejection !== null) {
                $outcome['rejected'][] = $item['key'] . ': ' . $message;
            } elseif ($method === 'DELETE') {
                $outcome['deleted']++;
            } else {
                $outcome['sent']++;
                $outcome['accepted'][$item['key']] = true;
                if (isset($object['@brand'])) {
                    $brandIds[] = (int)substr($object['@brand'], strlen('brand/'));
                }
            }
        }
        if ($sent !== []) {
            $this->sentObjects->record($catalogId, $sent);
        }
        $this->queue->retryLater($retry, $retryErrors, Queue::FAILURE_REFUSED);
        $this->queue->done($done);
        // Every brand a product names is queued too, as the catalog may not have it yet.
        $this->queue->addForCatalog($catalogId, Queue::TYPE_BRAND, $brandIds, Queue::REASON_PRODUCT_BRAND);
    }

    /**
     * The items in consecutive parts whose request stays under MAX_REQUEST_BYTES; a single
     * object over it is a part of its own, which content-api rejects as too large.
     *
     * @param array<int, array{object: array, bytes: int}> $items bytes: of the object as JSON, and a comma
     * @return array<int, array<int, array{object: array, bytes: int}>>
     */
    private function partsBySize(array $items): array
    {
        $parts = [];
        $part = [];
        $bytes = 0;
        foreach ($items as $item) {
            $size = $item['bytes'];
            if ($part !== [] && $bytes + $size > self::MAX_REQUEST_BYTES) {
                $parts[] = $part;
                $part = [];
                $bytes = 0;
            }
            $part[] = $item;
            $bytes += $size;
        }
        if ($part !== []) {
            $parts[] = $part;
        }

        return $parts;
    }

    /** How many objects are built at once: the whole batch, unless they are products carrying group prices. */
    private function buildChunk(string $type): int
    {
        if ($type !== Queue::TYPE_PRODUCT || !$this->config->isGroupPricesEnabled()) {
            return self::BATCH;
        }

        return max(1, min(self::BATCH, intdiv(self::BUILD_GROUP_UNITS, max(1, count($this->priceGroups->ids())))));
    }

    /**
     * @param array<int, string> $errors object ID => why it failed to build
     */
    private function summary(string $type, ?string $stop, array $errors, array $outcome): string
    {
        $lines = [];
        if ($stop !== null) {
            $lines[] = $stop;
        }
        if ($errors !== []) {
            $first = array_slice($errors, 0, 3, true);
            $lines[] = count($errors) . ' failed to build, held with their errors: ' . implode('; ', array_map(
                fn (int $objectId, string $error) => $type . '/' . $objectId . ': ' . $error,
                array_keys($first),
                $first
            ));
        }
        if ($outcome['rejected'] !== []) {
            $lines[] = count($outcome['rejected']) . ' rejected: '
                . implode('; ', array_slice($outcome['rejected'], 0, 3));
        }
        if ($outcome['held'] !== []) {
            $more = count($outcome['held']) - 3;
            $lines[] = 'Held, tried again later: ' . implode('; ', array_slice($outcome['held'], 0, 3))
                . ($more > 0 ? " and $more more" : '');
        }

        return implode(self::MESSAGE_SEPARATOR, $lines);
    }
}
