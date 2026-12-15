<?php

declare(strict_types=1);

namespace MatomoAnalytics;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use MatomoAnalytics\Annotations\AnnotationsManager;
use MatomoAnalytics\Bots\DefaultBotDetector;
use MatomoAnalytics\Buffer\ArrayHitBuffer;
use MatomoAnalytics\Buffer\BufferManager;
use MatomoAnalytics\Buffer\ConsecutiveFailures;
use MatomoAnalytics\Buffer\DeadLetterStore;
use MatomoAnalytics\Console\AnnotateCommand;
use MatomoAnalytics\Console\FlushCommand;
use MatomoAnalytics\Console\ForgetCommand;
use MatomoAnalytics\Console\InstallCommand;
use MatomoAnalytics\Console\LoadSimCommand;
use MatomoAnalytics\Console\ReplayCommand;
use MatomoAnalytics\Console\ReportCommand;
use MatomoAnalytics\Console\TestConnectionCommand;
use MatomoAnalytics\Console\WorkCommand;
use MatomoAnalytics\Contracts\AnnotationsClient;
use MatomoAnalytics\Contracts\BotDetector;
use MatomoAnalytics\Contracts\GdprClient;
use MatomoAnalytics\Contracts\HitBuffer;
use MatomoAnalytics\Contracts\ReportClient;
use MatomoAnalytics\Contracts\Sender;
use MatomoAnalytics\Contracts\SitesClient;
use MatomoAnalytics\Contracts\Tracker;
use MatomoAnalytics\Contracts\TrackingGate;
use MatomoAnalytics\Contracts\VisitorIdResolver;
use MatomoAnalytics\Gates\DefaultTrackingGate;
use MatomoAnalytics\Http\Middleware\TrackAiChatbots;
use MatomoAnalytics\Http\Middleware\TrackPageViews;
use MatomoAnalytics\Http\Middleware\TrackSiteSearch;
use MatomoAnalytics\Identity\CookielessVisitorId;
use MatomoAnalytics\Privacy\GdprManager;
use MatomoAnalytics\Privacy\UrlRedactor;
use MatomoAnalytics\Reporting\MatomoReports;
use MatomoAnalytics\Reporting\ReportCache;
use MatomoAnalytics\Sites\SitesManager;
use MatomoAnalytics\Support\Config;
use MatomoAnalytics\Support\LanguageFallbackLoader;
use MatomoAnalytics\Support\PruneExpiredCacheKeys;
use MatomoAnalytics\Support\RateLimits;
use MatomoAnalytics\Support\Reporter;
use MatomoAnalytics\Transport\HttpSender;
use Override;

final class MatomoAnalyticsServiceProvider extends ServiceProvider
{
    /** The named rate limiter the Web Vitals route uses — see routes/matomo-analytics.php. */
    public const string WEB_VITALS_LIMITER = 'matomo-analytics-web-vitals';

    /** The named limiter the prefetch page-view beacon throttles on. */
    public const string PREFETCH_BEACON_LIMITER = 'matomo-analytics-prefetch-beacon';

    /** The named limiter the hit beacon throttles on. */
    public const string HIT_BEACON_LIMITER = 'matomo-analytics-hit-beacon';

    /**
     * The sections of the config that are catalogs, as dotted paths from the config key: maps whose
     * keys the host chooses, one entry per plan, per document or per signing key. A key that a
     * published catalog leaves out was removed by the host rather than added by a later release, so
     * the merge takes a published catalog as it stands. A catalog the host never published arrives
     * whole from the default. A package lists such a section here, for example
     * 'matomo-analytics.plans'.
     *
     * @var list<string>
     */
    private const array CATALOG_SECTIONS = [];

    /**
     * Whether the bundled migrations are registered automatically. Disable with
     * self::ignoreMigrations() to publish and manage them in the host app instead
     * (e.g. queue-mode apps that do not use the database batch buffer).
     */
    public static bool $runsMigrations = true;

