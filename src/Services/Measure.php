<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Services;

use CraftCms\Cms\Cms;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use JustinHoltWeb\Heat\Data\Measurement;
use JustinHoltWeb\Heat\Data\MeasurementRun;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Data\Run;
use JustinHoltWeb\Heat\Data\ScenarioCost;
use JustinHoltWeb\Heat\Events\MeasurementCompleted;
use JustinHoltWeb\Heat\Http\Probe;
use JustinHoltWeb\Heat\Measure\Aggregate;
use JustinHoltWeb\Heat\Measure\Drivers\BinaryDriver;
use JustinHoltWeb\Heat\Measure\Drivers\Driver;
use JustinHoltWeb\Heat\Measure\Drivers\HeatLoadUnavailable;
use JustinHoltWeb\Heat\Measure\Drivers\PhpDriver;
use JustinHoltWeb\Heat\Measure\Meter;
use JustinHoltWeb\Heat\Measure\PassLog;
use JustinHoltWeb\Heat\Measure\Plan;
use JustinHoltWeb\Heat\Measure\PlanBuilder;
use JustinHoltWeb\Heat\Measure\TestUser;
use JustinHoltWeb\Heat\Measure\WorkProbe;
use JustinHoltWeb\Heat\Models\Settings;
use JustinHoltWeb\Heat\Plugin;
use RuntimeException;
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
 * **PHP decides, a client executes.** Everything that decides — which pages, the probe tokens, the
 * throwaway account, the budget, the aggregation, the model — happens here and is written into a
 * {@see Plan}. Sending the requests is the only part handed out: to `heat-load` when it is installed
 * (or on another machine entirely, via `heat:measure:plan` and `heat:measure:ingest`), otherwise to
 * the built-in PHP client. Both report in the same events, read by one {@see PassLog}, so the choice
 * changes where the client runs and nothing about what the numbers mean. The two kinds of work that
 * never arrive over HTTP — an editor's save and a queue job — are measured in-process here whichever
 * client ran.
 *
 * The flow, the notes and the plan registry are Heat 5's, step for step.
 */
class Measure
{
    /** Cache key of the plans exported for another machine: id => {expiresAt, username, hasFloor}. */
    public const string PLANS_CACHE_KEY = 'heat:plans';

    /** Cache key for the state of the pass the control panel is waiting on. */
    public const string STATE_KEY = 'heat:pass';

    /** Cache key for what the most recent pass said about itself. */
    public const string LAST_PASS_KEY = 'heat:last-pass';

    /** What the pass says as each phase starts. */
    public const array PHASE_MESSAGES = [
        PassLog::FLOOR => 'Pricing a bare Craft request',
        Presets::SCENARIO_ANON_UNCACHED => 'Measuring pages Craft has to render',
        Presets::SCENARIO_ANON_CACHED => 'Measuring pages as a visitor gets them',
        Presets::SCENARIO_USER => 'Measuring the same pages signed in',
    ];

    private const string PHP_CLIENT_CAVEAT = 'Run from a queue job on the web runner, that client occupies one of the PHP workers being counted — a small distortion over a few dozen requests, and one heat-load does not have.';

    private float $startedAt = 0.0;

    /** @var list<string> */
    private array $notes = [];

    /** @var list<string> */
    private array $skipped = [];

    private ?string $clientNote = null;

    public function __construct(
        private readonly Settings $settings,
        private readonly PlanBuilder $plans,
        private readonly Costs $costs,
        private readonly Capacity $capacity,
        private readonly Machine $machine,
        private readonly Runs $runs,
        private readonly Plugin $plugin,
    ) {}

