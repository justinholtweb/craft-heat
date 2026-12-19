<?php

namespace justinholtweb\heat\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use craft\queue\QueueInterface;
use DateTimeImmutable;
use justinholtweb\heat\measure\Aggregate;
use justinholtweb\heat\measure\drivers\BinaryDriver;
use justinholtweb\heat\measure\drivers\Driver;
use justinholtweb\heat\measure\drivers\HeatLoadUnavailable;
use justinholtweb\heat\measure\drivers\PhpDriver;
use justinholtweb\heat\measure\Meter;
use justinholtweb\heat\measure\PassLog;
use justinholtweb\heat\measure\Plan;
use justinholtweb\heat\measure\TestUser;
use justinholtweb\heat\measure\WorkProbe;
use justinholtweb\heat\models\Measurement;
use justinholtweb\heat\models\MeasurementRun;
use justinholtweb\heat\models\Presets;
use justinholtweb\heat\models\ScenarioCost;
use justinholtweb\heat\models\Settings;
use justinholtweb\heat\Plugin;
use justinholtweb\heat\web\Probe;
use Throwable;

/**
 * The measurement pass: what a request on this site actually costs.
 *
 * **This is not a load test, and the distinction is the whole design.** The capacity model needs
 * *service demand* — how long one request occupies a worker with nothing else in the way — and then
 * does the extrapolation itself, rigorously. Measuring under load would give a number contaminated
 * by queueing, which the model would then queue a second time; and a load generator running on the
 * machine it is testing competes for the very workers it is trying to count. So requests go out one
 * at a time, a few dozen in total, and the site never notices. A pass is safe to run on production
 * in a way a load test never is, which matters, because production is the only machine whose answer
 * anybody wanted.
 *
 * What it does measure, per scenario: wall time, real CPU time, database time and query count, peak
 * memory, and whether anything on the origin ran at all. Split across two passes because the query
 * profiler is not free — see {@see Aggregate}.
 *
 * **Deciding and sending are separate.** Everything that decides — which pages, how many samples,
 * the signed tokens, the throwaway account, and afterwards the arithmetic — happens here, and is
 * written down as a {@see Plan}. Sending the requests is a driver's job: the built-in Guzzle client
 * ({@see PhpDriver}) or the `heat-load` binary ({@see BinaryDriver}). Both report back through the
 * same events, read by the same {@see PassLog}, so they produce the same measurements — and the
 * binary can be handed a plan and run from another machine entirely, which is the honest place for
 * a client to be.
 */
class Measure extends Component
{
    /** Scenarios measured over HTTP, in the order they run. */
    public const HTTP_SCENARIOS = [
        Presets::SCENARIO_ANON_UNCACHED,
        Presets::SCENARIO_ANON_CACHED,
        Presets::SCENARIO_USER,
    ];

    /** Endpoint used to price a Craft request that does nothing else. */
    public const FLOOR_PATH = 'actions/users/session-info';

    /** User agent the built-in client sends. */
    public const USER_AGENT_PHP = 'Heat/5.0 (+capacity measurement)';

    /** User agent `heat-load` is told to send, so a log line says which client it came from. */
    public const USER_AGENT_HEAT_LOAD = 'Heat/5.0 (+capacity measurement; heat-load)';

    /** Cache key for the plans handed out for remote runs and not yet ingested. */
    public const PLANS_CACHE_KEY = 'heat:plans';

    /** What each phase is doing, for progress output. */
    private const PHASE_MESSAGES = [
        PassLog::FLOOR => 'Pricing a bare Craft request',
        Presets::SCENARIO_ANON_UNCACHED => 'Measuring pages Craft has to render',
        Presets::SCENARIO_ANON_CACHED => 'Measuring pages as a visitor gets them',
        Presets::SCENARIO_USER => 'Measuring the same pages signed in',
    ];

    /** Said whenever the built-in client is used, because it is the one thing it does worse. */
    private const PHP_CLIENT_CAVEAT = 'Run from a queue job on the web runner, that client occupies one of the PHP workers being counted — a small distortion over a few dozen requests, and one heat-load does not have.';

