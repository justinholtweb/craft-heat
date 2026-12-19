<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Data;

/**
 * The traffic being simulated: a weighted mix of request kinds, plus how fast the people making
 * them actually click.
 *
 * The think time is not a detail. Almost every "can my site handle 10,000 users?" conversation goes
 * wrong in the same place — 10,000 concurrent *visitors* is not 10,000 concurrent *requests*. A
 * visitor reading a page for ten seconds and then clicking is making 0.1 requests per second, so
 * ten thousand of them offer roughly a thousand requests per second, and the difference between
 * those two numbers is a factor of a hundred in the size of server you buy. Heat models people,
 * asks how long they pause, and derives the request rate — rather than quietly assuming the
 * terrifying answer.
 *
 * Weights are relative, not percentages: a mix of 90 cached, 10 uncached and 1 editor means what it
 * looks like, and adding a fourth kind does not require rebalancing the other three.
 */
final class Workload
{
    /**
     * How much of a database's busy time is CPU rather than waiting on disk.
     *
     * Only matters when the database shares a box with PHP, where its CPU has to come out of the
     * same cores. With a warm InnoDB buffer pool most query time is parsing, planning and walking
     * rows in memory rather than reading from disk, so the majority of it is genuinely CPU — but
     * "most" is a judgement, and it is stated here as one number in one place so that a reader who
     * disagrees can see exactly what it changes.
     */
    public const DB_CPU_FRACTION = 0.6;

    /** A visitor reading a page before clicking the next one, in seconds. */
    public const DEFAULT_THINK_TIME = 10.0;

    /**
     * @param  string  $label  Human name for the report.
     * @param  list<array{cost: ScenarioCost, weight: float}>  $entries
     * @param  float  $thinkTimeSeconds  Mean pause between one request finishing and the same person
     *                                   making the next. Zero would model a bot, not a visitor.
     */
    public function __construct(
        public readonly string $label,
        public readonly array $entries,
        public readonly float $thinkTimeSeconds = self::DEFAULT_THINK_TIME,
    ) {}

    /**
     * @param  list<array{cost: ScenarioCost, weight: float}>  $entries
     */
    public function withEntries(array $entries): self
    {
        return new self($this->label, $entries, $this->thinkTimeSeconds);
    }

    public function withThinkTime(float $seconds): self
    {
        return new self($this->label, $this->entries, $seconds);
    }

    /**
     * Replaces the estimated costs with measured ones, matched by key, leaving the mix untouched.
     *
     * A measurement pass answers "what does this page cost"; it has no opinion about how much of
     * your traffic goes there. Keeping those separate is what lets the same measurements be
     * re-projected against a Black Friday mix without measuring anything again.
     *
     * @param  array<string, ScenarioCost>  $measured  Keyed by scenario key.
     */
    public function withMeasuredCosts(array $measured): self
    {
        $entries = [];

        foreach ($this->entries as $entry) {
            $key = $entry['cost']->key;
            $entries[] = [
                'cost' => $measured[$key] ?? $entry['cost'],
                'weight' => $entry['weight'],
            ];
        }

        return $this->withEntries($entries);
    }

    /**
     * Drops every scenario belonging to the given actors.
     *
     * This is the Lite/Pro boundary, expressed as arithmetic rather than as a feature flag
     * somewhere in a controller: Lite models what visitors do to a site, Pro also models what the
     * people running it do. Written here because it is a *workload* question and because a boundary
     * that lives in plain PHP is one the tests can hold to account — the harness always runs as Pro,
     * which makes the Lite path the least-exercised code in the plugin.
     *
     * @param  list<string>  $actors  ScenarioCost::ACTOR_* values.
     */
    public function withoutActors(array $actors): self
    {
        return $this->withEntries(array_values(array_filter(
            $this->entries,
            static fn (array $entry): bool => ! in_array($entry['cost']->actor, $actors, true),
        )));
    }

    /** Total of the raw weights. Zero when the mix is empty or every weight is zero. */
    public function totalWeight(): float
    {
        $total = 0.0;

        foreach ($this->entries as $entry) {
            $total += max(0.0, $entry['weight']);
        }

        return $total;
    }

    /**
     * The mix as fractions summing to 1, keyed by scenario key.
     *
     * @return array<string, float>
     */
    public function shares(): array
    {
        $total = $this->totalWeight();

        if ($total <= 0.0) {
            return [];
        }

        $shares = [];

        foreach ($this->entries as $entry) {
            $shares[$entry['cost']->key] = max(0.0, $entry['weight']) / $total;
        }

        return $shares;
    }

    /** @return list<ScenarioCost> */
    public function costs(): array
    {
        return array_map(static fn (array $entry): ScenarioCost => $entry['cost'], $this->entries);
    }

    public function cost(string $key): ?ScenarioCost
    {
        foreach ($this->entries as $entry) {
            if ($entry['cost']->key === $key) {
                return $entry['cost'];
            }
        }

        return null;
    }