    /**
     * Runs a pass from this machine and returns everything it found.
     *
     * @param  callable(string, string): void|null  $progress  Called with (scenario, message).
     * @param  string|null  $loadGenerator  `auto`, `binary` or `php`; null uses the setting.
     */
    public function run(?callable $progress = null, ?string $loadGenerator = null): MeasurementRun
    {
        $this->startedAt = microtime(true);
        $this->notes = [];
        $this->skipped = [];
        $this->clientNote = null;

        $this->guardEnvironment();
        $this->noteEnvironment();
        $this->purgeOrphans();

        $mode = $loadGenerator ?? $this->settings->loadGenerator;

        // Chosen before anything is created, so a `binary` setting that cannot be honoured fails the
        // pass without leaving a throwaway account to clean up.
        $driver = $this->driver($mode);

        $plan = null;
        $log = null;
        $hasFloor = false;

        try {
            $plan = $this->plans->build(
                // The tokens must outlive the whole pass, not just its first request — and the
                // account expires with them, so the window that bounds one bounds the other.
                max(Probe::TTL_SECONDS, $this->settings->maxRunSeconds + BinaryDriver::GRACE_SECONDS + 60),
                forBinary: $driver instanceof BinaryDriver,
            );

            $this->skipped = array_merge($this->skipped, $plan->skipped);
            $hasFloor = $plan->hasPhase(PassLog::FLOOR);
            $log = new PassLog($plan->limits);

            try {
                $this->execute($driver, $plan, $log, $progress);
            } catch (HeatLoadUnavailable $e) {
                if ($mode !== Settings::LOAD_GENERATOR_AUTO || $log->started) {
                    throw new RuntimeException('heat-load could not run the pass. '.$e->getMessage(), 0, $e);
                }

                $this->clientNote = sprintf(
                    'Sent by the built-in PHP client, because heat-load was found but would not run: %s %s',
                    rtrim($e->getMessage(), '.').'.',
                    self::PHP_CLIENT_CAVEAT,
                );

                $driver = new PhpDriver;
                $log = new PassLog($plan->limits);
                $this->execute($driver, $plan, $log, $progress);
            }
        } catch (RuntimeException $e) {
            if ($log === null || ! $log->started) {
                throw $e;
            }

            $this->notes[] = 'The pass stopped early: '.$e->getMessage();
        } catch (Throwable $e) {
            if ($log === null) {
                throw $e;
            }

            $this->notes[] = 'The pass stopped early: '.$e->getMessage();
        } finally {
            $plan?->account?->destroy();
        }

        $floor = $this->floorFrom($log, $hasFloor);
        $work = [];

        try {
            $work = $this->measureWork($floor, $progress);
        } catch (Throwable $e) {
            $this->notes[] = 'The pass stopped early: '.$e->getMessage();
        }

        return $this->assemble($log, $work, $floor, $driver->name(), microtime(true) - $this->startedAt);
    }

    /**
     * Builds a plan for `heat-load` to run from somewhere else, and remembers it so its results can be
     * ingested while it is valid.
     *
     * The throwaway account expires with the plan and its tokens: its expiry is written into its
     * username, sign-in is refused after it, and a delayed queued job (or, failing that, garbage
     * collection or the scheduled sweep) deletes it shortly after. Ingesting the results deletes it
     * sooner. Nothing about the account's lifetime depends on the plan registry, which lives in the
     * cache.
     *
     * @return array{plan: Plan, warnings: list<string>}
     */
    public function plan(int $ttlSeconds = Probe::TTL_SECONDS): array
    {
        $this->notes = [];
        $this->skipped = [];

        $this->guardEnvironment();
        $this->purgeOrphans();

        $ttlSeconds = max(60, min(PlanBuilder::MAX_TTL, $ttlSeconds));
        $plan = $this->plans->build($ttlSeconds, forBinary: true);

        try {
            $this->rememberPlan($plan);
        } catch (Throwable $e) {
            $plan->account?->destroy();

            throw $e;
        }

        return ['plan' => $plan, 'warnings' => array_merge($this->notes, $this->skipped, $plan->skipped)];
    }

