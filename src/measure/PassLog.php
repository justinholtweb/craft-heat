<?php

namespace justinholtweb\heat\measure;

use justinholtweb\heat\models\Measurement;
use justinholtweb\heat\models\Presets;

/**
 * What a client reported while running a plan, turned back into Heat's own terms.
 *
 * Both clients speak the same event stream — `start`, `session`, `sample`, `skip`, `stop`, `end`,
 * one JSON object each, as `heat-load` writes them to stdout — and both are read here, by the same
 * code. That is the guarantee the two drivers make identical measurements: the built-in PHP client
 * emits events rather than building measurements itself, so a response becomes a
 * {@see Measurement} through exactly one path, {@see Measurement::fromResponse()}, whichever
 * client received it.
 *
 * The bookkeeping mirrors what the pass has always kept. Warmup and sign-in requests count toward
 * the request total but are never samples; a failure is a transport error or a status outside
 * 200–399; and failures are tallied by reason, because "9 of 12 requests failed" is useless and
 * "HTTP 503 (×9)" is not.
 */
final class PassLog
{
    /** Scenario key the floor phase is reported under. Not a workload scenario, so never costed. */
    public const FLOOR = 'floor';

    public ?string $planId = null;

    /** The client's own version string, from the `start` event (`heat-load` only). */
    public ?string $clientVersion = null;

    public int $requests = 0;
    public int $failures = 0;

    /** @var array<string, int> */
    public array $failureReasons = [];

    /** @var list<string> */
    public array $notes = [];

    /** @var list<string> */
    public array $skipped = [];

    /** Why the client stopped early, if it did: `maxRequests`, `maxRunSeconds` or `errorRate`. */
    public ?string $stopReason = null;

    /** Seconds the client reported spending, from the `end` event. */
    public ?float $clientSeconds = null;

    public bool $started = false;
    public bool $ended = false;

    /** @var list<Measurement> Measured samples for workload scenarios, in order. */
    private array $samples = [];

    /** @var list<Measurement> */
    private array $floor = [];

    /**
     * @param array{maxRequests: int, maxRunSeconds: int, abortErrorRate: float} $limits The plan's
     *        limits, so a stop can be explained in the same words the pass has always used.
     */
    public function __construct(private readonly array $limits)
    {
    }

    /**
     * Reads one line of JSON Lines output. Blank lines are ignored.
     *
     * @throws \InvalidArgumentException if the line is not a JSON object with a `type`.
     */
    public function consumeLine(string $line): void
    {
        $line = trim($line);

        if ($line === '') {
            return;
        }

        try {
            $event = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Not a line of JSON: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($event) || !isset($event['type']) || !is_string($event['type'])) {
            throw new \InvalidArgumentException('A result line has no "type".');
        }

        $this->consume($event);
    }

    /**
     * Reads one event.
     *
     * @param array<string, mixed> $event
     */
    public function consume(array $event): void
    {
        match ($event['type'] ?? null) {
            'start' => $this->start($event),
            'session' => $this->session(),
            'sample' => $this->sample($event),
            'skip' => $this->skip($event),
            'stop' => $this->stop($event),
            'end' => $this->end($event),
            // Unknown types are ignored rather than fatal: a newer client may report more than
            // this version of Heat knows how to use, and none of it changes what was measured.
            default => null,
        };
    }

    /**
     * Measured samples for workload scenarios — warmup, sign-in and the floor excluded.
     *
     * @return list<Measurement>
     */
    public function samples(): array
    {
        return $this->samples;
    }

    /** @return list<Measurement> */
    public function floorSamples(): array
    {
        return $this->floor;
    }

    /**
     * What a Craft request costs before it does anything of its own, from the floor phase.
     *
     * Null when nothing usable came back. A request answered ahead of PHP does not count: it says
     * what a cache costs, not what Craft does.
     */
    public function floorMs(): ?float
    {
        $usable = array_values(array_filter(
            $this->floor,
            static fn(Measurement $m): bool => $m->isUsable() && !$m->servedByProxy,
        ));

        if ($usable === []) {
            return null;
        }

        return Aggregate::trimmedMean(array_map(static fn(Measurement $m): float => $m->wallMs, $usable));
    }

