<?php

namespace App\Services\Mart;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/** The only code that calls Mart. See specs/001-reseller-storefront/contracts/mart-api.md. */
class MartClient
{
    /** @return array{data: array, meta: array} */
    public function get(string $path, array $query = [], int $timeout = 60): array
    {
        return $this->send('GET '.$path, fn (PendingRequest $http) => $http->get($path, $query), $timeout);
    }

    /**
     * For background syncs: waits out a rate limit or a short outage, three tries in all.
     *
     * @return array{data: array, meta: array}
     */
    public function getPatiently(string $path, array $query = [], int $timeout = 120): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->get($path, $query, $timeout);
            } catch (MartException $e) {
                if (! $e->retryable() || $attempt >= 3 || $e->retryAfter > 120) {
                    throw $e;
                }
                Log::channel('mart')->info('mart: waiting before another try', [
                    'path' => $path, 'seconds' => max($e->retryAfter, 5), 'attempt' => $attempt,
                ]);
                Sleep::for(max($e->retryAfter, 5))->seconds();
            }
        }
    }

    /** @return array{data: array, meta: array} */
    public function post(string $path, array $body = [], int $timeout = 60): array
    {
        return $this->send('POST '.$path, fn (PendingRequest $http) => $http->post($path, $body), $timeout);
    }

    private function send(string $endpoint, callable $call, int $timeout): array
    {
        // Refused calls still use quota: until Retry-After has passed, answer for Mart without calling.
        // Order references are dropped, as Mart limits the endpoint, not the order.
        $block = 'mart-retry-at:'.preg_replace('/TW-\w+/', '*', $endpoint);

        if (($wait = (int) Cache::get($block) - now()->getTimestamp()) > 0) {
            throw new MartException(MartException::RATE_LIMITED, 'rate_limit_exceeded', 'Waiting out Mart\'s rate limit.', 429, [], $wait);
        }

        $http = Http::baseUrl(rtrim((string) config('services.mart.base_url'), '/').'/api/v1/')
            ->withToken((string) config('services.mart.key'))
            ->acceptJson()
            ->timeout($timeout);

        try {
            /** @var Response $response */
            $response = $call($http);
        } catch (ConnectionException) {
            Log::channel('mart')->warning('mart: no answer', ['endpoint' => $endpoint]);

            throw new MartException(MartException::UNKNOWN, 'connection_failed', 'Mart did not answer.');
        }

        $json = $response->json();

        if ($response->successful() && is_array($json) && is_array($json['data'] ?? null)) {
            return ['data' => $json['data'], 'meta' => $json['meta'] ?? []];
        }

        $kind = match (true) {
            $response->status() === 429 => MartException::RATE_LIMITED,
            $response->clientError() => MartException::REFUSED,
            default => MartException::UNKNOWN,
        };

        if ($kind === MartException::RATE_LIMITED && ($retryAfter = (int) $response->header('Retry-After')) > 0) {
            Cache::put($block, now()->getTimestamp() + $retryAfter, $retryAfter);
        }

        Log::channel('mart')->warning('mart: call failed', [
            'endpoint' => $endpoint,
            'status' => $response->status(),
            'code' => $json['error']['code'] ?? null,
            'retry_after' => $response->header('Retry-After') ?: null,
        ]);

        throw new MartException(
            $kind,
            (string) ($json['error']['code'] ?? 'unexpected_response'),
            (string) ($json['message'] ?? 'Unexpected response from Mart.'),
            $response->status(),
            (array) ($json['error']['details'] ?? []),
            (int) $response->header('Retry-After'),
        );
    }
}
