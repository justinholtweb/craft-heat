<?php

namespace justinholtweb\heat\measure;

use Craft;
use yii\log\Logger;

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
 */
final class Meter
{
    private float $startedAt;
    private float $cpuAtStart;
    private int $profileOffset = 0;
    private bool $profilingDb = false;
    private bool $restoreProfiling = false;

    /** Milliseconds to charge to the run before the meter started. */
    private float $preludeMs;

    public function __construct(float $preludeMs = 0.0)
    {
        $this->preludeMs = max(0.0, $preludeMs);
        $this->startedAt = microtime(true);
        $this->cpuAtStart = self::processCpuSeconds();
    }

    /**
     * Turns on query profiling and starts counting from wherever the log already is.
     *
     * The offset matters: the logger's buffer is shared with everything else in the request, so a
     * probe that ran second would otherwise inherit the first one's queries and report an entry save
     * costing several hundred statements it never issued.
     */
    public function profileDatabase(): self
    {
        $db = Craft::$app->getDb();

        $this->restoreProfiling = $db->enableProfiling;
        $db->enableProfiling = true;
        $this->profilingDb = true;

        $logger = Craft::getLogger();

        // Without this the logger flushes and clears its buffer every 1,000 messages, discarding the
        // profiling pairs on exactly the query-heavy pages worth measuring.
        $logger->flushInterval = PHP_INT_MAX;
        $this->profileOffset = count($this->timings());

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

    /** Puts the database's profiling setting back the way it was. */
    public function release(): void
    {
        if ($this->profilingDb) {
            Craft::$app->getDb()->enableProfiling = $this->restoreProfiling;
            $this->profilingDb = false;
        }
    }

    /**
     * @return array{0: float, 1: int}
     */
    private function database(): array
    {
        if (!$this->profilingDb) {
            return [0.0, 0];
        }

        $timings = array_slice($this->timings(), $this->profileOffset);

        $total = 0.0;

        foreach ($timings as $timing) {
            $total += (float)($timing['duration'] ?? 0);
        }

        return [$total * 1000, count($timings)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function timings(): array
    {
        $logger = Craft::getLogger();

        if (!$logger instanceof Logger) {
            return [];
        }

        return array_values($logger->getProfiling(['yii\db\Command::query', 'yii\db\Command::execute']));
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
        if (!function_exists('getrusage')) {
            return 0.0;
        }

        $usage = @getrusage();

        if (!is_array($usage)) {
            return 0.0;
        }

        $user = ($usage['ru_utime.tv_sec'] ?? 0) + ($usage['ru_utime.tv_usec'] ?? 0) / 1_000_000;
        $system = ($usage['ru_stime.tv_sec'] ?? 0) + ($usage['ru_stime.tv_usec'] ?? 0) / 1_000_000;

        return (float)($user + $system);
    }

    public static function canMeasureCpu(): bool
    {
        return function_exists('getrusage') && is_array(@getrusage());
    }
}