    /**
     * Applied to each scheduled event before registration. See configureSchedule().
     *
     * @var (callable(Event): void)|null
     */
    private static $scheduleCallback;

    public static function ignoreMigrations(): void
    {
        self::$runsMigrations = false;
    }

    /**
     * A consumer's hook on each scheduled event, applied before it is registered.
     *
     * Without it the output of both commands goes to /dev/null and nothing can change that.
     * Laravel's `CommandBuilder` redirects to `$event->output` in `buildForegroundCommand()`
     * and `buildBackgroundCommand()`, so the diagnosis `matomo:flush` prints is discarded on
     * the scheduled path in both modes — `schedule.run_in_background` buys back the exit code,
     * not the message. And because this package registers the two events itself, every seam
     * Laravel offers for a scheduled task was out of reach for exactly these two:
     * `sendOutputTo()`, `emailOutputOnFailure()`, `onFailure()`, `pingOnFailure()`.
     *
     * A callback rather than a config key, because what belongs here is a file path, a webhook,
     * a Slack ping or a monitor heartbeat, and none of those is a string in a config file. Same
     * shape as `ignoreMigrations()` above, which is the seam this package already uses.
     *
     * @param  (callable(Event): void)|null  $callback  Null clears it.
     */
    public static function configureSchedule(?callable $callback): void
    {
        self::$scheduleCallback = $callback;
    }

    #[Override]
    public function register(): void
    {
        $this->mergeConfigRecursivelyFrom(__DIR__.'/../config/matomo-analytics.php', 'matomo-analytics');

        // A regional locale reads this package's catalog of its language, `pt-BR` from `pt`, in this package's
        // namespace only. Registered here so it wraps the loader before the translator is built from it.
        $this->app->extend('translation.loader', static fn (Loader $loader): Loader => new LanguageFallbackLoader($loader, 'matomo-analytics'));

        $this->app->singleton(Connection::class, static fn (): Connection => Connection::fromConfig());
        $this->app->singleton(Reporter::class);
        $this->app->singleton(UrlRedactor::class);
        $this->app->singleton(PayloadBuilder::class);
        $this->app->singleton(VisitorIdResolver::class, CookielessVisitorId::class);
        $this->app->singleton(BotDetector::class, DefaultBotDetector::class);
        $this->app->singleton(TrackingGate::class, DefaultTrackingGate::class);
        $this->app->singleton(Sender::class, HttpSender::class);
        // Scoped, not singleton: the array driver holds hits in memory, so under Octane it must
        // reset between requests (a long-lived worker would otherwise carry hits across requests).
        // Scoped behaves exactly like a singleton within a classic request lifecycle.
        $this->app->scoped(ArrayHitBuffer::class);
        $this->app->singleton(DeadLetterStore::class);
        // Also scoped now, for the same reason one line down: `reset()` remembers whether it
        // has already cleared the counter in this run, and that memo must not outlive the run.
        // An instance kept across Octane requests would skip the delete that clears what a
        // previous request left, and only the TTL would ever clear it again.
        $this->app->scoped(ConsecutiveFailures::class);
        $this->app->scoped(HitBuffer::class, static fn (): HitBuffer => App::make(BufferManager::class)->driver());
        $this->app->scoped(Tracker::class, TrackManager::class);

        // Scoped, not singleton, and that became load-bearing when `version()` grew a memo.
        // The cache-key version is per-request state: another process can retire it at any
        // time, so an instance that survives into the next request would go on building keys
        // against a version that is no longer current and read its own stale entries back.
        // Outside Octane `scoped` behaves exactly as `singleton` did.
        $this->app->scoped(ReportCache::class);
        $this->app->scoped(ReportClient::class, MatomoReports::class);
        $this->app->scoped(GdprClient::class, GdprManager::class);
        $this->app->scoped(AnnotationsClient::class, AnnotationsManager::class);
        $this->app->scoped(SitesClient::class, SitesManager::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'matomo-analytics');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'matomo-analytics');
        // In the provider rather than the routes file, which `route:cache` never executes while the
        // compiled routes still carry `throttle:` with these names.
        $this->app->make(RateLimits::class)->define();
        $this->loadRoutesFrom(__DIR__.'/../routes/matomo-analytics.php');

