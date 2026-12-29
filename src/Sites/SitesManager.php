<?php

declare(strict_types=1);

namespace MatomoAnalytics\Sites;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use MatomoAnalytics\Connection;
use MatomoAnalytics\Contracts\SitesClient;
use MatomoAnalytics\Exceptions\ReportRequestException;
use MatomoAnalytics\Support\Config;
use MatomoAnalytics\Support\Reporter;
use Throwable;

/**
 * Creates, changes and deletes sites through Matomo's SitesManager API. Same token-safe POST
 * transport as the reporting, GDPR and annotation clients (token_auth in the body, forced
 * HTTP/1.1, no redirects, {result: error} detection) and never cached. A failure goes through the
 * resilience Reporter and lastError(). Bound scoped because lastError() is per-request state.
 */
final class SitesManager implements SitesClient
{
    /**
     * The lists SitesManager.updateSite empties when a change leaves them out: its parameter, and
     * the field of SitesManager.getSiteFromId that holds the list.
     */
    private const array LISTS = [
        'searchKeywordParameters' => 'sitesearch_keyword_parameters',
        'searchCategoryParameters' => 'sitesearch_category_parameters',
        'excludedIps' => 'excluded_ips',
        'excludedQueryParameters' => 'excluded_parameters',
        'excludedUserAgents' => 'excluded_user_agents',
        'excludedReferrers' => 'excluded_referrers',
    ];

    private ?string $lastError = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly Reporter $reporter,
    ) {}

    public function create(string $name, array $urls): ?int
    {
        $decoded = $this->call(['method' => 'SitesManager.addSite', 'siteName' => $name, 'urls' => $urls]);

        if ($decoded === null) {
            return null;
        }

        // Matomo answers the new id as {"value": 7}, a number or the string of one.
        $id = $this->id($decoded['value'] ?? null);

        return $id > 0 ? $id : $this->fail('Matomo sites API answered SitesManager.addSite without the id of a site.');
    }

    public function update(int $siteId, ?string $name = null, ?array $urls = null): bool
    {
        $params = ['method' => 'SitesManager.updateSite', 'idSite' => $this->site($siteId)];

        if ($name !== null) {
            $params['siteName'] = $name;
        }

        if ($urls !== null) {
            $params['urls'] = $urls;
        }

        $lists = $this->lists($siteId);

        return $lists !== null && $this->call($params + $lists) !== null;
    }

    public function delete(int $siteId): bool
    {
        return $this->call(['method' => 'SitesManager.deleteSite', 'idSite' => $this->site($siteId)]) !== null;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    private function site(int $siteId): int
    {
        if ($siteId < 1) {
            throw new InvalidArgumentException("A Matomo site id is 1 or more, and {$siteId} was given.");
        }

        return $siteId;
    }

    /**
     * The lists of a site as Matomo holds them now, under the parameters updateSite takes them.
     * A field Matomo does not name, or names as null, stays out: an older version does not know it.
     * Null when the answer is not this site or a list in it is no text, so that no change goes out.
     *
     * @return array<string, string>|null
     */
    private function lists(int $siteId): ?array
    {
        $site = $this->call(['method' => 'SitesManager.getSiteFromId', 'idSite' => $siteId]);

        if ($site === null) {
            return null;
        }

        if ($this->id($site['idsite'] ?? null) !== $siteId) {
            return $this->fail("Matomo sites API answered SitesManager.getSiteFromId without site {$siteId}.");
        }

        $lists = [];

        foreach (self::LISTS as $parameter => $field) {
            $value = $site[$field] ?? null;

            if ($value === null) {
                continue;
            }

            if (! is_string($value)) {
                return $this->fail("Matomo sites API answered SitesManager.getSiteFromId with {$field} as neither text nor null.");
            }

            $lists[$parameter] = $value;
        }

        return $lists;
    }

    /**
     * A site id as Matomo answers one, a number or the string of one; 0 for anything else.
     *
     * @param  mixed  $value  a field of Matomo's answer, which can be any JSON value
     */
    private function id(mixed $value): int
    {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : 0);
    }

    /**
     * @param  array<string, scalar|list<string>>  $params
     * @return array<array-key, mixed>|null
     */
    private function call(array $params): ?array
    {
        if (! $this->connection->isConfigured() || $this->connection->token === null) {
            $this->lastError = 'Matomo sites are not configured (host, site_id and a token are required).';

            return null;
        }

        $body = array_merge($params, [
            'module' => 'API',
            'format' => 'json',
            'token_auth' => $this->connection->token,
        ]);

        try {
            $response = $this->request()->post($this->connection->reportingUrl(), $body);
        } catch (Throwable $e) {
            return $this->fail($e->getMessage(), $e);
        }

        if (! $response->successful()) {
            return $this->fail('Matomo sites API returned HTTP '.$response->status());
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            return $this->fail('Matomo sites API returned a non-JSON response.');
        }

        if (($decoded['result'] ?? null) === 'error') {
            $message = $decoded['message'] ?? null;

            return $this->fail(
                'Matomo sites API error: '.(is_string($message) ? $message : 'unknown error'),
                ReportRequestException::errorAnswer('sites', $params['method'] ?? null),
            );
        }

        $this->lastError = null;

        return $decoded;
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

    private function fail(string $message, ?Throwable $previous = null): null
    {
        $this->lastError = $message;
        $this->reporter->report($previous ?? new ReportRequestException($message), ['stage' => 'sites']);

        return null;
    }
}