    /**
     * Turns a results file from a remote `heat-load` run into a pass, exactly as a local pass would
     * have ended: the throwaway account is destroyed, the in-process work is measured here, and the
     * whole is assembled by the same code.
     *
     * @param  iterable<string>  $lines
     * @param  callable(string, string): void|null  $progress
     *
     * @throws InvalidArgumentException for results this site did not ask for, or cannot read.
     */
    public function ingest(iterable $lines, ?callable $progress = null): MeasurementRun
    {
        $this->startedAt = microtime(true);
        $this->notes = [];
        $this->skipped = [];
        $this->clientNote = null;

        $this->guardEnvironment();

        $log = new PassLog([
            'maxRequests' => $this->settings->maxRequests,
            'maxRunSeconds' => $this->settings->maxRunSeconds,
            'abortErrorRate' => $this->settings->abortErrorRate,
        ]);

        $number = 0;

        foreach ($lines as $line) {
            $number++;

            try {
                $log->consumeLine($line);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException(sprintf('Line %d of the results: %s', $number, $e->getMessage()), 0, $e);
            }
        }

        if ($log->planId === null) {
            throw new InvalidArgumentException('These results have no start line, so there is no way to tell which plan they belong to.');
        }

        $issued = $this->issuedPlan($log->planId);

        if ($issued === null) {
            throw new InvalidArgumentException(sprintf(
                'This site did not issue plan %s, or it has expired or already been ingested. Results are only accepted for a plan this site wrote, while it is valid. Write a new one with `php artisan heat:measure:plan`.',
                $log->planId,
            ));
        }

        try {
            $this->clientNote = sprintf('Measured by %s from plan %s, run remotely and ingested here.', self::clientName($log), $log->planId);

            if (! $log->ended) {
                $this->notes[] = 'The results stop before heat-load’s end line, so the run was cut short. What it measured before then has been kept.';
            }

            $floor = $this->floorFrom($log, (bool) $issued['hasFloor']);
            $work = $this->measureWork($floor, $progress);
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
     * Stores a pass: the costs every later projection uses, a summary of what the pass said, and —
     * if asked — the resulting projection as a run.
     */
    public function record(MeasurementRun $run, bool $save = false, ?int $creatorId = null): ?Run
    {
        $this->costs->store($run);

        Cache::forever(self::LAST_PASS_KEY, [
            'finishedAt' => new \DateTimeImmutable()->format(DATE_ATOM),
            'client' => $run->client,
            'notes' => $run->notes,
            'skipped' => $run->skipped,
            'requests' => $run->requests,
            'durationSeconds' => round($run->durationSeconds, 2),
            'requestFloorMs' => round($run->requestFloorMs, 3),
            'aborted' => $run->aborted,
        ]);

        $stored = null;

        if ($save) {
            $mix = $this->capacity->mix();
            $projection = $this->capacity->project($mix);

            $stored = $this->runs->record(
                $projection,
                sprintf('%s, measured', $projection->workload->label),
                $mix,
                $this->machine->report(),
                $this->machine->findings(),
            );
        }

        event(new MeasurementCompleted($run, $stored, $creatorId));

        return $stored;
    }

    /**
     * What the most recent pass said about itself, if the cache still has it.
     *
     * @return array{finishedAt: string, client: string, notes: list<string>, skipped: list<string>, requests: int, durationSeconds: float, requestFloorMs: float, aborted: bool}|null
     */
    public function lastPass(): ?array
    {
        $last = Cache::get(self::LAST_PASS_KEY);

        /** @var array{finishedAt: string, client: string, notes: list<string>, skipped: list<string>, requests: int, durationSeconds: float, requestFloorMs: float, aborted: bool}|null */
        return is_array($last) ? $last : null;
    }

    /**
     * Where the pass the control panel queued has got to: `idle`, `queued`, `running`, `finished`
     * or `failed`, with a sentence saying so.
     *
     * Kept in the cache rather than read from the queue because Laravel's queue drivers cannot all
     * answer "is my job still waiting", and the control panel only needs to announce a change.
     *
     * @return array{state: string, message: string, at: string|null}
     */
    public function state(): array
    {
        $state = Cache::get(self::STATE_KEY);

        if (! is_array($state) || ! isset($state['state'])) {
            return ['state' => 'idle', 'message' => '', 'at' => null];
        }

        /** @var array{state: string, message: string, at: string|null} $state */
        return $state;
    }

    public function markState(string $state, string $message): void
    {
        Cache::put(self::STATE_KEY, [
            'state' => $state,
            'message' => $message,
            'at' => new \DateTimeImmutable()->format(DATE_ATOM),
        ], now()->addDay());
    }

    /**
     * The refusal a pass gets on production when production runs are switched off, or null.
     *
     * A pass is gentle — a few dozen sequential requests — but it does create and delete records, and
     * "gentle" is a judgement somebody else's site owner is entitled to make for themselves.
     */
    public function productionRefusal(): ?string
    {
        $environment = strtolower((string) app()->environment());
        $looksLikeProduction = in_array($environment, ['production', 'prod', 'live'], true);

        if (! $looksLikeProduction || $this->settings->allowProduction) {
            return null;
        }

        return 'This is the '.$environment.' environment, and runs on production are switched off. '
            .'A pass sends a few dozen sequential requests and creates and deletes a throwaway account — '
            .'gentle, but not something to start without meaning to. Turn it on in Heat’s settings.';
    }

    /**
     * @throws RuntimeException
     */
    public function guardEnvironment(): void
    {
        $refusal = $this->productionRefusal();

        if ($refusal !== null) {
            throw new RuntimeException($refusal);
        }
    }

    /**
     * Where `heat-load` is, by the settings and the environment.
     *
     * @return array{path: string|null, looked: list<string>}
     */
    public function locateBinary(): array
    {
        $env = getenv('HEAT_LOAD_BINARY');
        $path = getenv('PATH');

        return BinaryDriver::locate(
            $this->settings->resolvedLoadGeneratorPath(),
            is_string($env) ? trim($env) : null,
            base_path('vendor/bin'),
            is_string($path) ? $path : null,
        );
    }

    /**
     * Plans exported from this site that are still valid.
     *
     * @return array<string, array{expiresAt: int, username: string|null, hasFloor: bool}>
     */
    public function issuedPlans(): array
    {
        $plans = Cache::get(self::PLANS_CACHE_KEY);

        if (! is_array($plans)) {
            return [];
        }

        $now = time();

        /** @var array<string, array{expiresAt: int, username: string|null, hasFloor: bool}> */
        return array_filter($plans, static fn ($plan): bool => is_array($plan) && (int) ($plan['expiresAt'] ?? 0) > $now);
    }

    /**
     * @return array{expiresAt: int, username: string|null, hasFloor: bool}|null
     */
    public function issuedPlan(string $id): ?array
    {
        return $this->issuedPlans()[$id] ?? null;
    }

    /**
     * Deletes throwaway accounts nothing can still be using: every one whose embedded expiry has
     * passed, and legacy ones over two hours old. An unexpired account — a plan still out on another
     * machine, or a pass running right now — is never touched, whatever the cache remembers. For
     * garbage collection and the hourly scheduled sweep.
     */
    public function sweepOrphans(): int
    {
        return TestUser::sweep();
    }

    private function driver(string $mode): Driver
    {
        if ($mode === Settings::LOAD_GENERATOR_PHP) {
            $this->clientNote = 'Sent by the built-in PHP client, as configured. '.self::PHP_CLIENT_CAVEAT;

            return new PhpDriver;
        }

        $why = null;
        $binary = null;

        if (! BinaryDriver::procOpenAvailable()) {
            $why = 'proc_open() is disabled on this PHP, so heat-load cannot be started';
        } else {
            $binary = $this->locateBinary()['path'];

            if ($binary === null) {
                $why = $this->settings->resolvedLoadGeneratorPath() !== null
                    ? sprintf('the configured path %s is not an executable file', $this->settings->resolvedLoadGeneratorPath())
                    : 'no heat-load binary was found (looked in HEAT_LOAD_BINARY, vendor/bin and the PATH)';
            }
        }

        if ($binary !== null) {
            $this->clientNote = sprintf('Sent by heat-load (%s), outside PHP, so the requests did not take a worker from the pool being measured.', $binary);

            return new BinaryDriver($binary);
        }

        if ($mode === Settings::LOAD_GENERATOR_BINARY) {
            throw new RuntimeException(sprintf(
                'Heat is set to measure with heat-load, but %s. Install it, point the “heat-load path” setting at it, or set the load generator to “auto”.',
                $why,
            ));
        }

        $this->clientNote = sprintf('Sent by the built-in PHP client, because %s. %s', $why, self::PHP_CLIENT_CAVEAT);

        return new PhpDriver;
    }

    /**
     * @param  callable(string, string): void|null  $progress
     */
    private function execute(Driver $driver, Plan $plan, PassLog $log, ?callable $progress): void
    {
        $announced = [];

        try {
            $driver->run($plan, static function (array $event) use ($log, $progress, &$announced): void {
                $log->consume($event);

                $scenario = (string) ($event['scenario'] ?? '');

                if ($progress !== null && $scenario !== '' && ! isset($announced[$scenario])) {
                    $announced[$scenario] = true;
                    $progress($scenario, self::PHASE_MESSAGES[$scenario] ?? 'Measuring '.$scenario);
                }
            });
        } finally {
            if ($driver instanceof BinaryDriver && $driver->invalidLines() > 0) {
                $this->notes[] = sprintf('heat-load wrote %d line(s) that were not results; they were ignored.', $driver->invalidLines());
            }
        }
    }

    private function noteEnvironment(): void
    {
        // Craft 6 deprecates devMode in favour of Laravel's app.debug; either is the same problem.
        if ((bool) config('app.debug') || Cms::config()->devMode) {
            $this->notes[] = 'Debug mode was on. Every figure here describes a site logging every query and recompiling templates on each request — several times slower than the same code in production, and not a basis for planning capacity.';
        }

        if (! Meter::canMeasureCpu()) {
            $this->notes[] = 'This host does not allow getrusage(), so CPU time could not be measured. Everything that is not database time is reported as “blocked on something else”, which will overstate how much of the load is waiting rather than working.';
        }
    }

    /**
     * A previous run may have been killed between creating a throwaway and deleting it. Clearing
     * first, every time, is what stops that becoming a pile. Only expired accounts go: an unexpired
     * one belongs to a plan still out on another machine, or to a pass running right now, and its own
     * username says so whether or not the cache still remembers the plan.
     */
    private function purgeOrphans(): void
    {
        $orphans = TestUser::sweep() + WorkProbe::purgeOrphans();

        if ($orphans > 0) {
            $this->notes[] = sprintf('Cleared %d leftover probe record(s) from an earlier run that did not finish.', $orphans);
        }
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
        return $log->clientVersion !== null ? 'heat-load '.$log->clientVersion : 'heat-load';
    }

    private function rememberPlan(Plan $plan): void
    {
        $plans = $this->issuedPlans();

        $plans[$plan->id] = [
            'expiresAt' => $plan->expiresAt->getTimestamp(),
            'username' => $plan->account?->username,
            'hasFloor' => $plan->hasPhase(PassLog::FLOOR),
        ];

        $this->storePlans($plans);
    }

    private function forgetPlan(string $id): void
    {
        $plans = $this->issuedPlans();
        unset($plans[$id]);

        $this->storePlans($plans);
    }

    /**
     * Kept for as long as the longest-lived plan in it, and no longer.
     *
     * @param  array<string, array{expiresAt: int, username: string|null, hasFloor: bool}>  $plans
     */
    private function storePlans(array $plans): void
    {
        if ($plans === []) {
            Cache::forget(self::PLANS_CACHE_KEY);

            return;
        }

        $longest = max(array_map(static fn (array $p): int => (int) $p['expiresAt'], $plans));

        Cache::put(self::PLANS_CACHE_KEY, $plans, max(1, $longest - time()));
    }

    /**
     * @param  callable(string, string): void|null  $progress
     * @return list<Measurement>
     */
    private function measureWork(float $floorMs, ?callable $progress): array
    {
        if (! $this->plugin->isPro()) {
            $this->skipped[] = 'editor and queue — modelling the people running the site is a Pro feature. The ceiling below therefore describes visitor traffic only, and a site with editors working in it will reach it sooner.';

            return [];
        }

        $timing = $this->settings->samplesPerScenario;
        $composition = max(1, (int) ceil($timing / 2));

        $progress && $progress(Presets::SCENARIO_EDITOR, 'Timing an entry save');
        $editor = WorkProbe::editorSaves(Presets::SCENARIO_EDITOR, $timing, $composition, $floorMs);

        $progress && $progress(Presets::SCENARIO_QUEUE, 'Timing a queue job');
        $queue = WorkProbe::queueJobs(Presets::SCENARIO_QUEUE, $timing, $composition, $floorMs);

        return array_merge($editor, $queue);
    }

    /**
     * @param  list<Measurement>  $work
     */
    private function assemble(?PassLog $log, array $work, float $floorMs, string $client, float $durationSeconds): MeasurementRun
    {
        $samples = array_merge($log?->samples() ?? [], $work);
        $costs = [];
        $spreads = [];

        foreach (Presets::scenarios() as $key => $preset) {
            $mine = array_values(array_filter($samples, static fn (Measurement $m): bool => $m->scenario === $key));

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
     * @param  array<string, ScenarioCost>  $costs
     */
    private function noteCacheOutcome(array $costs): void
    {
        $cached = $costs[Presets::SCENARIO_ANON_CACHED] ?? null;
        $uncached = $costs[Presets::SCENARIO_ANON_UNCACHED] ?? null;

        if ($cached === null) {
            return;
        }

        if (! $cached->bypassesPhp) {
            $this->notes[] = 'Nothing is answering ahead of PHP: the pages a visitor gets were rendered by Craft, same as the cache-busted ones. Every request therefore costs a worker, which is the single biggest thing standing between this site and a higher ceiling.';

            return;
        }

        if ($uncached !== null && $uncached->bypassesPhp) {
            $this->notes[] = 'Even the cache-busted requests were answered ahead of PHP, so the cache in front is ignoring query strings. That is good for hit rate and it means Heat could not measure what a page costs to render — the origin figures here are not trustworthy.';

            return;
        }

        $this->notes[] = sprintf(
            'Pages a visitor gets are served ahead of PHP in %s, against %s when Craft has to render them. That ratio is the most valuable number on this page.',
            number_format($cached->wallMs, 0).'ms',
            $uncached !== null ? number_format($uncached->wallMs, 0).'ms' : 'an unmeasured time',
        );
    }
}
