<?php

declare(strict_types=1);

namespace MatomoAnalytics\Reporting;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use MatomoAnalytics\Connection;
use MatomoAnalytics\Contracts\ReportClient;
use MatomoAnalytics\Exceptions\ReportRequestException;
use MatomoAnalytics\Reporting\Concerns\ResolvesCommonReports;
use MatomoAnalytics\Support\Config;
use MatomoAnalytics\Support\Reporter;
use Throwable;

/**
 * Reporting API client. Every call POSTs form-encoded with token_auth in the
 * body (never the query string, which would leak the token into logs), forces
 * HTTP/1.1, decodes JSON, and detects Matomo's {result: error} envelope. Results
 * are cached date-aware; failures set lastError() and route through the resilience
 * reporter. Bound scoped because lastError() is per-request state (Octane-safe).
 */
final class MatomoReports implements ReportClient
{
    use ResolvesCommonReports;

    private ?string $lastError = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly Reporter $reporter,
        private readonly ReportCache $cache,
    ) {}

    public function get(string $method, array $params = []): ?array
    {
        if (! $this->isReady()) {
            return null;
        }

        $result = $this->cache->remember(
            $this->cache->key($method, $this->cacheScope($method, $params)),
            $this->cache->ttlFor($method, $params),
            fn (): ?array => $this->fetch($method, $params),
        );

        // A cache hit never reached the one place that clears `lastError`. `remember()`
        // returns before the resolver runs, and `call()` — inside the resolver — held the only
        // `lastError = null` there was. So a read that succeeded left a previous failure
        // standing for as long as the entry lived, and the contract promises "null when
        // healthy". The documented use is a dashboard banner, which is exactly what kept
        // showing.
        //
        // Cleared here rather than at the top of the method, because a miss whose fetch fails
        // must keep the error the fetch just set.
        if ($result !== null) {
            $this->lastError = null;
        }

        return $result;
    }

    public function query(string $method): ReportQuery
    {
        return new ReportQuery($this, $method);
    }

    public function bulk(array $requests): array
    {
        if (! $this->isReady()) {
            return array_fill(0, count($requests), null);
        }

        $together = [];
        $alone = [];

        foreach ($requests as $key => $request) {
            // The caller chooses the method and the report's parameters, never the site or the
            // envelope: the token usually sees every site of the instance.
            $method = is_string($request) ? $request : (string) ($request['method'] ?? '');
            $params = is_string($request) ? [] : array_diff_key($request, ['method' => true, 'module' => true, 'format' => true, 'token_auth' => true, 'idSite' => true]);
            $query = $this->bulkQuery($method, $params);

            if ($this->fitsABulkRequest($query)) {
                $together[$key] = http_build_query($query);
            } else {
                $alone[$key] = [$method, $params];
            }
        }

        $results = [];
        // Every successful call clears `lastError`, so the first failure of this read is kept here.
        $failure = null;

        if ($together !== []) {
            $decoded = $this->call([
                'module' => 'API',
                'method' => 'API.getBulkRequest',
                'format' => 'json',
                'token_auth' => $this->token(),
                'urls' => array_values($together),
            ]);

            if ($decoded === null) {
                $failure = $this->lastError;
            } else {
                $answers = array_values($decoded);

                foreach (array_keys($together) as $index => $key) {
                    $results[$key] = $this->reportOrNull($answers[$index] ?? null);
                }
            }
        }

        foreach ($alone as $key => [$method, $params]) {
            $results[$key] = $this->fetch($method, $params);

            if ($results[$key] === null) {
                $failure ??= $this->lastError;
            }
        }

        $this->lastError = $failure;

        // In the order of the requests, and a list whatever keys the caller gave them.
        return array_map(static fn (int|string $key): ?array => $results[$key] ?? null, array_keys($requests));
    }

    /**
     * One answer of a bulk request as the caller reads it: the decoded report, or null for an
     * answer that is no report.
     *
     * @param  mixed  $entry  one entry of Matomo's decoded answer, which may be any JSON value
     * @return array<array-key, mixed>|null
     */
    private function reportOrNull(mixed $entry): ?array
    {
        return is_array($entry) ? $entry : null;
    }

    public function flushCache(): void
    {
        $this->cache->flush();
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    public function forSite(int $siteId): self
    {
        if ($siteId < 1) {
            throw new InvalidArgumentException("A Matomo site id is 1 or more, and {$siteId} was given.");
        }

        return new self($this->connection->forSite($siteId), $this->reporter, $this->cache);
    }

    /**
     * What a cached report is filed under: the request Matomo receives, without the token, and
     * the endpoint it is sent to.
     *
     * The site, the default period and date and the host join a call only on its way out, so a
     * key from the caller's parameters alone let two configurations that share a cache store,
     * such as staging and production on one Redis, read each other's reports. `@endpoint` is a
     * name no Matomo parameter can have, so it cannot replace one in the key.
     *
     * @param  array<string, scalar>  $params
     * @return array<string, scalar>
     */
    private function cacheScope(string $method, array $params): array
    {
        $request = $this->body($method, $params);
        unset($request['token_auth']);

        return [...$request, '@endpoint' => $this->connection->reportingUrl()];
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    private function fetch(string $method, array $params): ?array
    {
        return $this->call($this->body($method, $params));
    }

    /**
     * @param  array<string, scalar|array<int, string>>  $body
     * @return array<array-key, mixed>|null
     */
    private function call(array $body): ?array
    {
        try {
            $response = $this->request()->post($this->connection->reportingUrl(), $body);
        } catch (Throwable $e) {
            return $this->fail($e->getMessage(), $e);
        }

        if (! $response->successful()) {
            return $this->fail('Matomo reporting API returned HTTP '.$response->status());
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            return $this->fail('Matomo reporting API returned a non-JSON response.');
        }

        if (($decoded['result'] ?? null) === 'error') {
            $message = $decoded['message'] ?? null;

            return $this->fail(
                'Matomo reporting API error: '.(is_string($message) ? $message : 'unknown error'),
                ReportRequestException::errorAnswer('reporting', $body['method'] ?? null),
            );
        }

        $this->lastError = null;

        return $decoded;
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<string, scalar>
     */
    private function body(string $method, array $params): array
    {
        $forced = [
            'module' => 'API',
            'method' => $method,
            'format' => 'json',
            'idSite' => $this->connection->siteId,
            'token_auth' => $this->token(),
        ];

        // The forced values have to stand last: PHP reads a name with a space in front as the same
        // name, and the last field wins. Taking their names out of the parameters first keeps a
        // caller's `idSite` from holding the earlier place for them.
        return array_merge(
            [
                'period' => Config::string('matomo-analytics.reporting.default_period', 'day'),
                'date' => Config::string('matomo-analytics.reporting.default_date', 'today'),
            ],
            array_diff_key($params, $forced),
            $forced,
        );
    }

    /**
     * The query of one sub-request of a bulk request.
     *
     * @param  array<string, scalar>  $params
     * @return array<string, scalar>
     */
    private function bulkQuery(string $method, array $params): array
    {
        return array_merge(
            [
                'method' => $method,
                'period' => Config::string('matomo-analytics.reporting.default_period', 'day'),
                'date' => Config::string('matomo-analytics.reporting.default_date', 'today'),
                'idSite' => $this->connection->siteId,
            ],
            $params,
        );
    }

    /**
     * Matomo 4 URL-decodes a sub-request as a whole before it splits it at "&", drops tabs and
     * line breaks and cuts each pair at the first "=". A name or a value could so add or replace
     * a parameter, the site included. A query that could be read otherwise goes out on its own.
     *
     * @param  array<array-key, mixed>  $query
     */
    private function fitsABulkRequest(array $query): bool
    {
        foreach ($query as $name => $value) {
            // http_build_query() leaves a null out, so nothing of it reaches Matomo.
            if ($value === null) {
                continue;
            }

            if (preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/', (string) $name) !== 1
                || ! is_scalar($value)
                || preg_match('/[&%+\x00-\x1F\x7F]/', (string) $value) === 1) {
                return false;
            }
        }

        return true;
    }

    private function request(): PendingRequest
    {
        return Http::asForm()
            ->timeout(Config::int('matomo-analytics.reporting.timeout', 10))
            ->withOptions(['version' => 1.1])
            // Same reason as `HttpSender::request()`: a 307/308 replays the body, and the body
            // carries `token_auth`. Refused rather than sanitized.
            ->withoutRedirecting();
    }

    private function isReady(): bool
    {
        if ($this->connection->isConfigured() && $this->connection->token !== null) {
            return true;
        }

        $this->lastError = 'Matomo reporting is not configured (host, site_id and a token are required).';

        return false;
    }

    private function token(): string
    {
        return $this->connection->token ?? '';
    }

    private function fail(string $message, ?Throwable $previous = null): null
    {
        $this->lastError = $message;
        $this->reporter->report($previous ?? new ReportRequestException($message), ['stage' => 'reporting']);

        return null;
    }
}
