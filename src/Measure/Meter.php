<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * A stopwatch that can tell working apart from waiting.
 *
 * Used from two places that look unrelated and need identical arithmetic: the request
 * instrumentation, which measures a page being served, and the in-process probes, which measure an
 * entry save or a queue job without a request existing at all. Sharing the meter is what keeps an
 * editor's cost commensurable with a visitor's — two implementations would drift, and the whole
 * model rests on adding them together.
 *
 * The CPU figure comes from `getrusage()` rather than from subtracting database time off the wall
 * clock. That distinction is the difference between useful and misleading: a request that spends two
 * seconds blocked on a payment gateway has consumed almost no CPU, and a model told otherwise will
 * confidently recommend more cores, which would not help by a single request per second.
 *
 * **Database time comes from Laravel's `QueryExecuted` event** (`DB::listen()`), which carries the
 * time each statement took to execute, measured by the connection around the driver call. Heat 5
 * had to switch Yii's query profiler on and read its log back; Laravel times every query anyway, so
 * the listener adds a counter increment per statement and renders no SQL. The two measurement modes
 * are kept regardless — timing mode attaches nothing at all, composition mode counts — because the
 * pass's contract, and the aggregate that composes the two sets, are the same in both plugins.
 */
final class Meter
{
    /**
     * The event dispatcher the one query listener is attached to. Held weakly, and compared rather
     * than flagged, so an application rebuilt in the same process (a test suite, Octane) gets its own
     * listener instead of counting into a dispatcher nobody fires any more.
     *
     * @var \WeakReference<object>|null
     */
    private static ?\WeakReference $listeningOn = null;

    /** How many meters are counting queries right now. The listener does nothing while this is 0. */
    private static int $counting = 0;

    /** Milliseconds of query time seen while any meter was counting, since the process started. */
    private static float $queryMs = 0.0;

    /** Statements seen while any meter was counting, since the process started. */
    private static int $queries = 0;

    private float $startedAt;

    private float $cpuAtStart;

    private bool $profilingDb = false;

    private float $queryMsAtStart = 0.0;

    private int $queriesAtStart = 0;

    /** Milliseconds to charge to the run before the meter started. */
    private float $preludeMs;

    public function __construct(float $preludeMs = 0.0)
    {
        $this->preludeMs = max(0.0, $preludeMs);
        $this->startedAt = microtime(true);
        $this->cpuAtStart = self::processCpuSeconds();
    }

    /**
     * Starts counting queries from wherever the running totals already are.
     *
     * The offset matters: the totals are shared with everything else in the process, so a probe
     * that ran second would otherwise inherit the first one's queries and report an entry save
     * costing several hundred statements it never issued.
     */
    public function profileDatabase(): self
    {
        $dispatcher = app('events');

        if (self::$listeningOn?->get() !== $dispatcher) {
            // Laravel has no way to remove one listener, so there is exactly one per application,
            // attached the first time anything asks, and it is inert unless a meter is counting.
            DB::listen(static function (QueryExecuted $query): void {
                if (self::$counting > 0) {
                    self::$queryMs += (float) $query->time;
                    self::$queries++;
                }
            });

            self::$listeningOn = \WeakReference::create($dispatcher);
        }

        if (! $this->profilingDb) {
            self::$counting++;
            $this->profilingDb = true;
        }

        $this->queryMsAtStart = self::$queryMs;
        $this->queriesAtStart = self::$queries;

        return $this;
    }

    /**
     * @return array{wallMs: float, cpuMs: float, dbMs: float, queries: int, memoryMb: float}
     */
    public function read(): array
    {
        $wallMs = $this->preludeMs + (microtime(true) - $this->startedAt) * 1000;
        $cpuMs = $this->preludeMs + (self::processCpuSeconds() - $this->cpuAtStart) * 1000;

        [$dbMs, $queries] = $this->database();

        return [
            'wallMs' => round($wallMs, 3),
            // A request may legitimately use more than one core, and timer granularity can put CPU a
            // hair above wall on a very fast one. Neither is meaningful, and either would make the
            // derived "blocked on something else" figure negative.
            'cpuMs' => round(min($cpuMs, $wallMs), 3),
            'dbMs' => round(min($dbMs, $wallMs), 3),
            'queries' => $queries,
            'memoryMb' => round(memory_get_peak_usage(true) / 1048576, 3),
        ];
    }

    /** Stops counting queries for this meter. */
    public function release(): void
    {
        if ($this->profilingDb) {
            self::$counting = max(0, self::$counting - 1);
            $this->profilingDb = false;
        }
    }

    /**
     * @return array{0: float, 1: int}
     */
    private function database(): array
    {
        if (! $this->profilingDb) {
            return [0.0, 0];
        }

        return [self::$queryMs - $this->queryMsAtStart, self::$queries - $this->queriesAtStart];
    }

    /**
     * The process's CPU time so far, in seconds.
     *
     * Disabled on a handful of shared hosts. Zero there means the derived "blocked on something
     * else" figure absorbs all of the CPU — wrong, but wrong in a way the report can describe, and
     * better than refusing to measure.
     */
    private static function processCpuSeconds(): float
    {
        if (! function_exists('getrusage')) {
            return 0.0;
        }

        $usage = @getrusage();

        if (! is_array($usage)) {
            return 0.0;
        }

        $user = ($usage['ru_utime.tv_sec'] ?? 0) + ($usage['ru_utime.tv_usec'] ?? 0) / 1_000_000;
        $system = ($usage['ru_stime.tv_sec'] ?? 0) + ($usage['ru_stime.tv_usec'] ?? 0) / 1_000_000;

        return (float) ($user + $system);
    }

    public static function canMeasureCpu(): bool
    {
        return function_exists('getrusage') && is_array(@getrusage());
    }
}