    private float $startedAt = 0.0;

    /** @var list<string> */
    private array $notes = [];

    /** @var list<string> */
    private array $skipped = [];

    /** Which client sent the pass, and why that one. Kept apart so a fallback can replace it. */
    private ?string $clientNote = null;

    /**
     * Runs a pass and returns everything it found.
     *
     * @param callable(string, string): void|null $progress Called with (scenario, message).
     * @param string|null $loadGenerator `auto`, `binary` or `php`; null uses the setting.
     */
    public function run(?callable $progress = null, ?string $loadGenerator = null): MeasurementRun
    {
        $settings = $this->settings();

        $this->startedAt = microtime(true);
        $this->notes = [];
        $this->skipped = [];
        $this->clientNote = null;

        $this->guardEnvironment();
        $this->noteEnvironment();
        $this->purgeOrphans();

        $pages = $this->pages();
        $mode = $loadGenerator ?? $settings->loadGenerator;

        // Chosen before anything is created, so a `binary` setting that cannot be honoured fails
        // the pass without leaving a throwaway account to clean up.
        $driver = $this->driver($mode, $settings);

        $account = null;
        $log = null;
        $hasFloor = false;

        // The tokens must outlive the whole pass, not just its first request — and the account
        // expires with them, so the window that bounds one bounds the other.
        $expiresAt = time() + max(Probe::TTL_SECONDS, $settings->maxRunSeconds + BinaryDriver::GRACE_SECONDS + 60);

        try {
            $account = $this->throwawayAccount($expiresAt);

            $plan = $this->buildPlan(
                $pages,
                $account,
                $expiresAt,
                $driver instanceof BinaryDriver ? self::USER_AGENT_HEAT_LOAD : self::USER_AGENT_PHP,
            );

            $hasFloor = $this->hasPhase($plan, PassLog::FLOOR);
            $log = new PassLog($plan->limits());

            try {
                $this->execute($driver, $plan, $log, $progress);
            } catch (HeatLoadUnavailable $e) {
                if ($mode !== Settings::LOAD_GENERATOR_AUTO || $log->started) {
                    throw new \RuntimeException('heat-load could not run the pass. ' . $e->getMessage(), 0, $e);
                }

                $this->clientNote = sprintf(
                    'Sent by the built-in PHP client, because heat-load was found but would not run: %s %s',
                    rtrim($e->getMessage(), '.') . '.',
                    self::PHP_CLIENT_CAVEAT,
                );

                $driver = new PhpDriver();
                $log = new PassLog($plan->limits());
                $this->execute($driver, $plan, $log, $progress);
            }
        } catch (\RuntimeException $e) {
            if ($log === null || !$log->started) {
                throw $e;
            }

            $this->notes[] = 'The pass stopped early: ' . $e->getMessage();
        } catch (Throwable $e) {
            if ($log === null) {
                throw $e;
            }

            $this->notes[] = 'The pass stopped early: ' . $e->getMessage();
        } finally {
            $account?->destroy();
        }

        $floor = $this->floorFrom($log, $hasFloor);
        $work = [];

        try {
            $work = $this->measureWork($floor, $settings, $progress);
        } catch (Throwable $e) {
            $this->notes[] = 'The pass stopped early: ' . $e->getMessage();
        }

        return $this->assemble($log, $work, $floor, $driver->name(), microtime(true) - $this->startedAt);
    }

    /**
     * Writes a plan for `heat-load` to run from somewhere else.
     *
     * The throwaway account is created now, and expires with the plan and its tokens: its expiry is
     * written into its username, sign-in is refused after it, and a delayed queue job (or, failing
     * that, garbage collection) deletes it shortly after. Ingesting the results deletes it sooner.
     * The plan is remembered — its ID, expiry and account — for exactly as long as it is valid, so
     * results can only be ingested for a plan this installation issued; nothing about the account's
     * lifetime depends on that memory, which lives in the cache.
     *
     * @return array{plan: Plan, warnings: list<string>}
     */
    public function plan(int $ttlSeconds = Probe::TTL_SECONDS): array
    {
        $this->notes = [];
        $this->skipped = [];

        $this->guardEnvironment();
        $this->purgeOrphans();

        $ttlSeconds = max(60, min(Plan::MAX_TTL_SECONDS, $ttlSeconds));
        $pages = $this->pages();
        $expiresAt = time() + $ttlSeconds;
        $account = $this->throwawayAccount($expiresAt);

        try {
            $plan = $this->buildPlan($pages, $account, $expiresAt, self::USER_AGENT_HEAT_LOAD);
            $this->rememberPlan($plan, $account?->username);
        } catch (Throwable $e) {
            $account?->destroy();

            throw $e;
        }

        return ['plan' => $plan, 'warnings' => array_merge($this->notes, $this->skipped)];
    }

