<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

/**
 * What failed answers of Luigi's Box AI mean, and which request they answer.
 */
class ContentApi
{
    /**
     * The ID of the request an answer came from: the one the answer names, otherwise the one the
     * request was sent with, when it went out; null when there is neither.
     *
     * @param array{body?: array, request_id?: ?string} $response
     */
    private function requestId(array $response): ?string
    {
        foreach ([$response['body']['request_id'] ?? null, $response['request_id'] ?? null] as $requestId) {
            if (is_string($requestId) && $requestId !== '') {
                return $requestId;
            }
        }

        return null;
    }

    /**
     * " (request <ID>)" naming the request an answer came from (requestId()), or '' when it has no ID.
     *
     * @param array{body?: array, request_id?: ?string} $response
     */
    public function requestSuffix(array $response): string
    {
        $requestId = $this->requestId($response);

        return $requestId === null ? '' : ' (request ' . $requestId . ')';
    }

    /**
     * Whether a failed answer means no request can succeed until later: Luigi's Box AI is
     * unreachable, unavailable or asked to wait, refused the client's credentials, or the request
     * never reached it (no token, or a wait it asked for). Any other failure concerns only the
     * catalog asked about, as does a token refused for it (403 with the client's own error).
     *
     * @param array{status: int, body: array, error: ?string} $response
     */
    public function stopsTheRun(array $response): bool
    {
        $status = $response['status'];

        return ($response['error'] !== null && $status !== 403)
            || $status === 0 || $status === 401 || $status === 429 || $status >= 500;
    }

    /**
     * Why a request failed, ending with the request's ID: the one content-api gave in its answer,
     * otherwise the one the request was sent with, when it went out. $notFound says what a 404
     * means, when not that the catalog is missing.
     *
     * @param array{status: int, body: array, error: ?string, request_id?: ?string} $response
     */
    public function describeFailure(array $response, string $catalogId, ?string $notFound = null): string
    {
        $suffix = $this->requestSuffix($response);
        if ($response['error'] !== null) {
            return $response['error'] . $suffix;
        }

        return $this->answerFailure($response, $catalogId, $notFound) . $suffix;
    }

    /**
     * @param array{status: int, body: array, error: ?string} $response
     */
    private function answerFailure(array $response, string $catalogId, ?string $notFound): string
    {
        $reason = (string)($response['body']['reason'] ?? '');
        if ($response['status'] === 401) {
            return 'Luigi\'s Box AI refused the client\'s token; check the client ID and secret'
                . ($reason === '' ? '' : ': ' . $reason);
        }
        if ($response['status'] === 403) {
            $scopes = Client::SCOPE;
            $last = array_pop($scopes);

            return 'The client lacks permission on catalog ' . $catalogId . ($reason === '' ? '' : ': ' . $reason)
                . '. It needs ' . implode(', ', $scopes) . ' and ' . $last . ' there';
        }
        if ($response['status'] === 404) {
            return ($notFound ?? 'Catalog ' . $catalogId . ' not found') . ($reason === '' ? '' : ': ' . $reason);
        }
        $problems = array_map(
            fn (array $problem) => implode('.', (array)($problem['loc'] ?? [])) . ': ' . ($problem['msg'] ?? ''),
            array_slice((array)($response['body']['exception_details']['validation_errors'] ?? []), 0, 3)
        );

        return 'HTTP ' . $response['status'] . ($reason === '' ? '' : ': ' . $reason)
            . ($problems === [] ? '' : ' (' . implode('; ', $problems) . ')');
    }
}
