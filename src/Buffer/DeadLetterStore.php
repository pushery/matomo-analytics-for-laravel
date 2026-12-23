<?php

declare(strict_types=1);

namespace MatomoAnalytics\Buffer;

use Generator;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use MatomoAnalytics\Support\Config;
use MatomoAnalytics\Support\TableLookup;

/**
 * The dead-letter queue: batches that exhausted delivery are parked here (as JSONL)
 * with their attempt count and last error, rather than being lost or retried
 * forever. `matomo:replay` reads them back into the live buffer.
 */
final class DeadLetterStore
{
    /**
     * Rows deleted per step by the retention prune. Large enough that an ordinary prune is
     * one or two statements, small enough that no single one holds the table for long.
     */
    private const int PRUNE_CHUNK = 500;

    /**
     * Park a batch, and say whether it landed.
     *
     * The return value is the point. `pruneOlderThan()` has always tolerated a missing
     * table, and for a long time it was the only method here that did — so an installation
     * that suppresses the package migrations got a clean nightly prune and an "Undefined
     * table" out of the delivery path, which is the half that matters. Both callers park a
     * batch they are about to stop retrying, so a write that cannot happen must be
     * answerable rather than fatal: the caller then chooses the honest fallback (the queue
     * path fails the job into `failed_jobs`, the flusher leaves the batch claimed) instead
     * of losing the hits to an exception nobody expected.
     *
     * @param  list<array<string, scalar>>  $payloads
     * @return bool true when a row was written; false when there is no table to write to
     */
    public function record(array $payloads, int $attempts, string $error): bool
    {
        if ($payloads === []) {
            return false;
        }

        if (! $this->tableExists()) {
            return false;
        }

        DB::table($this->table())->insert([
            'payloads' => implode("\n", array_map(Json::encode(...), $payloads)),
            'hits' => count($payloads),
            'attempts' => $attempts,
            'error' => $error,
            'failed_at' => Date::now(),
        ]);

        return true;
    }

    public function count(): int
    {
        if (! $this->tableExists()) {
            return 0;
        }

        return DB::table($this->table())->count();
    }

    /**
     * Metadata for the most recently dead-lettered batches (for `matomo:replay --list`).
     *
     * @return list<array{id: int, hits: int, attempts: int, error: string, failed_at: string}>
     */
    public function recent(int $limit): array
    {
        if (! $this->tableExists()) {
            return [];
        }

        $rows = DB::table($this->table())->orderByDesc('id')->limit(max(1, $limit))->get();

        $entries = [];
        foreach ($rows as $row) {
            $entries[] = [
                'id' => is_numeric($row->id ?? null) ? (int) $row->id : 0, // @pest-mutate-ignore: DecrementInteger,IncrementInteger,RemoveIntegerCast
                'hits' => is_numeric($row->hits ?? null) ? (int) $row->hits : 0, // @pest-mutate-ignore: DecrementInteger,IncrementInteger,RemoveIntegerCast
                'attempts' => is_numeric($row->attempts ?? null) ? (int) $row->attempts : 0, // @pest-mutate-ignore: DecrementInteger,IncrementInteger,RemoveIntegerCast
                'error' => is_string($row->error ?? null) ? $row->error : '',
                'failed_at' => is_string($row->failed_at ?? null) ? $row->failed_at : '',
            ];
        }

        return $entries;
    }

    /**
     * Walk up to $limit parked batches (null = all), decoded back into payloads.
     *
     * A generator, not an array, and the difference is measured rather than stylistic.
     * `->get()` over the whole table materialized every row and its decoded payload tree
     * at once: with a realistic Matomo payload (493 bytes of JSON, 50 payloads to a row,
     * so 24 KB on disk) a decoded row costs about 86 KB in PHP, and the raw result set
     * stays alive alongside it. Two thousand rows — an ordinary backlog after one outage
     * — came to roughly 168 MB before the first hit was replayed.
     *
     * `matomo:replay` already deletes each entry the moment its payloads are buffered, so
     * streaming changes nothing about the crash semantics: it only stops the command from
     * holding rows it has already finished with.
     *
     * Only the rows parked when the read begins. A replayed batch that fails again at once,
     * inline on a sync queue connection, is parked under a new and higher id, and reading on
     * into it would replay it again in the same run, as often as it failed.
     *
     * @return Generator<int, array{id: int, payloads: list<array<string, scalar>>}>
     */
    public function take(?int $limit = null): Generator
    {
        if (! $this->tableExists()) {
            return;
        }

        $remaining = $limit === null ? null : max(0, $limit);
        if ($remaining === 0) {
            return;
        }

        $last = DB::table($this->table())->max('id');

        if (! is_numeric($last)) {
            return;
        }

        foreach (DB::table($this->table())->where('id', '<=', (int) $last)->orderBy('id')->lazyById() as $row) {
            $raw = is_string($row->payloads ?? null) ? $row->payloads : ''; // @pest-mutate-ignore: EmptyStringToNotEmpty

            yield [
                'id' => is_numeric($row->id ?? null) ? (int) $row->id : 0, // @pest-mutate-ignore: DecrementInteger,IncrementInteger,RemoveIntegerCast
                'payloads' => Json::decodeAll(explode("\n", $raw)),
            ];

            if ($remaining !== null && --$remaining === 0) {
                return;
            }
        }
    }