    /**
     * Turns results from a remote `heat-load` run back into a measurement, exactly as a local pass
     * would have: the same parsing, the same work probes, the same assembly.
     *
     * @param iterable<string> $lines JSON Lines, as `heat-load run` wrote them.
     * @param callable(string, string): void|null $progress
     */
    public function ingest(iterable $lines, ?callable $progress = null): MeasurementRun
    {
        $settings = $this->settings();

        $this->startedAt = microtime(true);
        $this->notes = [];
        $this->skipped = [];
        $this->clientNote = null;

        $this->guardEnvironment();

        $log = new PassLog([
            'maxRequests' => $settings->maxRequests,
            'maxRunSeconds' => $settings->maxRunSeconds,
            'abortErrorRate' => $settings->abortErrorRate,
        ]);

        $number = 0;

        foreach ($lines as $line) {
            $number++;

            try {
                $log->consumeLine($line);
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException(sprintf('Line %d of the results: %s', $number, $e->getMessage()), 0, $e);
            }
        }

        if ($log->planId === null) {
            throw new \InvalidArgumentException('These results have no start line, so there is no way to tell which plan they belong to.');
        }

        $issued = $this->issuedPlan($log->planId);

        if ($issued === null) {
            throw new \InvalidArgumentException(sprintf(
                'This site did not issue plan %s, or it has expired or already been ingested. Results are only accepted for a plan this site wrote, while it is valid. Write a new one with `craft heat/measure/plan`.',
                $log->planId,
            ));
        }

        try {
            $this->clientNote = sprintf('Measured by %s from plan %s, run remotely and ingested here.', self::clientName($log), $log->planId);

            if (!$log->ended) {
                $this->notes[] = 'The results stop before heat-load’s end line, so the run was cut short. What it measured before then has been kept.';
            }

            $floor = $this->floorFrom($log, (bool)$issued['hasFloor']);
            $work = $this->measureWork($floor, $settings, $progress);
        } finally {
            $this->forgetPlan($log->planId);

            if (is_string($issued['username']) && $issued['username'] !== '') {
                TestUser::destroyByUsername($issued['username']);
            }
        }

        return $this->assemble(
            $log,
            $work,
            $floor,
            self::clientName($log),
            ($log->clientSeconds ?? 0.0) + (microtime(true) - $this->startedAt),
        );
    }

    /**
     * Why a pass may not start here, in words fit to show the person who asked, or null if it may.
     *
     * A pass is gentle — a few dozen sequential requests — but it does create and delete records,
     * and "gentle" is a judgement somebody else's site owner is entitled to make for themselves.
     */
    public function productionRefusal(): ?string
    {
        $environment = strtolower((string)Craft::$app->env);
        $looksLikeProduction = in_array($environment, ['production', 'prod', 'live'], true);

        if (!$looksLikeProduction || $this->settings()->allowProduction) {
            return null;
        }

        return 'This is the ' . $environment . ' environment, and runs on production are switched off. '
            . 'A pass sends a few dozen sequential requests and creates and deletes a throwaway account — '
            . 'gentle, but not something to start without meaning to. Turn it on in Heat’s settings.';
    }