    /**
     * Weighted mean of one per-request quantity across the whole mix.
     *
     * @param  callable(ScenarioCost): float  $extract
     */
    public function weightedMean(callable $extract): float
    {
        $total = $this->totalWeight();

        if ($total <= 0.0) {
            return 0.0;
        }

        $sum = 0.0;

        foreach ($this->entries as $entry) {
            $sum += max(0.0, $entry['weight']) * $extract($entry['cost']);
        }

        return $sum / $total;
    }

    /**
     * Mean response time an average request sees with the server otherwise idle, in seconds.
     *
     * Includes proxy-cache hits, because a visitor's experience includes them — this is the number
     * latency grows *from*, not a capacity figure.
     */
    public function serviceSeconds(): float
    {
        return $this->weightedMean(static fn (ScenarioCost $c): float => $c->wallMs) / 1000;
    }

    /** Mean seconds a PHP worker is held per request in the mix. */
    public function workerSeconds(): float
    {
        return $this->weightedMean(static fn (ScenarioCost $c): float => $c->phpWallMs()) / 1000;
    }

    /** Mean web-tier CPU seconds per request in the mix. */
    public function cpuSeconds(): float
    {
        return $this->weightedMean(static fn (ScenarioCost $c): float => $c->phpCpuMs()) / 1000;
    }

    /** Mean database busy-seconds per request in the mix. */
    public function databaseSeconds(): float
    {
        return $this->weightedMean(static fn (ScenarioCost $c): float => $c->phpDbMs()) / 1000;
    }

    /** Mean seconds per request spent blocked on an outbound call. */
    public function externalSeconds(): float
    {
        return $this->weightedMean(static fn (ScenarioCost $c): float => $c->bypassesPhp ? 0.0 : $c->externalMs) / 1000;
    }

    /**
     * Mean memory a PHP worker needs, counted only over the requests that reach PHP.
     *
     * Averaging proxy-cache hits into this would size the worker pool off requests that never
     * allocate a worker, and the error runs in the dangerous direction: the more effective your
     * cache, the more workers Heat would claim your RAM supports.
     */
    public function workerMemoryMb(): float
    {
        $phpWeight = 0.0;
        $sum = 0.0;

        foreach ($this->entries as $entry) {
            if ($entry['cost']->bypassesPhp) {
                continue;
            }

            $weight = max(0.0, $entry['weight']);
            $phpWeight += $weight;
            $sum += $weight * $entry['cost']->memoryMb;
        }

        return $phpWeight > 0.0 ? $sum / $phpWeight : 0.0;
    }

    /** The hungriest request in the mix that reaches PHP — what a worker must be sized for. */
    public function peakMemoryMb(): float
    {
        $peak = 0.0;

        foreach ($this->entries as $entry) {
            if ($entry['cost']->bypassesPhp) {
                continue;
            }

            $peak = max($peak, $entry['cost']->memoryMb);
        }

        return $peak;
    }

    /** Share of traffic served without touching PHP at all, 0–1. */
    public function proxyHitRate(): float
    {
        $total = $this->totalWeight();

        if ($total <= 0.0) {
            return 0.0;
        }

        $cached = 0.0;

        foreach ($this->entries as $entry) {
            if ($entry['cost']->bypassesPhp) {
                $cached += max(0.0, $entry['weight']);
            }
        }

        return $cached / $total;
    }

    public function meanQueries(): float
    {
        return $this->weightedMean(static fn (ScenarioCost $c): float => (float) ($c->bypassesPhp ? 0 : $c->queries));
    }

    /** True when every scenario carrying weight was actually measured. */
    public function isFullyMeasured(): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry['weight'] > 0.0 && ! $entry['cost']->isMeasured()) {
                return false;
            }
        }

        return $this->entries !== [];
    }

    /** @return list<ScenarioCost> Scenarios carrying weight whose costs are still guesses. */
    public function estimatedCosts(): array
    {
        $estimated = [];

        foreach ($this->entries as $entry) {
            if ($entry['weight'] > 0.0 && ! $entry['cost']->isMeasured()) {
                $estimated[] = $entry['cost'];
            }
        }

        return $estimated;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'thinkTimeSeconds' => $this->thinkTimeSeconds,
            'entries' => array_map(static fn (array $entry): array => [
                'cost' => $entry['cost']->toArray(),
                'weight' => $entry['weight'],
            ], $this->entries),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $entries = [];

        foreach ((array) ($data['entries'] ?? []) as $entry) {
            $entries[] = [
                'cost' => ScenarioCost::fromArray((array) ($entry['cost'] ?? [])),
                'weight' => (float) ($entry['weight'] ?? 0),
            ];
        }

        return new self(
            label: (string) ($data['label'] ?? ''),
            entries: $entries,
            thinkTimeSeconds: (float) ($data['thinkTimeSeconds'] ?? self::DEFAULT_THINK_TIME),
        );
    }
}
