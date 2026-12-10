<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Framework\App\CacheInterface;
use LuigisboxAi\Integration\Model\Http\Curl;
use LuigisboxAi\Integration\Model\Http\CurlFactory;
use LuigisboxAi\Integration\Model\Http\RequestFailed;
use Magento\Framework\Module\PackageInfo;

/**
 * JSON requests to content-api about one catalog, each with an OAuth `client_credentials` token for
 * its audience, `{API URL}/index`, pre-authorized for that catalog (`resource` `catalog:<ID>`) and
 * the indexing permissions (SCOPE): content indexing refuses a token that names no catalog
 * (https://docs.luigisbox.ai/authentication/server-to-server/#pre-authorized-tokens).
 *
 * A catalog's token is cached until 30 seconds before it expires, and a request refused with 401
 * is sent once more with a fresh one, as is one answered 403 or 404 with a cached token: content-api
 * answers 404 on a catalog the token holds no grant on and 403 where it lacks a permission, and
 * both count only in tokens minted after them. After a 429 or 503 with `Retry-After`, requests
 * wait until that time is over.
 *
 * Every request names the extension and its version in `User-Agent`, and carries an
 * `X-Request-ID`: each attempt at a content-api request one of its own, as does each mint. Invalid
 * UTF-8 in a payload is sent as U+FFFD; a payload JSON cannot hold at all (NaN, INF) is not sent.
 */
class Client
{
    public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        | JSON_INVALID_UTF8_SUBSTITUTE;
    private const MODULE = 'LuigisboxAi_Integration';

    private const TIMEOUT = 60;
    private const TOKEN_EARLY_SECONDS = 30;
    private const MAX_RETRY_AFTER = 3600;
    private const CACHE_PREFIX = 'luigisbox_ai_';
    /** What a token may be used for: indexing, deleting and reading reconciliations. */
    public const SCOPE = ['indexer:catalog:index', 'indexer:catalog:delete', 'indexer:catalog:read'];

    public function __construct(
        private readonly Config $config,
        private readonly CurlFactory $curlFactory,
        private readonly CacheInterface $cache,
        private readonly PackageInfo $packageInfo,
        private readonly ContentApi $contentApi,
    ) {
    }

