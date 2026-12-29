<?php

declare(strict_types=1);

namespace MatomoAnalytics\Privacy;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Http;
use MatomoAnalytics\Connection;
use MatomoAnalytics\Contracts\GdprClient;
use MatomoAnalytics\Events\DataSubjectForgotten;
use MatomoAnalytics\Exceptions\ReportRequestException;
use MatomoAnalytics\Reporting\Segment;
use MatomoAnalytics\Reporting\SegmentReader;
use MatomoAnalytics\Support\Config;
use MatomoAnalytics\Support\Reporter;
use Throwable;

/**
 * GDPR data-subject tools over Matomo's PrivacyManager API. Same token-safe POST
 * transport as the reporting client (token_auth in the body, forced HTTP/1.1,
 * {result: error} detection) but never cached — these are live, destructive admin
 * operations. The configured token must have admin access. Bound scoped because
 * lastError() is per-request state (Octane-safe).
 */
final class GdprManager implements GdprClient
{
    /** Rounds of lookup and deletion one forget() runs before it stops and says so. */
    private const int MAX_ROUNDS = 100;

    /** Lookups one exportAll() runs before it stops and says so. */
    private const int MAX_EXPORT_LOOKUPS = 200;

    /**
     * 1998-01-01, counted in days since 1970-01-01: Matomo's own lookup reads no visit before it,
     * so a range open at its start is halved from there.
     */
    private const int FIRST_DAY = 10227;

    private const int SECONDS_PER_DAY = 86400;