    /**
     * Where a queued pass has got to: `queued`, `running`, `failed`, or null when there is none.
     *
     * Read from Craft's own queue rather than tracked separately, so the answer cannot disagree
     * with the queue manager. Only Craft's database queue can be asked; anything else answers null.
     */
    public function queuedPassState(): ?string
    {
        $queue = Craft::$app->getQueue();

        if (!$queue instanceof QueueInterface) {
            return null;
        }

        $description = Craft::t('heat', 'Measuring what a request costs');

        try {
            $jobs = $queue->getJobInfo(100);
        } catch (Throwable) {
            return null;
        }

        foreach ($jobs as $job) {
            if (($job['description'] ?? null) !== $description) {
                continue;
            }

            return match ((int)($job['status'] ?? 0)) {
                \yii\queue\Queue::STATUS_RESERVED => 'running',
                \craft\queue\Queue::STATUS_FAILED => 'failed',
                default => 'queued',
            };
        }

        return null;
    }

    /**
     * Finds the `heat-load` binary the settings point at, without running it.
     *
     * @return array{path: string|null, looked: list<string>}
     */
    public function locateBinary(?Settings $settings = null): array
    {
        $settings ??= $this->settings();
        $vendor = Craft::getAlias('@vendor', false);

        return BinaryDriver::locate(
            $settings->resolvedLoadGeneratorPath(),
            ($env = App::env('HEAT_LOAD_BINARY')) !== null && $env !== false ? (string)$env : null,
            is_string($vendor) ? $vendor . '/bin' : null,
            ($path = getenv('PATH')) !== false ? $path : null,
        );
    }

    /**
     * The plans issued for remote runs that are still valid, by ID.
     *
     * @return array<string, array{expiresAt: int, username: string|null, hasFloor: bool}>
     */
    public function issuedPlans(): array
    {
        $plans = Craft::$app->getCache()->get(self::PLANS_CACHE_KEY);

        if (!is_array($plans)) {
            return [];
        }

        $now = time();

        return array_filter($plans, static fn($plan): bool => is_array($plan) && (int)($plan['expiresAt'] ?? 0) > $now);
    }

    /**
     * @return array{expiresAt: int, username: string|null, hasFloor: bool}|null
     */
    public function issuedPlan(string $id): ?array
    {
        return $this->issuedPlans()[$id] ?? null;
    }

    /**
     * Picks the client, and says which one and why.
     */
    private function driver(string $mode, Settings $settings): Driver
    {
        if ($mode === Settings::LOAD_GENERATOR_PHP) {
            $this->clientNote = 'Sent by the built-in PHP client, as configured. ' . self::PHP_CLIENT_CAVEAT;

            return new PhpDriver();
        }

        $why = null;
        $binary = null;

        if (!BinaryDriver::procOpenAvailable()) {
            $why = 'proc_open() is disabled on this PHP, so heat-load cannot be started';
        } else {
            $found = $this->locateBinary($settings);
            $binary = $found['path'];

            if ($binary === null) {
                $why = $settings->resolvedLoadGeneratorPath() !== null
                    ? sprintf('the configured path %s is not an executable file', $settings->resolvedLoadGeneratorPath())
                    : 'no heat-load binary was found (looked in HEAT_LOAD_BINARY, vendor/bin and the PATH)';
            }
        }

        if ($binary !== null) {
            $this->clientNote = sprintf('Sent by heat-load (%s), outside PHP, so the requests did not take a worker from the pool being measured.', $binary);

            return new BinaryDriver($binary);
        }

        if ($mode === Settings::LOAD_GENERATOR_BINARY) {
            throw new \RuntimeException(sprintf(
                'Heat is set to measure with heat-load, but %s. Install it, point the “heat-load binary” setting at it, or set the load generator to “auto”.',
                $why,
            ));
        }

        $this->clientNote = sprintf('Sent by the built-in PHP client, because %s. %s', $why, self::PHP_CLIENT_CAVEAT);

        return new PhpDriver();
    }

