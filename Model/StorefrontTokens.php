<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Browser tokens that read a catalog with the prices of one customer group (its key in
 * `b2b:price_lists_<market key>`) and of no other, one per catalog and group. Minted by Luigi's Box
 * for the shop's client, pre-authorized for the catalog and narrowed to discovery's read permissions
 * (SCOPE), and kept until shortly before they expire, so a group's visitors share one and
 * Luigi's Box is asked once per group and token lifetime. One mint per catalog and group runs at a
 * time; meanwhile the kept token is handed out while it can still be used. A failed mint is kept for
 * a minute too, or for the shorter `Retry-After` of a 429 or 503, so a refusing or unreachable
 * Luigi's Box is not asked again meanwhile. Each mint is sent with the ID of the request the token
 * is asked for. Mints are recorded in the run log (kind `token`): a failed one as `error` with its
 * reason and the ID it was sent with, a successful one as `ok`.
 *
 * Only a browser-class token (`"is_browser": true`, which never reads `private:` fields) whose
 * payload names the price group asked for (`price_group`) and a `scope` within SCOPE is kept and
 * handed out. Anything else is the token of a server: one of the shop's own client reads every
 * `private:` field and every price, and may index and delete.
 */
class StorefrontTokens
{
    /** The token's audience under the API URL: discovery (search, listings, recommendations). */
    private const AUDIENCE = 'discovery';
    /** What the token may be used for, and all it may be used for: reading the catalog through discovery. */
    private const SCOPE = ['discovery:search:read', 'discovery:collection:read', 'discovery:recommender:read'];
    /** A token is handed out only while it has this long left, so its holder can use it. */
    private const MIN_SECONDS_LEFT = 60;
    /** A kept token is replaced by a new one once it has less than this left. */
    private const RENEW_SECONDS_LEFT = 120;
    /**
     * How long a failed mint is kept at most, during which no token is handed out for the catalog
     * and group.
     */
    private const FAILURE_SECONDS = 60;
    /** How long to wait for a mint running elsewhere: the longest a mint takes. */
    private const MINT_SECONDS = 5;
    private const CACHE_PREFIX = 'luigisbox_ai_storefront_group_token_';
    /** Keeps the status of the catalog's mint last recorded in the run log. */
    private const RECORDED_PREFIX = 'luigisbox_ai_storefront_token_recorded_';
    /** How long a successful mint recorded is kept: longer than the run log keeps a run. */
    private const RECORDED_SECONDS = 15 * 86400;
    /** Seconds after a failed mint is recorded in the run log before another of the catalog is. */
    private const RECORD_SECONDS = 600;
    /** The claim naming the price group the token reads. */
    private const GROUP_CLAIM = 'price_group';
    /** The claim marking a browser token, which never reads `private:` fields. */
    private const BROWSER_CLAIM = 'is_browser';

    public function __construct(
        private readonly Client $client,
        private readonly Config $config,
        private readonly CacheInterface $cache,
        private readonly LockManagerInterface $locks,
        private readonly LoggerInterface $logger,
        private readonly RunLog $runLog,
    ) {
    }

    /**
     * @param string $requestId the ID of the request the token is asked for, sent with the mint and
     *     named in the warning a failed mint logs
     * @return array{access_token: string, expires_in: int}|array{retry_after: int} the token, or
     *     after how many seconds to ask again when Luigi's Box did not mint one now or within the
     *     last minute (the reason is logged once), or while another request mints one
     */
    public function forGroup(string $catalogId, int $groupId, string $requestId): array
    {
        // Other credentials, hosts or a catalog never reuse a token kept for the old ones.
        $key = self::CACHE_PREFIX . sha1(implode('|', [
            $this->config->authUrl(),
            $this->config->clientId(),
            $this->config->clientSecret(),
            $this->config->apiUrl(),
            $catalogId,
            $groupId,
        ]));
        $kept = $this->kept($key);
        $answer = $this->answered($kept, self::RENEW_SECONDS_LEFT);
        if ($answer !== null) {
            return $answer;
        }
        if (!$this->locks->lock($key, 0)) {
            // Another request mints the group's token: the kept one serves meanwhile, while it can.
            return $this->answered($kept, self::MIN_SECONDS_LEFT) ?? ['retry_after' => self::MINT_SECONDS];
        }
        try {
            // A request that held the lock before may have kept a token, or a failure, meanwhile.
            return $this->answered($this->kept($key), self::RENEW_SECONDS_LEFT)
                ?? $this->mint($key, $catalogId, $groupId, $requestId);
        } finally {
            $this->locks->unlock($key);
        }
    }