        if (self::$runsMigrations) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        $this->commands([AnnotateCommand::class, FlushCommand::class, ForgetCommand::class, InstallCommand::class, LoadSimCommand::class, ReplayCommand::class, ReportCommand::class, TestConnectionCommand::class, WorkCommand::class]);

        // The opt-out and consent cookies matomo.js writes are plain text, and `EncryptCookies`
        // turns a cookie it cannot decrypt into null before the tracking gate could read it.
        EncryptCookies::except([DefaultTrackingGate::MATOMO_OPT_OUT_COOKIE, DefaultTrackingGate::MATOMO_CONSENT_COOKIE]);

        $this->registerMiddleware();
        $this->registerBladeDirectives();
        $this->registerScheduledFlush();
        $this->registerScheduledDeadLetterPrune();
        $this->handTheStoresToThePruner();
        $this->registerTerminatingFlush();

        if ($this->app->runningInConsole()) {
            $this->registerPublishing();
        }
    }

    private function registerMiddleware(): void
    {
        Route::aliasMiddleware('matomo.track', TrackPageViews::class);
        Route::aliasMiddleware('matomo.search', TrackSiteSearch::class);
        Route::aliasMiddleware('matomo.chatbots', TrackAiChatbots::class);

        if (Config::bool('matomo-analytics.middleware.auto', false)) {
            Route::pushMiddlewareToGroup('web', TrackPageViews::class);
        }

        if (Config::bool('matomo-analytics.ai_chatbots.auto', false)) {
            Route::pushMiddlewareToGroup('web', TrackAiChatbots::class);
        }
    }

    private function registerBladeDirectives(): void
    {
        // Every class in the emitted PHP is fully qualified, `App` included, and that
        // is not style. A directive's return value is written into the host
        // application's compiled view — a plain PHP file in the global namespace, where
        // this file's `use` statements do not reach. A bare `App` there resolves only
        // through the `App` class alias, which an application is free not to register;
        // the Snippet class was already written out in full, so the two halves of the
        // same string disagreed about whether that could be relied on.
        //
        // It arrived with the move off Foundation helpers: `app()` is a global function
        // and needs no alias, `App::make()` does. Trading one for the other inside
        // generated code moves the dependency from the package into the consumer's
        // configuration, where this package cannot see it fail.
        $resolve = '\\Illuminate\\Support\\Facades\\App::make(\\MatomoAnalytics\\View\\Snippet::class)';

        Blade::directive('matomoScript', static fn (string $expression): string => "<?php echo {$resolve}->script({$expression}); ?>");
        // For placing the no-JS pixel inside <body>, where an <img> is legal — see
        // Snippet::noscript(). Opt-in: script() still emits it by default.
        Blade::directive('matomoNoscript', static fn (): string => "<?php echo {$resolve}->noscript(); ?>");
        Blade::directive('matomoOptOut', static fn (string $expression): string => "<?php echo {$resolve}->optOut({$expression}); ?>");
        Blade::directive('matomoWebVitals', static fn (string $expression): string => "<?php echo {$resolve}->webVitals({$expression}); ?>");
        // Takes a nonce like the others, because it renders an inline script and a consumer
        // running a strict CSP has to be able to name it.
        Blade::directive('matomoPrefetchPageView', static fn (string $expression): string => "<?php echo {$resolve}->prefetchPageView({$expression}); ?>");
        Blade::directive('matomoHitBeacon', static fn (string $expression): string => "<?php echo {$resolve}->hitBeacon({$expression}); ?>");
    }

    private function registerScheduledFlush(): void
    {
        if (Config::string('matomo-analytics.mode', 'queue') !== 'batch') {
            return;
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            // Bound the overlap lock to the run cadence: a hard-killed (SIGKILL/OOM)
            // flush must not hold the mutex for the framework default of 1440 minutes
            // (24h), which would silently stall the every-minute drain for a full day.
            // In the background by default, because this runs inside the consumer's scheduler.
            // Without it Laravel's Event::run() calls finish() synchronously, so `schedule:run`
            // waits for the flush, and a flush waits on Matomo. A slow or unreachable instance
            // would hold up every other scheduled task in that minute, in an application that
            // installed this package to have analytics rather than a queue of its own.
            //
            // The cost: from Laravel 12.11 on, ScheduleRunCommand raises a non-zero exit only
            // for a foreground event, which dispatches ScheduledTaskFailed and reaches the
            // exception handler. A background event does neither, and before 12.11 a
            // foreground one does not either. `matomo:flush` reports its state through the
            // consecutive-failure counter and the TrackingFailed / HitsDeadLettered events in
            // every case, and onFailure() attached through configureSchedule() sees a failed
            // run on every supported version in either mode.
            //
            // It is a switch, because that cost is the consumer's to weigh rather than ours to
            // impose.
            self::scheduled($schedule->command('matomo:flush')->everyMinute())->withoutOverlapping(10);
        });
    }

    /**
     * Delete dead letters past the retention window, once a day.
     *
     * Not gated on `mode === 'batch'`, unlike the flush above, and that is the easy mistake
     * here: a batch is dead-lettered from both delivery modes — `SendHitsJob` parks an
     * exhausted batch in queue mode, the flusher does it in batch mode — so a prune that
     * only registered for batch would leave the queue-mode table growing exactly as it does
     * today.
     */
    private function registerScheduledDeadLetterPrune(): void
    {
        if (! Config::bool('matomo-analytics.batch.dead_letter.enabled', true)) {
            return;
        }

        // The fallback is 30 because the shipped config says 30, and those two have to
        // agree — a test enforces it, and it caught this line reading 0.
        // The reason is not tidiness: a consumer whose published config predates this key,
        // or who trimmed it, would silently get the opposite behavior from the one the file
        // they are reading describes, with nothing to notice it by.
        //
        // "Keep forever" is therefore 0, not null — the same convention this package already
        // uses for --max-runs, --max-time and --memory, where 0 means "no limit". A null or
        // unparsable value reads as absent and gets the shipped default, which is exactly
        // what the parity rule asks for.
        $days = Config::int('matomo-analytics.batch.dead_letter.retention_days', 30);
        if ($days < 1) {
            return;
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) use ($days): void {
            self::scheduled(
                $schedule->command('matomo:replay', ['--prune-older-than' => (string) $days])->daily()
            )->withoutOverlapping(10);
        });
    }

    /**
     * Apply the consumer's background preference to a scheduled event.
     *
     * One place rather than two call sites, so the two commands cannot drift apart on the
     * setting. `schedule.run_in_background` sits at the top level rather than under `batch`:
     * the prune is deliberately not gated on batch mode (a batch is dead-lettered from both
     * delivery modes), so filing its knob under `batch` would repeat the mistake the comment
     * above that registration warns about.
     */
    private static function scheduled(Event $event): Event
    {
        $event = Config::bool('matomo-analytics.schedule.run_in_background', true)
            ? $event->runInBackground()
            : $event;

        // One server per tick, for both commands and in this one place. The scheduler fires on every
        // application server, and withoutOverlapping() does not stop that: its lock is released the moment
        // a run finishes, so a flush done on one node let the next node flush the same buffer in the same
        // minute, and the daily prune ran once per node. onOneServer() takes a lock per event and tick.
        // That lock needs a cache store shared between the servers; on `file` or `array` every server takes
        // its own and nothing reports it, which the commands reference says.
        $event->onOneServer();

        // Last, so a consumer's callback can override anything decided above it — including
        // the background preference. It is their scheduler; the package's defaults are a
        // starting point, and a seam that cannot reach the setting next to it is half a seam.
        if (self::$scheduleCallback !== null) {
            (self::$scheduleCallback)($event);
        }

        return $event;
    }

    /**
     * Name the store and the prefix of the reports, and the store of the failure count, to the pruner
     * of expired cache keys.
     *
     * The reports are cached in the store `reporting.cache.store` names, which can be one beside the
     * default store, and under `reporting.cache.prefix`, which can lie outside `matomo-analytics:`. The
     * count of consecutive failed flushes lives under `matomo-analytics:` in the store
     * `cache.state_store` names, which can be one beside the default store as well. The pruner reads
     * both stores and the prefix, so an expired entry goes there as it goes in the default store. All
     * three are read when the pruner is resolved, by the scheduler or by a host's own call, so a value
     * the host sets after the boot counts.
     */
    private function handTheStoresToThePruner(): void
    {
        $this->app->when(PruneExpiredCacheKeys::class)->needs('$also')->give(static fn (): array => [
            [
                'store' => Config::nullableString('matomo-analytics.reporting.cache.store'),
                'keys' => [Config::string('matomo-analytics.reporting.cache.prefix', 'matomo-analytics:report').':'],
            ],
            [
                'store' => Config::nullableString('matomo-analytics.cache.state_store'),
                'keys' => ['matomo-analytics:'],
            ],
        ]);
    }

    /**
     * Hand the collected hits off at the end of each unit of work.
     *
     * The callback asks the container it is called in, not the one this provider booted in.
     * Octane clones the application for every request and terminates the clone, and the scoped
     * Tracker that collected the request's hits lives only there. A callback asking `$this->app`
     * found nothing resolved on the original and flushed nothing, so in the default `queue`
     * mode no server-side hit left an Octane worker. `Application::terminate()` runs its
     * callbacks through `call()`, which injects the container being terminated.
     *
     * A queue worker does not terminate between jobs, and it forgets scoped instances before
     * each one, so a job's hits went with its Tracker and only the last job's reached the end of
     * the process. A job hands its hits off as it finishes, processed or failed. A SyncJob is
     * left out: it runs inside a request, whose own termination hands off, and a flush there
     * would put the dispatch back on the request path.
     */
    private function registerTerminatingFlush(): void
    {
        $this->app->terminating(static function (Container $app): void {
            self::flushTracker($app);
        });

        $app = $this->app;

        $app->make(Dispatcher::class)->listen(
            [JobProcessed::class, JobExceptionOccurred::class],
            static function (JobProcessed|JobExceptionOccurred $event) use ($app): void {
                if (! $event->job instanceof SyncJob) {
                    self::flushTracker($app);
                }
            },
        );
    }

    private static function flushTracker(Container $app): void
    {
        if ($app->resolved(Tracker::class)) {
            /** @var Tracker $tracker */
            $tracker = $app->make(Tracker::class);
            $tracker->flush();
        }
    }

    private function registerPublishing(): void
    {
        // Resolve publish targets through the Application contract's path methods
        // (available via illuminate/contracts), not the config_path()/database_path()/
        // resource_path()/lang_path() global helpers. Those are Foundation helpers,
        // shipped only with laravel/framework — which this lean package does not
        // require — so the helper form would freeze a wrong dependency contract and
        // fatal in a non-Foundation host. The method form is behavior-identical.
        //
        // Each group carries the bare 'matomo-analytics' umbrella tag on top of its
        // specific one, so `vendor:publish --tag=matomo-analytics` publishes every
        // resource at once — the tag convention Laravel's official package skeleton
        // establishes.
        $this->publishes([
            __DIR__.'/../config/matomo-analytics.php' => $this->app->configPath('matomo-analytics.php'),
        ], ['matomo-analytics', 'matomo-analytics-config']);

        // publishesMigrations(), not publishes(): when the host sets
        // `database.migrations.update_date_on_publish`, the default of Laravel's application
        // skeleton since 11, it rewrites the bundled 0001_01_01_000000 ordering prefix to the
        // publish date, so a published migration sorts after the host's own migrations.
        // Without the setting the files keep their shipped names.
        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
        ], ['matomo-analytics', 'matomo-analytics-migrations']);

        $this->publishes([
            __DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/matomo-analytics'),
        ], ['matomo-analytics', 'matomo-analytics-views']);

        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/matomo-analytics'),
        ], ['matomo-analytics', 'matomo-analytics-lang']);
    }

    /**
     * Merge the shipped config into the app's, recursing into nested sections.
     *
     * The framework's own `mergeConfigFrom` is a flat `array_merge`, which replaces a
     * top-level key wholesale. This config is nested several levels deep and is read that
     * way everywhere, so for anyone who published `config/matomo-analytics.php` the flat
     * merge froze every section at the shape it had on publication day. A subkey added by
     * a later release did not fall back to its default — it was absent, and the
     * readers that hurt most took no default at all: `Config::stringList()` answered `[]`
     * until it learned to fall back to the shipped file.
     *
     * What that meant in practice, and why this is not cosmetic:
     *
     *   - `privacy.redact.query_params` / `.keys` — URL redaction silently off, entirely
     *   - `spa.adapters` — a config older than the `spa` block got no adapter
     *   - `bots.allow` / `bots.deny`, `web_vitals.metrics` — empty rather than defaulted
     *
     * The obvious framework alternative is a trap: `replaceConfigRecursivelyFrom` uses
     * `array_replace_recursive`, which merges lists by index. That would resurrect
     * entries an operator deliberately deleted from `bots.deny` or from the redaction
     * list — turning a privacy setting back on behind their back. So the recursion here
     * is list-aware, and the rule it encodes is:
     *
     *   a map is a namespace, and gets merged · a list is a value, and is taken whole
     *
     * The app always wins on a scalar; recursion only ever adds what the app's file never
     * mentioned. Pattern adopted from WireKit's `mergeConfigRecursivelyFrom`, which fixed
     * the identical defect in its v2.18.0 for the identical reason.
     *
     * Recursion stops at a catalog as well, a section named in CATALOG_SECTIONS. Its keys are the
     * host's, so a key missing from the published catalog is one the host removed, and laying the
     * default under it would hand that entry back.
     *
     * A host with a cached config is not merged at runtime: the cache already holds the merge
     * `config:cache` did when it ran. A key a later release adds is missing from it until the host
     * caches again, so a package that reads a nested key needs its read-site fallback to agree with
     * the shipped default.
     */
    private function mergeConfigRecursivelyFrom(string $path, string $key): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $shipped = require $path;

        $repository = $this->app->make(Repository::class);
        $existing = $repository->get($key);

        // Both sides are read off disk / out of the container, so neither is provably
        // string-keyed here — a config array is just an array. The recursion below is
        // written for exactly that: it asks whether a value is a list, never whether a
        // key is a string.
        $repository->set($key, $this->mergeConfigSections(
            is_array($shipped) ? $shipped : [],
            is_array($existing) ? $existing : [],
            $key.'.',
            self::CATALOG_SECTIONS,
        ));
    }

    /**
     * @param  array<array-key, mixed>  $shipped
     * @param  array<array-key, mixed>  $published
     * @param  string  $path  the dotted path of the two maps, so a catalog is recognized at any depth
     * @param  list<string>  $catalogs  the dotted paths of the catalogs, which the merge takes as published
     * @return array<array-key, mixed>
     */
    private function mergeConfigSections(array $shipped, array $published, string $path = '', array $catalogs = []): array
    {
        foreach ($shipped as $key => $value) {
            if (! array_key_exists($key, $published)) {
                $published[$key] = $value;

                continue;
            }

            // Recurse only where both sides are maps and the section is no catalog. If either is a
            // list, or the published value is a scalar or an explicit null, what the host wrote
            // stands. An explicit null is a value like any other here, which keeps "write => null
            // to switch this off" working exactly as a shipped config file describes it.
            if (is_array($value) && is_array($published[$key]) && ! array_is_list($value) && ! array_is_list($published[$key]) && ! in_array($path.$key, $catalogs, true)) {
                $published[$key] = $this->mergeConfigSections($value, $published[$key], $path.$key.'.', $catalogs);
            }
        }

        return $published;
    }
}