    /**
     * Runs the plan through a driver, feeding every event into the log as it arrives.
     *
     * @param callable(string, string): void|null $progress
     */
    private function execute(Driver $driver, Plan $plan, PassLog $log, ?callable $progress): void
    {
        $announced = [];

        try {
            $driver->run($plan, static function(array $event) use ($log, $progress, &$announced): void {
                $log->consume($event);

                $scenario = (string)($event['scenario'] ?? '');

                if ($progress !== null && $scenario !== '' && !isset($announced[$scenario])) {
                    $announced[$scenario] = true;
                    $progress($scenario, self::PHASE_MESSAGES[$scenario] ?? 'Measuring ' . $scenario);
                }
            });
        } finally {
            if ($driver instanceof BinaryDriver && $driver->invalidLines() > 0) {
                $this->notes[] = sprintf('heat-load wrote %d line(s) that were not results; they were ignored.', $driver->invalidLines());
            }
        }
    }

    /**
     * Writes down everything a client needs to run the pass.
     *
     * @param list<string> $pages
     * @param int $expiresAt Unix time the plan, its tokens and its account all expire at.
     */
    private function buildPlan(array $pages, ?TestUser $account, int $expiresAt, string $userAgent): Plan
    {
        $settings = $this->settings();
        $now = time();
        $ttlSeconds = max(1, $expiresAt - $now);

        /** @var Targets $targets */
        $targets = Plugin::getInstance()->targets;
        $base = $targets->baseUrl();

        $samples = $settings->samplesPerScenario;
        $composition = Plan::compositionSamples($samples);
        $phases = [];

        if ($base !== null) {
            // What a Craft request costs before it does anything of its own. Measured against the
            // session-info endpoint, which routes, boots and answers without rendering a template
            // or running an element query. Interesting by itself — "a request costs 28ms before
            // your templates start" is a number most people have never seen — and load-bearing for
            // the in-process probes, which measure work that arrives as a request but is not one.
            $floorTiming = Plan::floorTimingSamples($samples);
            $phases[] = Plan::phase(
                PassLog::FLOOR,
                [$base . self::FLOOR_PATH],
                // session-info refuses outright — with a 400, not a redirect — unless the caller
                // says it accepts JSON. Worth knowing before writing anything that calls a Craft
                // action endpoint expecting it to behave like a page.
                ['Accept' => 'application/json'],
                0,
                $floorTiming,
                Plan::compositionSamples($floorTiming),
            );
        }

        $phases[] = Plan::phase(
            Presets::SCENARIO_ANON_UNCACHED,
            $targets->cacheBusted($pages, bin2hex(random_bytes(8))),
            [],
            $settings->warmupRequests,
            $samples,
            $composition,
        );

        $phases[] = Plan::phase(
            Presets::SCENARIO_ANON_CACHED,
            $pages,
            [],
            $settings->warmupRequests,
            $samples,
            $composition,
        );

        if ($account !== null && $base !== null) {
            $phases[] = Plan::phase(
                Presets::SCENARIO_USER,
                $pages,
                [],
                $settings->warmupRequests,
                $samples,
                $composition,
                Plan::craftSession(
                    $base,
                    self::FLOOR_PATH,
                    $account->username,
                    $account->password,
                    (string)Craft::$app->getConfig()->getGeneral()->csrfTokenName,
                ),
            );
        }

        return Plan::build(
            id: bin2hex(random_bytes(8)),
            generator: sprintf('Heat %s (Craft %s)', Plugin::getInstance()->getVersion(), Craft::$app->getVersion()),
            createdAt: new DateTimeImmutable('@' . $now),
            ttlSeconds: $ttlSeconds,
            environment: (string)(Craft::$app->env ?: 'unknown'),
            probeHeader: Probe::HEADER,
            metricsHeader: Probe::METRICS_HEADER,
            tokens: [
                Measurement::MODE_TIMING => Probe::mint(Measurement::MODE_TIMING, $ttlSeconds),
                Measurement::MODE_COMPOSITION => Probe::mint(Measurement::MODE_COMPOSITION, $ttlSeconds),
            ],
            client: Plan::client($userAgent, $settings->verifyTls),
            limits: [
                'maxRequests' => $settings->maxRequests,
                'maxRunSeconds' => $settings->maxRunSeconds,
                'abortErrorRate' => $settings->abortErrorRate,
            ],
            phases: $phases,
        );
    }

    private function guardEnvironment(): void
    {
        $refusal = $this->productionRefusal();

        if ($refusal !== null) {
            throw new \RuntimeException($refusal);
        }
    }