    /**
     * @param string $suffix after the catalog's path, e.g. /index/ for /index/v1/lbc_8w3k2p/index/
     * @return array{status: int, body: array, error: ?string, sent: bool, request_id: ?string} error
     *     set when the status is not the API's own answer; sent false when the request never went out
     *     to the API (no token, a wait it asked for, a payload JSON cannot hold, no connection), and
     *     true with status 0 when it went out and no answer came, so it may have been taken;
     *     request_id the `X-Request-ID` of the last attempt that went out, null when none did
     */
    public function request(string $method, string $catalogId, string $suffix, ?array $payload = null): array
    {
        $audienceUrl = $this->audienceUrl();
        $waitUntil = (int)$this->cache->load($this->retryAfterKey($audienceUrl));
        if ($waitUntil > time()) {
            return $this->failure(503, 'Waiting until ' . gmdate('H:i:s', $waitUntil)
                . ' UTC, as Luigi\'s Box AI asked');
        }
        try {
            $body = $payload === null ? null : json_encode($payload, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $this->failure(0, 'The request was not sent, as it cannot be encoded as JSON: ' . $e->getMessage());
        }
        $url = $this->config->apiUrl() . $this->path($catalogId, $suffix);
        $cached = $this->cache->load($this->tokenKey($audienceUrl, $catalogId));
        $tokenWasCached = is_string($cached) && $cached !== '';
        for ($attempt = 1;; $attempt++) {
            $token = $this->token($audienceUrl, $catalogId, $attempt > 1);
            if (is_array($token)) {
                return ['sent' => false] + $token;
            }
            $requestId = bin2hex(random_bytes(16));
            $curl = $this->send($method, $url, $body, [
                'Authorization' => 'Bearer ' . $token,
                'X-Request-ID' => $requestId,
            ]);
            if (is_array($curl)) {
                return ['request_id' => $curl['sent'] ? $requestId : null] + $curl;
            }
            // A token that worked a moment ago and is refused now has almost certainly expired; a
            // cached one may predate a grant or a permission on the catalog.
            $retry = $curl->getStatus() === 401
                || (in_array($curl->getStatus(), [403, 404], true) && $tokenWasCached);
            if (!$retry || $attempt === 2) {
                break;
            }
        }
        $status = $curl->getStatus();
        $retryAfter = $this->header($curl, 'Retry-After');
        if (in_array($status, [429, 503], true) && ctype_digit($retryAfter) && (int)$retryAfter > 0) {
            $seconds = min((int)$retryAfter, self::MAX_RETRY_AFTER);
            $this->cache->save((string)(time() + $seconds), $this->retryAfterKey($audienceUrl), [], $seconds);
        }
        $decoded = json_decode($curl->getBody(), true);

        return [
            'status' => $status,
            'body' => is_array($decoded) ? $decoded : [],
            'error' => null,
            'sent' => true,
            'request_id' => $requestId,
        ];
    }

    /** Seconds left of the wait Luigi's Box AI asked for with `Retry-After`; 0 when none. */
    public function waitSeconds(): int
    {
        return max(0, (int)$this->cache->load($this->retryAfterKey($this->audienceUrl())) - time());
    }

    /**
     * A token Luigi's Box mints for the shop's client with fields of its own; its answer, with
     * status 0 when it could not be reached. The default timeout is seconds, not a minute, for a
     * token someone waits for. The request carries an `X-Request-ID`: the one given, or a new one.
     *
     * @param array<string, string> $fields besides the grant and the client's credentials
     * @return array{status: int, body: array, error: ?string, request_id: string, retry_after: int, sent?: bool}
     *     request_id the `X-Request-ID` it was sent with; retry_after the positive whole seconds of the
     *     answer's `Retry-After`, 0 when none; sent when it failed without an answer: whether the
     *     request went out first
     */
    public function mintToken(array $fields, int $timeout = 5, string $requestId = ''): array
    {
        $requestId = $requestId !== '' ? $requestId : bin2hex(random_bytes(16));
        $curl = $this->send('POST', $this->config->authUrl() . '/oauth/token', (string)json_encode([
            'grant_type' => 'client_credentials',
            'client_id' => $this->config->clientId(),
            'client_secret' => $this->config->clientSecret(),
        ] + $fields, self::JSON_FLAGS), ['X-Request-ID' => $requestId], $timeout);
        if (is_array($curl)) {
            // A request that never went out has no ID anyone could look up.
            return ['request_id' => ($curl['sent'] ?? false) ? $requestId : null, 'retry_after' => 0] + $curl;
        }
        $decoded = json_decode($curl->getBody(), true);
        $retryAfter = $this->header($curl, 'Retry-After');

        return [
            'status' => $curl->getStatus(),
            'body' => is_array($decoded) ? $decoded : [],
            'error' => null,
            'request_id' => $requestId,
            'retry_after' => ctype_digit($retryAfter) ? (int)$retryAfter : 0,
        ];
    }

    /**
     * A changed client ID, secret or auth URL never reuses a token cached for the old ones, nor does
     * another catalog.
     */
    private function tokenKey(string $audienceUrl, string $catalogId): string
    {
        return self::CACHE_PREFIX . 'token_' . sha1(implode('|', [
            $this->config->authUrl(),
            $this->config->clientId(),
            $this->config->clientSecret(),
            $audienceUrl,
            $catalogId,
        ]));
    }

    /**
     * A token for the audience pre-authorized for the catalog, from the cache unless a fresh one is
     * needed.
     *
     * @return string|array{status: int, body: array, error: string, sent: false, request_id: null} the token,
     *     or why there is none, ending with the mint's request ID
     */
    private function token(string $audienceUrl, string $catalogId, bool $fresh): string|array
    {
        $key = $this->tokenKey($audienceUrl, $catalogId);
        $cached = $fresh ? false : $this->cache->load($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $answer = $this->mintToken([
            'audience' => $audienceUrl,
            'scope' => implode(' ', self::SCOPE),
            'resource' => 'catalog:' . $catalogId,
        ], self::TIMEOUT);
        if ($answer['error'] !== null) {
            return $this->failure($answer['status'], $answer['error'] . $this->contentApi->requestSuffix($answer));
        }
        $token = (string)($answer['body']['access_token'] ?? '');
        if ($answer['status'] !== 200 || $token === '') {
            return $this->mintFailure($answer);
        }
        $lifetime = (int)($answer['body']['expires_in'] ?? 0) - self::TOKEN_EARLY_SECONDS;
        if ($lifetime > 0) {
            $this->cache->save($token, $key, [], $lifetime);
        }

        return $token;
    }

    /**
     * Why Luigi's Box minted no token for the catalog, ending with the mint's request ID. A target it
     * issues no tokens for skips the catalog, as content-api's 403 does; refused credentials or scope
     * stop a run as a refused token does (401); anything else is tried again.
     *
     * @param array{status: int, body: array, error: null, request_id: string} $answer
     * @return array{status: int, body: array, error: string, sent: false, request_id: null}
     */
    private function mintFailure(array $answer): array
    {
        $code = $answer['body']['error'] ?? null;
        $reason = $answer['body']['detail'] ?? $answer['body']['error_description'] ?? $answer['body']['reason']
            ?? $code ?? '';
        $reason = is_string($reason) ? $reason : '';
        $failure = 'Getting a token failed: HTTP ' . $answer['status'];
        $request = $this->contentApi->requestSuffix($answer);
        if ($answer['status'] === 400 && in_array($code, ['invalid_target', 'invalid_scope'], true)) {
            $failure .= " $code" . ($reason === '' || $reason === $code ? '' : ': ' . $reason);

            return $code === 'invalid_target'
                ? $this->failure(403, $failure . '; Luigi\'s Box AI issues no tokens for this API URL; '
                    . 'check the API URL in the settings' . $request)
                : $this->failure(401, $failure . '; the client must be allowed to request '
                    . implode(', ', self::SCOPE) . $request);
        }
        $refused = in_array($answer['status'], [400, 401], true)
            ? '; check the client ID and secret in the settings' : '';
        $status = in_array($answer['status'], [400, 401, 403], true) ? 401 : $answer['status'];

        return $this->failure($status, $failure . ($reason === '' ? '' : ': ' . $reason) . $refused . $request);
    }

    /**
     * @param array<string, string> $headers
     * @return Curl|array{status: int, body: array, error: string, sent: bool, request_id: null} the
     *     answered request, or why it failed and whether it went out first
     */
    private function send(
        string $method,
        string $url,
        ?string $body,
        array $headers,
        int $timeout = self::TIMEOUT
    ): Curl|array {
        $curl = $this->curlFactory->create();
        $curl->setTimeout($timeout);
        $curl->setHeaders($headers + [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'User-Agent' => 'LuigisboxAi-Magento2/' . ($this->packageInfo->getVersion(self::MODULE) ?: 'dev'),
            // Without it curl asks a large body's server for "100 Continue" first and waits for it.
            'Expect' => '',
        ]);
        // A tunnelling proxy's "200 Connection established" is not the API's answer.
        if (defined('CURLOPT_SUPPRESS_CONNECT_HEADERS')) {
            $curl->setOption(CURLOPT_SUPPRESS_CONNECT_HEADERS, true);
        }
        try {
            if ($method === 'GET') {
                $curl->get($url);
            } else {
                if ($method !== 'POST') {
                    $curl->setOption(CURLOPT_CUSTOMREQUEST, $method);
                }
                $curl->post($url, $body ?? '');
            }
        } catch (\Exception $e) {
            // A failure that does not say whether the request went out may have been taken.
            return ['sent' => !$e instanceof RequestFailed || $e->wentOut]
                + $this->failure(0, 'Luigi\'s Box AI is unreachable: ' . $e->getMessage());
        }

        return $curl;
    }

    private function header(Curl $curl, string $name): string
    {
        foreach ($curl->getHeaders() as $header => $value) {
            if (strcasecmp((string)$header, $name) === 0) {
                return trim((string)$value);
            }
        }

        return '';
    }

    /** A path under a catalog, e.g. /index/v1/lbc_8w3k2p/index/ for '/index/'. */
    private function path(string $catalogId, string $suffix): string
    {
        return '/index/v1/' . rawurlencode($catalogId) . $suffix;
    }

    private function audienceUrl(): string
    {
        return $this->config->apiUrl() . '/index';
    }

    private function retryAfterKey(string $audienceUrl): string
    {
        return self::CACHE_PREFIX . 'retry_after_' . sha1($audienceUrl);
    }

    /**
     * A failure of the client's own; sent false, as nothing went out to the API.
     *
     * @return array{status: int, body: array, error: string, sent: false, request_id: null}
     */
    private function failure(int $status, string $error): array
    {
        return ['status' => $status, 'body' => [], 'error' => $error, 'sent' => false, 'request_id' => null];
    }
}
