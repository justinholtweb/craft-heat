<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure;

use JustinHoltWeb\Heat\Data\Measurement;
use JustinHoltWeb\Heat\Data\ScenarioCost;

/**
 * Turning a pile of samples into the one number the model needs.
 *
 * Two decisions here carry more weight than the arithmetic.
 *
 * **The mean, trimmed — not the median.** Capacity is throughput, and throughput arithmetic wants
 * the *mean* service time: if a request occupies a worker for a mean of 200ms, the pool completes
 * five a second, and that stays true however lumpy the distribution is. A median would understate
 * the cost of exactly the site whose problem is that one page in twenty is dreadful. But a raw mean
 * lets a single GC pause, a neighbouring container, or a laptop deciding to index something move the
 * answer by twenty percent, so the extremes are trimmed off both ends first. Trimmed both ends, not
 * just the top: an implausibly fast sample is as much a measurement artifact as a slow one.
 *
 * **Timing and composition come from different passes.** Yii's query profiler has to render the raw
 * SQL of every statement to use as its profiling token, which is real work charged to the request
 * being measured — on a page running two hundred queries it is not a rounding error. So wall, CPU
 * and memory are taken with profiling *off*, and query count and database time with it *on*. The
 * database timing is measured around execution itself and is unaffected either way, so the two sets
 * compose without needing to be reconciled. A tool whose measurement inflates the thing it measures
 * is the exact failure this exists to avoid.
 */
final class Aggregate
{
    /** Share of samples discarded from each end before averaging. */
    public const TRIM_FRACTION = 0.1;

    /** Below this many samples, trimming would throw away more signal than noise. */
    public const MIN_SAMPLES_TO_TRIM = 5;

    /**
     * Mean of the values with the extremes at both ends removed.
     *
     * @param  list<float>  $values
     */
    public static function trimmedMean(array $values): float
    {
        $values = array_values(array_filter($values, static fn (float $v): bool => is_finite($v)));

        if ($values === []) {
            return 0.0;
        }

        sort($values);

        $count = count($values);

        if ($count >= self::MIN_SAMPLES_TO_TRIM) {
            $trim = max(1, (int) floor($count * self::TRIM_FRACTION));
            $kept = array_slice($values, $trim, $count - 2 * $trim);

            // Trimming can only leave nothing if the fraction is misconfigured, but a silent
            // division by zero here would surface as a capacity of infinity.
            if ($kept !== []) {
                $values = $kept;
            }
        }

        return array_sum($values) / count($values);
    }

    /**
     * @param  list<float>  $values
     */
    public static function median(array $values): float
    {
        $values = array_values(array_filter($values, static fn (float $v): bool => is_finite($v)));

        if ($values === []) {
            return 0.0;
        }

        sort($values);

        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1
            ? $values[$middle]
            : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * @param  list<float>  $values
     */
    public static function percentile(array $values, float $percentile): float
    {
        $values = array_values(array_filter($values, static fn (float $v): bool => is_finite($v)));

        if ($values === []) {
            return 0.0;
        }

        sort($values);

        $rank = ($percentile / 100) * (count($values) - 1);
        $low = (int) floor($rank);
        $high = (int) ceil($rank);

        if ($low === $high) {
            return $values[$low];
        }

        return $values[$low] + ($values[$high] - $values[$low]) * ($rank - $low);
    }

    /**
     * Builds the cost the capacity model will use from everything measured for one scenario.
     *
     * @param  list<Measurement>  $samples  Both modes, mixed; they are separated here.
     */
    public static function cost(string $key, string $label, string $actor, array $samples): ?ScenarioCost
    {
        $usable = array_values(array_filter($samples, static fn (Measurement $m): bool => $m->isUsable()));

        if ($usable === []) {
            return null;
        }

        $proxied = array_values(array_filter($usable, static fn (Measurement $m): bool => $m->servedByProxy));
        $origin = array_values(array_filter($usable, static fn (Measurement $m): bool => ! $m->servedByProxy));

        // A scenario is "served ahead of PHP" when most of its requests were. Anything less than
        // most means the cache is unreliable for this page, and modelling it as free would be the
        // optimistic lie that makes a launch fail.
        $bypassesPhp = count($proxied) > count($origin);

        if ($bypassesPhp) {
            return new ScenarioCost(
                key: $key,
                label: $label,
                actor: $actor,
                // Client-side time is all there is for a request the origin never saw, and it is the
                // right number: it is what the visitor waited.
                wallMs: self::trimmedMean(array_map(static fn (Measurement $m): float => $m->clientMs, $proxied)),
                bypassesPhp: true,
                source: ScenarioCost::SOURCE_MEASURED,
                samples: count($usable),
            );
        }

        $timing = self::inMode($origin, Measurement::MODE_TIMING) ?: $origin;
        $composition = self::inMode($origin, Measurement::MODE_COMPOSITION) ?: $origin;

        $wall = self::trimmedMean(array_map(static fn (Measurement $m): float => $m->wallMs, $timing));
        $cpu = self::trimmedMean(array_map(static fn (Measurement $m): float => $m->cpuMs, $timing));
        $memory = self::trimmedMean(array_map(static fn (Measurement $m): float => $m->memoryMb, $timing));
        $db = self::trimmedMean(array_map(static fn (Measurement $m): float => $m->dbMs, $composition));
        $queries = (int) round(self::median(array_map(static fn (Measurement $m): float => (float) $m->queries, $composition)));

        return new ScenarioCost(
            key: $key,
            label: $label,
            actor: $actor,
            wallMs: $wall,
            dbMs: min($db, $wall),
            // Whatever the worker spent neither computing nor waiting on the database: an outbound
            // API call, a lock, a slow disk. Derived rather than measured because there is no way to
            // instrument "blocked on someone else's server" generically — but it is exactly the time
            // that consumes a worker while consuming nothing else, so leaving it out would hide the
            // most dangerous cost a request can have.
            externalMs: max(0.0, $wall - $cpu - $db),
            memoryMb: $memory,
            queries: $queries,
            bypassesPhp: false,
            source: ScenarioCost::SOURCE_MEASURED,
            samples: count($usable),
        );
    }

    /**
     * What the samples looked like, for the report.
     *
     * @param  list<Measurement>  $samples
     * @return array{samples: int, usable: int, failed: int, proxied: int, p50: float, p95: float, min: float, max: float}
     */
    public static function spread(array $samples): array
    {
        $usable = array_values(array_filter($samples, static fn (Measurement $m): bool => $m->isUsable()));
        $timing = self::inMode($usable, Measurement::MODE_TIMING) ?: $usable;
        $walls = array_map(static fn (Measurement $m): float => $m->wallMs, $timing);

        return [
            'samples' => count($samples),
            'usable' => count($usable),
            'failed' => count($samples) - count($usable),
            'proxied' => count(array_filter($usable, static fn (Measurement $m): bool => $m->servedByProxy)),
            'p50' => self::median($walls),
            'p95' => self::percentile($walls, 95),
            'min' => $walls === [] ? 0.0 : min($walls),
            'max' => $walls === [] ? 0.0 : max($walls),
        ];
    }

    /**
     * @param  list<Measurement>  $samples
     * @return list<Measurement>
     */
    private static function inMode(array $samples, string $mode): array
    {
        return array_values(array_filter($samples, static fn (Measurement $m): bool => $m->mode === $mode));
    }
}