    /**
     * Mints the group's token and keeps it, or keeps the failure.
     *
     * @return array{access_token: string, expires_in: int}|array{retry_after: int}
     */
    private function mint(string $key, string $catalogId, int $groupId, string $requestId): array
    {
        $response = $this->client->mintToken([
            'audience' => $this->config->apiUrl() . '/' . self::AUDIENCE,
            'scope' => implode(' ', self::SCOPE),
            'resource' => 'catalog:' . $catalogId,
            'price_group' => (string)$groupId,
        ], self::MINT_SECONDS, $requestId);
        $token = (string)($response['body']['access_token'] ?? '');
        $lifetime = (int)($response['body']['expires_in'] ?? 0);
        $problem = $this->problem($response, $token, $lifetime, $groupId);
        if ($problem !== null) {
            $held = $this->heldSeconds($response);
            $sentId = (string)($response['request_id'] ?? $requestId);
            $this->logger->warning("Luigi's Box AI: no storefront token for catalog $catalogId, customer group "
                . "$groupId: $problem; asked again in $held s (request $sentId)");
            $this->cache->save((string)json_encode(['failed_until' => time() + $held]), $key, [], $held);
            $this->record($catalogId, 'error', "$problem (request $sentId)");

            return ['retry_after' => $held];
        }
        $this->record($catalogId, 'ok', null);
        $this->cache->save(
            (string)json_encode(['access_token' => $token, 'expires_at' => time() + $lifetime]),
            $key,
            [],
            $lifetime - self::MIN_SECONDS_LEFT
        );

        return ['access_token' => $token, 'expires_in' => $lifetime];
    }

    /**
     * How long a failed mint is kept: the `Retry-After` of a 429 or 503 when shorter than
     * FAILURE_SECONDS, FAILURE_SECONDS otherwise.
     *
     * @param array{status: int, retry_after?: int} $response
     */
    private function heldSeconds(array $response): int
    {
        $retryAfter = (int)($response['retry_after'] ?? 0);

        return in_array($response['status'], [429, 503], true) && $retryAfter > 0
            ? min($retryAfter, self::FAILURE_SECONDS)
            : self::FAILURE_SECONDS;
    }

    /**
     * Records a mint in the run log, whatever the customer group: a successful one only after a
     * failed one or none recorded, a failed one at most every RECORD_SECONDS unless the last one
     * recorded succeeded. The status recorded is kept for as long as it holds back the next of its
     * status: RECORDED_SECONDS for a successful mint, RECORD_SECONDS for a failed one. A log that
     * cannot be written only leaves it in system.log, and the next mint is recorded as if this one
     * never was.
     */
    private function record(string $catalogId, string $status, ?string $problem): void
    {
        $key = self::RECORDED_PREFIX . sha1($catalogId);
        if ($this->cache->load($key) === $status) {
            return;
        }
        try {
            $this->runLog->add(
                RunLog::KIND_TOKEN,
                $this->config->storeCodes($this->config->catalogs()[$catalogId] ?? []),
                ['status' => $status, 'message' => $problem]
            );
        } catch (\Throwable $e) {
            $this->logger->warning("Luigi's Box AI: a storefront token mint could not be recorded: "
                . $e->getMessage());

            return;
        }
        $this->cache->save($status, $key, [], $status === 'error' ? self::RECORD_SECONDS : self::RECORDED_SECONDS);
    }