    private ?string $lastError = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly Reporter $reporter,
    ) {}

    public function findDataSubjects(string $segment, int|string|null $site = null): ?array
    {
        $result = $this->call([
            'method' => 'PrivacyManager.findDataSubjects',
            'idSite' => $site ?? $this->connection->siteId,
            'segment' => $this->asMatomoStores($segment),
        ]);

        if ($result === null) {
            return null;
        }

        return array_values(array_filter($result, is_array(...)));
    }

    /**
     * @return array<string, bool|int>|null Matomo's counts, plus `local_buffer`,
     *                                      `local_dead_letters`, `local_segment_understood`,
     *                                      `local_buffer_searched` and `local_queue_searched`
     */
    public function forget(string $segment, int|string|null $site = null): ?array
    {
        // Matomo is not the only place this person's hits are: the buffer holds built payloads,
        // and the dead letters hold whole batches for as long as the retention keeps them (30
        // days by default, without limit at 0, and only while the scheduler runs), `cip`, `ua`,
        // `url`, `urlref` and `uid` included, in the application's own stores. They are reported under
        // their own keys rather than folded into Matomo's counts, because the two are different
        // systems, and `local_segment_understood` says whether this half could run at all.
        //
        // The local half runs first. A flush that ran between the two halves would otherwise
        // deliver the person's buffered hits to Matomo after Matomo had erased them. Erased here
        // first, they cannot be delivered, and whatever a flush had already claimed reaches
        // Matomo before the lookup below, which then finds and erases it with the rest.
        $local = (new LocalHitPurge)->forget($segment);

        // The application's stores hold a user id as it is, so only Matomo is asked for the
        // spelling it stores.
        $asked = $this->asMatomoStores($segment);

        // A lookup returns at most LOOKUP_LIMIT visits, so a person with more is erased in
        // rounds: delete what a lookup found, and look again while it came back full. A lookup
        // that returns the visits of the round before made no progress and ends the rounds.
        $counts = [];
        $erased = 0;
        $complete = false;
        $previous = null;

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $visits = $this->descriptorsFor($asked, $site);

            if (! is_array($visits)) {
                return null;
            }

            if ($visits === [] || $visits === $previous) {
                $complete = $visits === [];

                break;
            }

            $deleted = $this->deleteRound($visits);

            if ($deleted === null) {
                return null;
            }

            $counts = $this->summed($counts, $deleted);
            $erased += count($visits);
            $previous = $visits;

            if (count($visits) < self::LOOKUP_LIMIT) {
                $complete = true;

                break;
            }
        }

        if ($erased > 0 && Config::bool('matomo-analytics.events', true)) {
            EventFacade::dispatch(new DataSubjectForgotten($erased, $counts));
        }

        return array_merge($counts, [
            'erased_visits' => $erased,
            'erased_completely' => $complete,
            'local_buffer' => $local['buffer'],
            'local_dead_letters' => $local['dead_letters'],
            'local_segment_understood' => $local['matched'],
            'local_buffer_searched' => $local['buffer_searched'],
            'local_queue_searched' => $local['queue_searched'],
        ]);
    }

    /**
     * Matomo's lookup returns at most LOOKUP_LIMIT visits, and an export reads no further:
     * for a person with more visits the export is partial.
     */
    public function export(string $segment, int|string|null $site = null): ?array
    {
        $visits = $this->descriptorsFor($this->asMatomoStores($segment), $site);

        return is_array($visits) ? $this->exportVisits($visits) : null;
    }

    /**
     * @return array{data: array<array-key, mixed>, exported_visits: int, exported_completely: bool}|null
     */
    public function exportAll(string $segment, int|string|null $site = null): ?array
    {
        // Rewritten before a date condition joins the segment, which makes it more than one.
        $segment = $this->asMatomoStores($segment);

        // Each range is half open, from the first day it holds to the first day it does not, and
        // either end may be open. The whole segment is the range open at both ends.
        /** @var list<array{0: int|null, 1: int|null}> $ranges */
        $ranges = [[null, null]];
        /** @var array<string, array{idsite: int, idvisit: int}> $visits */
        $visits = [];
        $complete = true;
        $lookups = 0;

        while ($ranges !== []) {
            if ($lookups === self::MAX_EXPORT_LOOKUPS) {
                $complete = false;

                break;
            }

            [$from, $until] = array_shift($ranges);
            $found = $this->descriptorsFor($this->withinDays($segment, $from, $until), $site);
            $lookups++;

            if ($found === null) {
                return null;
            }

            // A range that came back full is looked up again in its halves, and a visit in progress
            // can move to the next day between two lookups, so a visit can turn up more than once.
            // It is kept once.
            foreach ($found as $visit) {
                $visits[$visit['idsite'].':'.$visit['idvisit']] = $visit;
            }

            if (count($found) < self::LOOKUP_LIMIT) {
                continue;
            }

            $middle = $this->middleDay($from, $until);

            if ($middle === null) {
                $complete = false;

                continue;
            }

            $ranges[] = [$from, $middle];
            $ranges[] = [$middle, $until];
        }

        $data = [];

        foreach (array_chunk(array_values($visits), self::LOOKUP_LIMIT) as $part) {
            $exported = $this->exportVisits($part);

            if ($exported === null) {
                return null;
            }

            $data = $this->joined($data, $exported);
        }

        return ['data' => $data, 'exported_visits' => count($visits), 'exported_completely' => $complete];
    }

    public function deleteVisits(array $visits): ?array
    {
        $counts = $this->deleteRound($visits);

        if ($counts !== null && $visits !== [] && Config::bool('matomo-analytics.events', true)) {
            EventFacade::dispatch(new DataSubjectForgotten(count($visits), $counts));
        }

        return $counts;
    }

    public function exportVisits(array $visits): ?array
    {
        if ($visits === []) {
            return [];
        }

        return $this->call(['method' => 'PrivacyManager.exportDataSubjects', 'visits' => $visits]);
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * The segment Matomo is asked for. Matomo stores a user id HTML-escaped, `o'brien` as
     * `o&#039;brien`, and compares the value of a segment as it is given. So a segment that is one
     * `userId==` condition asks for both spellings where they differ. Every other segment is
     * returned unchanged, and so is the result of this method when it is passed in again.
     */
    private function asMatomoStores(string $segment): string
    {
        $groups = SegmentReader::read($segment) ?? [];

        if (count($groups) !== 1 || count($groups[0]) !== 1) {
            return $segment;
        }

        ['dimension' => $dimension, 'operator' => $operator, 'value' => $value] = $groups[0][0];

        if ($dimension !== 'userId' || $operator !== '==') {
            return $segment;
        }

        // The two steps of Matomo's `Common::sanitizeString()`. A value that is no UTF-8 comes
        // back empty, and an empty value asks for every visit without a user id.
        $stored = htmlspecialchars(html_entity_decode($value, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');

        if ($stored === '' || $stored === $value) {
            return $segment;
        }

        $either = Segment::where('userId', '==', $value)->orWhere('userId', '==', $stored)->definition();

        // Matomo reads a definition up to a length limit, past anything two spellings of an id it
        // keeps can fill. Cut there, the second condition would name a shorter id, or none.
        return (SegmentReader::read($either)[0][1]['value'] ?? null) === $stored ? $either : $segment;
    }

    /**
     * Find the data subject and reduce the matching rows to {idsite, idvisit}
     * descriptors. Returns null on a failed lookup, [] when nothing matched.
     *
     * The two ends of the API spell the keys differently: `findDataSubjects` answers with
     * Matomo's visit columns, `idSite` and `idVisit`, and `deleteDataSubjects` and
     * `exportDataSubjects` take descriptors keyed `idsite` and `idvisit`. Both spellings are
     * read here, so a row is never dropped for its casing.
     *
     * @return list<array{idsite: int, idvisit: int}>|null
     */
    private function descriptorsFor(string $segment, int|string|null $site): ?array
    {
        $found = $this->findDataSubjects($segment, $site);
        if ($found === null) {
            return null;
        }

        $visits = [];
        foreach ($found as $row) {
            $idSite = $row['idSite'] ?? $row['idsite'] ?? null;
            $idVisit = $row['idVisit'] ?? $row['idvisit'] ?? null;

            if (is_numeric($idSite) && is_numeric($idVisit)) {
                $visits[] = ['idsite' => (int) $idSite, 'idvisit' => (int) $idVisit];
            }
        }

        return $visits;
    }

    /**
     * The segment narrowed to the visits that ended on or after the day $from and before the day
     * $until, each counted in days since 1970-01-01 and null for an open end. Matomo joins with
     * `;` as AND and reads `,` as OR first, so the date conditions hold for the whole segment.
     */
    private function withinDays(string $segment, ?int $from, ?int $until): string
    {
        $conditions = [$segment];

        if ($from !== null) {
            $conditions[] = 'visitEndServerDate>='.gmdate('Y-m-d', $from * self::SECONDS_PER_DAY);
        }

        if ($until !== null) {
            $conditions[] = 'visitEndServerDate<'.gmdate('Y-m-d', $until * self::SECONDS_PER_DAY);
        }

        return implode(';', $conditions);
    }

    /**
     * The day that halves a range, or null for a range of one day, which a date cannot divide.
     * An open start counts from FIRST_DAY, an open end from the day after today.
     */
    private function middleDay(?int $from, ?int $until): ?int
    {
        $start = $from ?? self::FIRST_DAY;
        $end = $until ?? intdiv(Date::now()->getTimestamp(), self::SECONDS_PER_DAY) + 1;

        return $end - $start > 1 ? $start + intdiv($end - $start, 2) : null;
    }

    /**
     * Two exports as one: under each table the rows of the first, then the rows of the second.
     *
     * @param  array<array-key, mixed>  $into
     * @param  array<array-key, mixed>  $export
     * @return array<array-key, mixed>
     */
    private function joined(array $into, array $export): array
    {
        foreach ($export as $table => $rows) {
            $held = $into[$table] ?? null;
            $into[$table] = is_array($held) && is_array($rows) ? array_merge($held, $rows) : $rows;
        }

        return $into;
    }

    /**
     * Matomo's deletion counts for these visits, without the event a public call dispatches.
     *
     * @param  list<array{idsite: int, idvisit: int}>  $visits
     * @return array<string, int>|null
     */
    private function deleteRound(array $visits): ?array
    {
        if ($visits === []) {
            return [];
        }

        $result = $this->call(['method' => 'PrivacyManager.deleteDataSubjects', 'visits' => $visits]);

        return $result === null ? null : $this->intCounts($result);
    }

    /**
     * @param  array<string, int>  $total
     * @param  array<string, int>  $round
     * @return array<string, int>
     */
    private function summed(array $total, array $round): array
    {
        foreach ($round as $key => $value) {
            $total[$key] = ($total[$key] ?? 0) + $value;
        }

        return $total;
    }

    /**
     * @param  array<array-key, mixed>  $result
     * @return array<string, int>
     */
    private function intCounts(array $result): array
    {
        $counts = [];
        foreach ($result as $key => $value) {
            if (is_numeric($value)) {
                $counts[(string) $key] = (int) $value;
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed>|null
     */
    private function call(array $params): ?array
    {
        if (! $this->connection->isConfigured() || $this->connection->token === null) {
            $this->lastError = 'Matomo GDPR tools are not configured (host, site_id and an admin token are required).';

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
            return $this->fail('Matomo GDPR API returned HTTP '.$response->status());
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            return $this->fail('Matomo GDPR API returned a non-JSON response.');
        }

        if (($decoded['result'] ?? null) === 'error') {
            $message = $decoded['message'] ?? null;

            return $this->fail(
                'Matomo GDPR API error: '.(is_string($message) ? $message : 'unknown error'),
                ReportRequestException::errorAnswer('GDPR', $params['method'] ?? null),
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
        $this->reporter->report($previous ?? new ReportRequestException($message), ['stage' => 'gdpr']);

        return null;
    }
}