    /** The failures, tallied, most common first. */
    public function failureSummary(): string
    {
        if ($this->failureReasons === []) {
            return '';
        }

        $reasons = $this->failureReasons;
        arsort($reasons);

        $parts = [];

        foreach ($reasons as $reason => $count) {
            $parts[] = sprintf('%s (×%d)', $reason, $count);
        }

        return 'What went wrong: ' . implode('; ', $parts) . '.';
    }

    /**
     * @param array<string, mixed> $event
     */
    private function start(array $event): void
    {
        $this->started = true;
        $this->planId = isset($event['planId']) ? (string)$event['planId'] : null;
        $this->clientVersion = isset($event['heatLoad']) && $event['heatLoad'] !== '' ? (string)$event['heatLoad'] : null;
    }

    private function session(): void
    {
        // Signing in costs requests, and the budget counts them, but a refused login is reported
        // through the skip that follows rather than as a failed sample.
        $this->requests++;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function sample(array $event): void
    {
        $this->requests++;

        $scenario = (string)($event['scenario'] ?? '');
        $mode = (string)($event['mode'] ?? Measurement::MODE_TIMING);
        $url = (string)($event['url'] ?? '');
        $status = (int)($event['status'] ?? 0);
        $error = isset($event['error']) && $event['error'] !== '' ? (string)$event['error'] : null;

        if ($error !== null) {
            $this->recordFailure($error);
            $measurement = Measurement::failed($scenario, $mode, $url, $error);
        } else {
            if ($status < 200 || $status >= 400) {
                $this->recordFailure(sprintf('HTTP %d', $status));
            }

            $measurement = Measurement::fromResponse(
                $scenario,
                $mode,
                $url,
                $status,
                (float)($event['clientMs'] ?? 0),
                Measurement::decodeMetrics(isset($event['metrics']) ? (string)$event['metrics'] : null),
            );
        }

        if (!empty($event['warmup'])) {
            return;
        }

        if ($scenario === self::FLOOR) {
            $this->floor[] = $measurement;

            return;
        }

        $this->samples[] = $measurement;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function skip(array $event): void
    {
        $scenario = (string)($event['scenario'] ?? '');
        $reason = rtrim(trim((string)($event['reason'] ?? 'skipped')), '.');

        $skip = sprintf('%s — %s.', $scenario, $reason);

        if ($scenario === Presets::SCENARIO_USER) {
            $skip .= ' A site with two-factor authentication, a required user field or a custom login flow will do this; the logged-in path is the expensive one, so it is worth setting up a way to measure it.';
        }

        $this->skipped[] = $skip;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function stop(array $event): void
    {
        $this->stopReason = (string)($event['reason'] ?? '');

        $this->notes[] = match ($this->stopReason) {
            'maxRequests' => sprintf('Stopped at the %d-request limit; some scenarios have fewer samples than asked for.', $this->limits['maxRequests']),
            'maxRunSeconds' => sprintf('Stopped at the %d-second time budget; some scenarios have fewer samples than asked for.', $this->limits['maxRunSeconds']),
            // Past a certain error rate the pass is no longer measuring the site, it is measuring
            // the error page — and doing so while whatever is wrong gets no quieter.
            'errorRate' => trim(sprintf(
                'Stopped: %d of %d requests failed, past the %d%% abort threshold. Nothing measured after that point would describe the site. %s',
                $this->failures,
                $this->requests,
                (int)round($this->limits['abortErrorRate'] * 100),
                $this->failureSummary(),
            )),
            default => 'The client stopped early: ' . trim((string)($event['message'] ?? $this->stopReason)),
        };
    }

    /**
     * @param array<string, mixed> $event
     */
    private function end(array $event): void
    {
        $this->ended = true;
        $this->clientSeconds = isset($event['durationSeconds']) ? (float)$event['durationSeconds'] : null;
    }

    private function recordFailure(string $reason): void
    {
        $this->failures++;
        $this->failureReasons[$reason] = ($this->failureReasons[$reason] ?? 0) + 1;
    }
}
