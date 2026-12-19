<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Capacity;

/**
 * One rung of the ladder: what happens at a given number of simultaneous people.
 *
 * Response time here is derived from Little's law rather than from the queueing formula that
 * produced the throughput — N people who each pause for Z seconds and wait R seconds must, by
 * definition, be completing N / (Z + R) requests per second. Turning that around to get R from a
 * throughput Heat already believes keeps the two numbers in the row from ever contradicting each
 * other, which a model that computed them separately would eventually do at exactly the load level
 * someone was about to make a decision at.
 */
final class ProjectionRow
{
    /**
     * @param  int  $users  Simultaneous people, not simultaneous requests.
     * @param  float  $throughput  Requests per second actually completed.
     * @param  float  $offeredThroughput  Requests per second these people would generate if the server
     *                                    never made them wait. The gap between this and $throughput is the load being shed into
     *                                    latency.
     * @param  float  $utilization  Fraction of the binding resource in use, 0–1.
     * @param  float  $meanSeconds  Mean response time.
     * @param  float  $p50Seconds  Median response time.
     * @param  float  $p95Seconds  95th percentile response time.
     * @param  float  $inFlight  Mean requests inside the server at once (Little's law).
     * @param  float  $queued  Of those, how many are waiting for a worker rather than running.
     * @param  string  $bottleneckKey  Which resource is the constraint at this load.
     * @param  list<string>  $notes  Anything specific that happens at this rung.
     */
    public function __construct(
        public readonly int $users,
        public readonly float $throughput,
        public readonly float $offeredThroughput,
        public readonly float $utilization,
        public readonly float $meanSeconds,
        public readonly float $p50Seconds,
        public readonly float $p95Seconds,
        public readonly float $inFlight,
        public readonly float $queued,
        public readonly Verdict $verdict,
        public readonly string $bottleneckKey,
        public readonly array $notes = [],
    ) {}

    /**
     * Response times and occupancy as nullable floats, for templates.
     *
     * A saturated projection produces genuine infinities — a system completing no requests keeps
     * every one of them forever — and those must not reach a report as the string "INF".
     */
    public function meanSecondsOrNull(): ?float
    {
        return is_finite($this->meanSeconds) ? $this->meanSeconds : null;
    }

    public function p50SecondsOrNull(): ?float
    {
        return is_finite($this->p50Seconds) ? $this->p50Seconds : null;
    }

    public function p95SecondsOrNull(): ?float
    {
        return is_finite($this->p95Seconds) ? $this->p95Seconds : null;
    }

    public function inFlightOrNull(): ?float
    {
        return is_finite($this->inFlight) ? $this->inFlight : null;
    }

    /** How much slower an average request is than it would be on an idle server. */
    public function slowdownFactor(float $baselineSeconds): float
    {
        if ($baselineSeconds <= 0.0) {
            return 1.0;
        }

        return $this->meanSeconds / $baselineSeconds;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'users' => $this->users,
            'throughput' => $this->throughput,
            'offeredThroughput' => $this->offeredThroughput,
            'utilization' => $this->utilization,
            'meanSeconds' => $this->meanSeconds,
            'p50Seconds' => $this->p50Seconds,
            'p95Seconds' => $this->p95Seconds,
            'inFlight' => $this->inFlight,
            'queued' => $this->queued,
            'verdict' => $this->verdict->value,
            'bottleneckKey' => $this->bottleneckKey,
            'notes' => $this->notes,
        ];
    }
}
