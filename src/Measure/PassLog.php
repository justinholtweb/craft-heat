<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure;

use InvalidArgumentException;
use JsonException;
use JustinHoltWeb\Heat\Data\Measurement;
use JustinHoltWeb\Heat\Data\Presets;

/**
 * What a client reported, as it reported it: Heat 5's `PassLog`, ported line for line.
 *
 * Both clients speak the same event stream — `start`, `session`, `sample`, `skip`, `stop`, `end`,
 * one JSON object per line — and both are read here, by the same code. That is what guarantees the
 * built-in PHP client and `heat-load` produce identical {@see Measurement}s for identical responses:
 * there is only one place a response becomes a measurement, and it is {@see Measurement::fromResponse()},
 * exactly as in Heat 5.
 *
 * The bookkeeping Heat 5's pass kept as it went — how many requests, how many failed and why — is
 * rebuilt from the events rather than trusted from the client's `end` line, so a stream cut off
 * before its end still produces honest totals. The notes it writes are Heat 5's, in the same words.
 */
final class PassLog
{
    /** The scenario key of the phase that prices a bare Craft request. Not a Presets scenario. */
    public const string FLOOR = 'floor';

    public ?string $planId = null;

    /** The client's version, from its `start` line — null for the built-in PHP client. */
    public ?string $clientVersion = null;

    /** Requests sent, counting warm-ups and sign-in requests. */
    public int $requests = 0;

    /** Requests that failed: a transport error, or a status outside 200–399. */
    public int $failures = 0;

    /** @var array<string, int> Distinct reasons requests failed, and how often each happened. */
    public array $failureReasons = [];

    /** @var list<string> */
    public array $notes = [];

    /** @var list<string> */
    public array $skipped = [];

    public ?string $stopReason = null;

    /** Seconds the client says the pass took. */
    public ?float $clientSeconds = null;

    public bool $started = false;

    public bool $ended = false;

    /** @var list<Measurement> */
    private array $samples = [];

    /** @var list<Measurement> */
    private array $floor = [];

    /**
     * @param  array{maxRequests: int, maxRunSeconds: int, abortErrorRate: float}  $limits  The limits the notes quote.
     */
    public function __construct(private readonly array $limits) {}

    /**
     * Reads one line of `heat-load` output.
     *
     * @throws InvalidArgumentException for a line that is not a JSON event.
     */
    public function consumeLine(string $line): void
    {
        $line = trim($line);

        if ($line === '') {
            return;
        }

        try {
            $event = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Not a line of JSON: '.$e->getMessage(), 0, $e);
        }

        if (! is_array($event) || ! isset($event['type']) || ! is_string($event['type'])) {
            throw new InvalidArgumentException('A result line has no "type".');
        }

        $this->consume($event);
    }

    /**
     * @param  array<string, mixed>  $event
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
            // Unknown types are ignored rather than fatal: a newer client may report more than this
            // version of Heat knows how to use, and none of it changes what was measured.
            default => null,
        };
    }

    /**
     * Every measured scenario sample, in order. Warm-ups and the floor are not here.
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
     * What a bare Craft request costs: the trimmed mean wall time of the usable, origin-served
     * floor samples, both modes, as Heat 5 priced it. Null when none came back usable.
     */
    public function floorMs(): ?float
    {
        $usable = array_values(array_filter(
            $this->floor,
            static fn (Measurement $m): bool => $m->isUsable() && ! $m->servedByProxy,
        ));

        if ($usable === []) {
            return null;
        }

        return Aggregate::trimmedMean(array_map(static fn (Measurement $m): float => $m->wallMs, $usable));
    }

    /**
     * The failures, tallied, most common first.
     *
     * A pass that reports "9 of 12 requests failed" and stops has told the operator nothing they can
     * act on — the useful half is always *why*, and it is nearly always one reason repeated.
     */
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

        return 'What went wrong: '.implode('; ', $parts).'.';
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function start(array $event): void
    {
        $this->started = true;
        $this->planId = isset($event['planId']) ? (string) $event['planId'] : null;
        $this->clientVersion = isset($event['heatLoad']) && $event['heatLoad'] !== '' ? (string) $event['heatLoad'] : null;
    }

    private function session(): void
    {
        // Signing in costs requests, and the budget counts them, but a refused login is reported
        // through the skip that follows rather than as a failed sample.
        $this->requests++;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function sample(array $event): void
    {
        $this->requests++;

        $scenario = (string) ($event['scenario'] ?? '');
        $mode = (string) ($event['mode'] ?? Measurement::MODE_TIMING);
        $url = (string) ($event['url'] ?? '');
        // `heat-load` reports a transport error with `status: null`.
        $status = (int) ($event['status'] ?? 0);
        $error = isset($event['error']) && $event['error'] !== '' ? (string) $event['error'] : null;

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
                (float) ($event['clientMs'] ?? 0),
                Measurement::decodeMetrics(isset($event['metrics']) ? (string) $event['metrics'] : null),
            );
        }

        // Warm-ups count toward the budget and the failure tally, and are otherwise thrown away: they
        // describe a state the site is only in for one visitor.
        if (! empty($event['warmup'])) {
            return;
        }

        if ($scenario === self::FLOOR) {
            $this->floor[] = $measurement;

            return;
        }

        $this->samples[] = $measurement;
    }

    /**
     * A skipped phase. The client's reason is a short clause; the sentence around it is Heat's.
     *
     * @param  array<string, mixed>  $event
     */
    private function skip(array $event): void
    {
        $scenario = (string) ($event['scenario'] ?? '');
        $reason = rtrim(trim((string) ($event['reason'] ?? 'skipped')), '.');

        $skip = sprintf('%s — %s.', $scenario, $reason);

        if ($scenario === Presets::SCENARIO_USER) {
            $skip .= ' A site with two-factor authentication, a required user field or a custom login flow will do this; the logged-in path is the expensive one, so it is worth setting up a way to measure it.';
        }

        $this->skipped[] = $skip;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function stop(array $event): void
    {
        $this->stopReason = (string) ($event['reason'] ?? '');

        $this->notes[] = match ($this->stopReason) {
            'maxRequests' => sprintf('Stopped at the %d-request limit; some scenarios have fewer samples than asked for.', $this->limits['maxRequests']),
            'maxRunSeconds' => sprintf('Stopped at the %d-second time budget; some scenarios have fewer samples than asked for.', $this->limits['maxRunSeconds']),
            // Past a certain error rate the pass is no longer measuring the site, it is measuring
            // the error page — and doing so while whatever is wrong gets no quieter.
            'errorRate' => trim(sprintf(
                'Stopped: %d of %d requests failed, past the %d%% abort threshold. Nothing measured after that point would describe the site. %s',
                $this->failures,
                $this->requests,
                (int) round($this->limits['abortErrorRate'] * 100),
                $this->failureSummary(),
            )),
            default => 'The client stopped early: '.trim((string) ($event['message'] ?? $this->stopReason)),
        };
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function end(array $event): void
    {
        $this->ended = true;
        $this->clientSeconds = isset($event['durationSeconds']) ? (float) $event['durationSeconds'] : null;
    }

    private function recordFailure(string $reason): void
    {
        $this->failures++;
        $this->failureReasons[$reason] = ($this->failureReasons[$reason] ?? 0) + 1;
    }
}
