<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Controller;

use LuigisboxAi\Integration\Model\RunLog;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Json;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * An error in the shape every Luigi's Box API answers one with: `reason`, what is wrong in a
 * sentence; `exception_details`, machine-readable context, `{}` when there is none; and
 * `request_id`, the request's ID, also sent as the `X-Request-ID` header. The ID is the one the
 * request brought in its own `X-Request-ID`, when that is up to 128 letters, digits, `.`, `_` or
 * `-`, or a new one otherwise. A request that fails unexpectedly is recorded in the run log
 * (kind `storefront`) as an error of its store view, at most once every RECORD_SECONDS per action
 * and store view.
 */
class ErrorResponse
{
    /** Seconds after which a request that failed unexpectedly may be tried again. */
    private const RETRY_SECONDS = 60;
    /** Keeps that an unexpected failure of the action and store view was recorded within RECORD_SECONDS. */
    private const RECORDED_PREFIX = 'luigisbox_ai_storefront_failure_recorded_';
    /** Seconds after an unexpected failure is recorded before another of the action and store view is. */
    private const RECORD_SECONDS = 600;

    private ?string $requestId = null;

    public function __construct(
        private readonly HttpRequest $request,
        private readonly LoggerInterface $logger,
        private readonly StoreManagerInterface $storeManager,
        private readonly RunLog $runLog,
        private readonly CacheInterface $cache,
    ) {
    }

    /** The request's ID: its own `X-Request-ID` when that is a safe one, a new one otherwise. */
    public function requestId(): string
    {
        if ($this->requestId === null) {
            $sent = trim((string)$this->request->getHeader('X-Request-ID'));
            $this->requestId = preg_match('/^[A-Za-z0-9._-]{1,128}$/', $sent)
                ? $sent
                : bin2hex(random_bytes(16));
        }

        return $this->requestId;
    }

    /**
     * Sets the status, the request ID and the error body on the result.
     *
     * @param array<string, mixed> $details
     */
    public function set(Json $result, int $status, string $reason, array $details = []): Json
    {
        $requestId = $this->requestId();

        return $result->setHeader('X-Request-ID', $requestId, true)
            ->setHttpResponseCode($status)
            ->setData([
                'reason' => $reason,
                'exception_details' => (object)$details,
                'request_id' => $requestId,
            ]);
    }

    /**
     * Logs and records what failed unexpectedly, with the request ID, and sets a `503` to try again
     * after RETRY_SECONDS on the result.
     */
    public function unavailable(Json $result, \Throwable $e): Json
    {
        // The action, not the path: any number of paths (`/lbx/token/index/a/1`, …) reach one action.
        $action = strtolower((string)$this->request->getFullActionName());
        $failure = $action . ' failed (request ' . $this->requestId() . '): ' . get_class($e) . ': ' . $e->getMessage();
        $this->logger->error("Luigi's Box AI: " . $failure, ['exception' => $e]);
        $this->record($action, $failure);
        $result->setHeader('Retry-After', (string)self::RETRY_SECONDS, true);

        return $this->set($result, 503, 'The request could not be answered now; try again later');
    }

    /**
     * Records the failure as an error run of the store view, unless one of the action and store view
     * was recorded within RECORD_SECONDS. A failure that cannot be recorded is only logged.
     */
    private function record(string $action, string $failure): void
    {
        try {
            $storeCode = (string)$this->storeManager->getStore()->getCode();
            $key = self::RECORDED_PREFIX . sha1($action . '|' . $storeCode);
            if ($this->cache->load($key)) {
                return;
            }
            $this->runLog->add(RunLog::KIND_STOREFRONT, $storeCode, ['status' => 'error', 'message' => $failure]);
            $this->cache->save('1', $key, [], self::RECORD_SECONDS);
        } catch (\Throwable $e) {
            $this->logger->warning("Luigi's Box AI: a storefront failure could not be recorded: " . $e->getMessage());
        }
    }
}