    private function noteEnvironment(): void
    {
        if (Craft::$app->getConfig()->getGeneral()->devMode) {
            $this->notes[] = 'devMode was on. Every figure here describes a site logging every query and recompiling templates on each request — several times slower than the same code in production, and not a basis for planning capacity.';
        }

        if (!Meter::canMeasureCpu()) {
            $this->notes[] = 'This host does not allow getrusage(), so CPU time could not be measured. Everything that is not database time is reported as “blocked on something else”, which will overstate how much of the load is waiting rather than working.';
        }
    }

    /**
     * A previous run may have been killed between creating a throwaway and deleting it. Clearing
     * first, every time, is what stops that becoming a pile. Only expired accounts go: an unexpired
     * one belongs to a plan still out on another machine, or to a pass running right now, and its
     * own username says so whether or not the cache still remembers the plan.
     */
    private function purgeOrphans(): void
    {
        $orphans = TestUser::sweep() + WorkProbe::purgeOrphans();

        if ($orphans > 0) {
            $this->notes[] = sprintf('Cleared %d leftover probe record(s) from an earlier run that did not finish.', $orphans);
        }
    }

    /**
     * @return list<string>
     */
    private function pages(): array
    {
        /** @var Targets $targets */
        $targets = Plugin::getInstance()->targets;
        $pages = $targets->pages();

        if ($pages === []) {
            throw new \RuntimeException('Heat could not find any pages on this site to measure.');
        }

        return $pages;
    }

    /**
     * The account the logged-in phase signs in as, expiring at `$expiresAt`, or null — with the
     * reason recorded — if one cannot be made.
     */
    private function throwawayAccount(int $expiresAt): ?TestUser
    {
        try {
            return TestUser::create($expiresAt);
        } catch (Throwable $e) {
            $this->skipped[] = 'user — ' . $e->getMessage();

            return null;
        }
    }

    private function hasPhase(Plan $plan, string $scenario): bool
    {
        foreach ($plan->phases() as $phase) {
            if (($phase['scenario'] ?? null) === $scenario) {
                return true;
            }
        }

        return false;
    }

    private function floorFrom(?PassLog $log, bool $hadFloorPhase): float
    {
        $floor = $log?->floorMs();

        if ($floor === null && $hadFloorPhase) {
            $this->notes[] = 'Could not price a bare Craft request, so the editor and queue figures cover only the work itself and not the request that carries it — they will be understated.';
        }

        return $floor ?? 0.0;
    }

    private static function clientName(PassLog $log): string
    {
        return $log->clientVersion !== null ? 'heat-load ' . $log->clientVersion : 'heat-load';
    }

    private function rememberPlan(Plan $plan, ?string $username): void
    {
        $plans = $this->issuedPlans();
        $expiresAt = $plan->expiresAt()->getTimestamp();

        $plans[$plan->id()] = [
            'expiresAt' => $expiresAt,
            'username' => $username,
            'hasFloor' => $this->hasPhase($plan, PassLog::FLOOR),
        ];

        $longest = max(array_map(static fn(array $p): int => (int)$p['expiresAt'], $plans));

        Craft::$app->getCache()->set(self::PLANS_CACHE_KEY, $plans, max(1, $longest - time()));
    }

    private function forgetPlan(string $id): void
    {
        $plans = $this->issuedPlans();
        unset($plans[$id]);

        if ($plans === []) {
            Craft::$app->getCache()->delete(self::PLANS_CACHE_KEY);

            return;
        }

        $longest = max(array_map(static fn(array $p): int => (int)$p['expiresAt'], $plans));

        Craft::$app->getCache()->set(self::PLANS_CACHE_KEY, $plans, max(1, $longest - time()));
    }

    private function settings(): Settings
    {
        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();

        return $settings;
    }

