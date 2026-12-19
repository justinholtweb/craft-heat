<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Data;

/**
 * Everything a measurement pass found, including what it could not find out.
 *
 * The notes are not commentary. A pass that could not read CPU time, or whose "uncached" scenario
 * came back served by a CDN anyway, or that skipped the editor probe because the site is production,
 * has produced numbers that mean something different from the ones it would otherwise have produced.
 * Carrying that alongside the costs is the only way the projection built on them can be read
 * correctly a month later.
 */
final class MeasurementRun
{
    /** The built-in PHP client, as `client` names it. */
    public const CLIENT_PHP = 'php';

    /**
     * @param  array<string, ScenarioCost>  $costs  Keyed by scenario key.
     * @param  list<Measurement>  $samples  Every sample taken, in order.
     * @param  array<string, array{samples: int, usable: int, failed: int, proxied: int, p50: float, p95: float, min: float, max: float}>  $spreads
     * @param  list<string>  $notes  What happened, and what it means for the numbers.
     * @param  list<string>  $skipped  Scenario keys that were not measured, and why.
     * @param  float  $requestFloorMs  What a Craft request costs before doing any work of its own.
     * @param  float  $durationSeconds  How long the whole pass took.
     * @param  int  $requests  How many HTTP requests were sent.
     * @param  string  $client  What sent them: `heat-load 1.0.0`, or `php` for the built-in client. A
     *                          pass is only comparable with another taken by the same kind of client, so it travels
     *                          with the costs into the report.
     */
    public function __construct(
        public readonly array $costs = [],
        public readonly array $samples = [],
        public readonly array $spreads = [],
        public readonly array $notes = [],
        public readonly array $skipped = [],
        public readonly float $requestFloorMs = 0.0,
        public readonly float $durationSeconds = 0.0,
        public readonly int $requests = 0,
        public readonly bool $aborted = false,
        public readonly string $client = self::CLIENT_PHP,
    ) {}

    public function measured(string $key): bool
    {
        return isset($this->costs[$key]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'costs' => array_map(static fn (ScenarioCost $cost): array => $cost->toArray(), $this->costs),
            'spreads' => $this->spreads,
            'notes' => $this->notes,
            'skipped' => $this->skipped,
            'requestFloorMs' => $this->requestFloorMs,
            'durationSeconds' => $this->durationSeconds,
            'requests' => $this->requests,
            'aborted' => $this->aborted,
            'client' => $this->client,
            // Individual samples are deliberately not stored. A pass takes a few hundred, they are
            // only interesting while the spread is being read, and keeping them would put megabytes
            // of noise in the database for every run.
        ];
    }
}