    /**
     * @param  list<int>  $ids
     */
    public function delete(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        if (! $this->tableExists()) {
            return;
        }

        DB::table($this->table())->whereIn('id', $ids)->delete();
    }

    /**
     * Delete entries that failed longer ago than $days, and report how many went.
     *
     * Filters on `failed_at`, which is why the column finally carries an index — the
     * original migration left it deliberately unindexed and said so: "it earns one the day
     * something filters on age (a retention window)". This is that day.
     *
     * A row whose `failed_at` is NULL is never pruned, and that comes from SQL rather than
     * from a clause here: `NULL < x` evaluates to unknown, not TRUE, so such a row never
     * matches. An explicit `whereNotNull()` would change nothing about which rows go, and it
     * would read like a safeguard the query depends on, so there is none.
     *
     * The guarantee is worth keeping tested even though it is the database's: a later rewrite
     * that coalesces the column, or filters the other way round, would start deleting rows
     * whose age nobody established. A test holds that a dead letter whose `failed_at` is unknown
     * is never deleted.
     */
    public function pruneOlderThan(int $days): int
    {
        // A missing table is nothing to clean up, not an error. An installation can suppress
        // the package migrations (`ignoreMigrations()`) or switch the store off entirely, and
        // the daily prune then ran against a table that was never created — throwing
        // "Undefined table" into the application's error dashboard every night.
        //
        // A cleanup command that fails on the absence of the thing it cleans up has no state
        // to report.
        if (! TableLookup::exists($this->table())) {
            return 0;
        }

        // Deleted in steps, and over the primary key rather than with `DELETE ... LIMIT`,
        // which PostgreSQL does not have. One unbounded statement held a lock on the whole
        // table for as long as it took — and each row here carries a `longText` holding an
        // entire batch, so "as long as it took" scales with the outage that filled it. On
        // Postgres it also leaves the dead tuples behind until autovacuum catches up.
        //
        // The cutoff is computed once, before the loop. Recomputing `now()` per step would
        // widen the window slightly on every pass, so a long prune would delete rows that
        // were not old enough when it started.
        $cutoff = Date::now()->subDays($days);
        $deleted = 0;

        do {
            $ids = DB::table($this->table())
                ->where('failed_at', '<', $cutoff)
                ->orderBy('id')
                ->limit(self::PRUNE_CHUNK)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted += DB::table($this->table())->whereIn('id', $ids)->delete();
        } while (count($ids) === self::PRUNE_CHUNK);

        return $deleted;
    }

    /**
     * Count the dead letters that failed more than the given number of days ago.
     *
     * The column and the comparison are those of `pruneOlderThan()`, so a row counted here is
     * one that prune deletes, and a row without a failure time is counted by neither.
     */
    public function countOlderThan(int $days): int
    {
        if (! $this->tableExists()) {
            return 0;
        }

        return DB::table($this->table())
            ->where('failed_at', '<', Date::now()->subDays($days))
            ->count();
    }

    public function purge(): int
    {
        if (! $this->tableExists()) {
            return 0;
        }

        $count = $this->count();
        DB::table($this->table())->delete();

        return $count;
    }

    /**
     * Whether the dead-letter table is actually there.
     *
     * An installation can suppress the package migrations with `ignoreMigrations()`, or
     * copy them and never run the copies. Every read and write here goes through this, so the
     * store behaves like an empty one instead of throwing out of whichever code path
     * happens to touch it first.
     */
    private function tableExists(): bool
    {
        return TableLookup::exists($this->table());
    }

    private function table(): string
    {
        return Config::string('matomo-analytics.batch.dead_letter.table', 'matomo_dead_letters');
    }
}