    /**
     * @param callable(string, string): void|null $progress
     * @return list<Measurement>
     */
    private function measureWork(float $floorMs, Settings $settings, ?callable $progress): array
    {
        if (!Plugin::getInstance()->isPro()) {
            $this->skipped[] = 'editor and queue — modelling the people running the site is a Pro feature. The ceiling below therefore describes visitor traffic only, and a site with editors working in it will reach it sooner.';

            return [];
        }

        $timing = $settings->samplesPerScenario;
        $composition = max(1, (int)ceil($settings->samplesPerScenario / 2));

        $progress && $progress(Presets::SCENARIO_EDITOR, 'Timing an entry save');
        $editor = WorkProbe::editorSaves(Presets::SCENARIO_EDITOR, $timing, $composition, $floorMs);

        $progress && $progress(Presets::SCENARIO_QUEUE, 'Timing a queue job');
        $queue = WorkProbe::queueJobs(Presets::SCENARIO_QUEUE, $timing, $composition, $floorMs);

        return array_merge($editor, $queue);
    }

    /**
     * Turns what the client reported, plus the in-process work, into costs.
     *
     * @param list<Measurement> $work
     */
    private function assemble(?PassLog $log, array $work, float $floorMs, string $client, float $durationSeconds): MeasurementRun
    {
        $samples = array_merge($log?->samples() ?? [], $work);
        $scenarios = Presets::scenarios();
        $costs = [];
        $spreads = [];

        foreach ($scenarios as $key => $preset) {
            $mine = array_values(array_filter($samples, static fn(Measurement $m): bool => $m->scenario === $key));

            if ($mine === []) {
                continue;
            }

            $spreads[$key] = Aggregate::spread($mine);
            $cost = Aggregate::cost($key, $preset->label, $preset->actor, $mine);

            if ($cost !== null) {
                $costs[$key] = $cost;
            }
        }

        $notes = array_merge(
            $this->clientNote !== null ? [$this->clientNote] : [],
            $this->notes,
            $log->notes ?? [],
        );
        $this->notes = [];

        $this->noteCacheOutcome($costs);

        $requests = $log->requests ?? 0;
        $failures = $log->failures ?? 0;

        // Reported whether or not the pass aborted: a run that limped to the end with a third of its
        // requests failing is not a run to plan against either.
        if ($log !== null && $log->failureReasons !== []) {
            $this->notes[] = sprintf(
                '%d of %d requests did not come back usable. %s',
                $failures,
                $requests,
                $log->failureSummary(),
            );
        }

        return new MeasurementRun(
            costs: $costs,
            samples: $samples,
            spreads: $spreads,
            notes: array_merge($notes, $this->notes),
            skipped: array_merge($this->skipped, $log->skipped ?? []),
            requestFloorMs: $floorMs,
            durationSeconds: $durationSeconds,
            requests: $requests,
            aborted: $failures > 0 && $requests > 0 && ($failures / $requests) > 0.5,
            client: $client,
        );
    }

    /**
     * Says what the cache actually did, which is rarely what anyone expects.
     *
     * @param array<string, ScenarioCost> $costs
     */
    private function noteCacheOutcome(array $costs): void
    {
        $cached = $costs[Presets::SCENARIO_ANON_CACHED] ?? null;
        $uncached = $costs[Presets::SCENARIO_ANON_UNCACHED] ?? null;

        if ($cached === null) {
            return;
        }

        if (!$cached->bypassesPhp) {
            $this->notes[] = 'Nothing is answering ahead of PHP: the pages a visitor gets were rendered by Craft, same as the cache-busted ones. Every request therefore costs a worker, which is the single biggest thing standing between this site and a higher ceiling.';

            return;
        }

        if ($uncached !== null && $uncached->bypassesPhp) {
            $this->notes[] = 'Even the cache-busted requests were answered ahead of PHP, so the cache in front is ignoring query strings. That is good for hit rate and it means Heat could not measure what a page costs to render — the origin figures here are not trustworthy.';

            return;
        }

        $this->notes[] = sprintf(
            'Pages a visitor gets are served ahead of PHP in %s, against %s when Craft has to render them. That ratio is the most valuable number on this page.',
            number_format($cached->wallMs, 0) . 'ms',
            $uncached !== null ? number_format($uncached->wallMs, 0) . 'ms' : 'an unmeasured time',
        );
    }
}