    /**
     * What is kept under the key: a token, or until when a failed mint is kept.
     *
     * @return array{access_token: string, expires_at: int}|array{failed_until: int}|null
     */
    private function kept(string $key): ?array
    {
        $kept = json_decode((string)$this->cache->load($key), true);
        if (is_array($kept) && isset($kept['failed_until'])) {
            return ['failed_until' => (int)$kept['failed_until']];
        }
        if (is_array($kept) && isset($kept['access_token'], $kept['expires_at'])) {
            return ['access_token' => (string)$kept['access_token'], 'expires_at' => (int)$kept['expires_at']];
        }

        return null;
    }

    /**
     * The answer what is kept gives without a mint: when to ask again after a failed mint, or the
     * kept token while it has at least the given seconds left; null otherwise.
     *
     * @param array{access_token: string, expires_at: int}|array{failed_until: int}|null $kept
     * @return array{access_token: string, expires_in: int}|array{retry_after: int}|null
     */
    private function answered(?array $kept, int $secondsLeft): ?array
    {
        if (isset($kept['failed_until'])) {
            return ['retry_after' => max(1, $kept['failed_until'] - time())];
        }
        if (isset($kept['expires_at']) && $kept['expires_at'] - time() >= $secondsLeft) {
            return ['access_token' => $kept['access_token'], 'expires_in' => $kept['expires_at'] - time()];
        }

        return null;
    }

    /**
     * Why the minted token is not handed out, or null when it is. Never quotes the response's body,
     * which may hold a token.
     *
     * @param array{status: int, body: array, error: ?string} $response
     */
    private function problem(array $response, string $token, int $lifetime, int $groupId): ?string
    {
        if ($response['error'] ?? null) {
            return (string)$response['error'];
        }
        if ($response['status'] !== 200) {
            // An OAuth error names its code and description; nothing else of the body is told.
            $error = $response['body']['error'] ?? null;
            $description = $response['body']['error_description'] ?? null;

            return 'HTTP ' . $response['status'] . (is_string($error) ? " $error" : '')
                . (is_string($description) ? ": $description" : '');
        }
        if ($token === '' || $lifetime <= 0) {
            return 'Luigi\'s Box answered no access_token with a positive expires_in';
        }
        $claims = $this->claims($token);
        if (($claims[self::BROWSER_CLAIM] ?? null) !== true) {
            return 'Luigi\'s Box answered one that is no browser token (without "' . self::BROWSER_CLAIM
                . '": true), which would read private: fields, so it is not handed out';
        }
        $claim = $claims[self::GROUP_CLAIM] ?? null;
        if (!(is_int($claim) || is_string($claim)) || (string)$claim !== (string)$groupId) {
            return 'Luigi\'s Box answered one without "' . self::GROUP_CLAIM . "\": \"$groupId\"";
        }
        $scope = $claims['scope'] ?? null;
        $granted = is_string($scope) ? array_filter(explode(' ', $scope), fn (string $p) => $p !== '') : [];
        if ($granted === [] || array_diff($granted, self::SCOPE) !== []) {
            return 'Luigi\'s Box answered one whose scope is ' . (is_string($scope) ? "\"$scope\"" : 'missing')
                . ', not within "' . implode(' ', self::SCOPE) . '"';
        }
        if ($lifetime <= self::RENEW_SECONDS_LEFT) {
            return "Luigi's Box answered one that expires in $lifetime s, within the " . self::RENEW_SECONDS_LEFT
                . ' s before expiry a token is renewed in';
        }

        return null;
    }

    /**
     * The claims of a JWT's payload, unverified: the token is only told apart, its reader verifies
     * it.
     *
     * @return array<string, mixed> empty when the token is no JWT
     */
    private function claims(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return [];
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- reads the token, hides nothing
        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $claims = $payload === false ? null : json_decode($payload, true);

        return is_array($claims) ? $claims : [];
    }
}
