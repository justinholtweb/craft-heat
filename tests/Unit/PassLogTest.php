<?php

declare(strict_types=1);

use justinholtweb\heat\measure\PassLog;
use justinholtweb\heat\models\Measurement;
use justinholtweb\heat\models\Presets;

/**
 * Recorded heat-load output, read back into measurements. The fixture is what a real run looks
 * like on the wire (loadgen/PROTOCOL.md §1.2): a floor, a warmup, an HTTP 503, a page answered by a
 * cache, a timeout, a refused login and an event type this version does not know.
 */

function heatRecordedLog(): PassLog
{
    $log = new PassLog(['maxRequests' => 400, 'maxRunSeconds' => 120, 'abortErrorRate' => 0.25]);

    foreach (file(__DIR__ . '/../fixtures/heat-load-results.jsonl') as $line) {
        $log->consumeLine($line);
    }

    return $log;
}

it('reads who ran the plan', function() {
    $log = heatRecordedLog();

    expect($log->planId)->toBe('a1b2c3d4e5f6a7b8')
        ->and($log->clientVersion)->toBe('1.0.0')
        ->and($log->started)->toBeTrue()
        ->and($log->ended)->toBeTrue()
        ->and($log->clientSeconds)->toBe(11.4);
});

it('counts warmup and sign-in requests, but never as samples', function() {
    $log = heatRecordedLog();
    $scenarios = array_map(fn(Measurement $m) => $m->scenario, $log->samples());

    expect($log->requests)->toBe(13)
        ->and($log->samples())->toHaveCount(5)
        ->and($scenarios)->toBe(['anon-uncached', 'anon-uncached', 'anon-uncached', 'anon-cached', 'anon-cached'])
        ->and($log->floorSamples())->toHaveCount(4);
});

it('decodes the raw metrics header exactly as the built-in client would', function() {
    $sample = heatRecordedLog()->samples()[0];
    $line = json_decode(file(__DIR__ . '/../fixtures/heat-load-results.jsonl')[6], true);

    $direct = Measurement::fromResponse(
        $line['scenario'],
        $line['mode'],
        $line['url'],
        $line['status'],
        (float)$line['clientMs'],
        json_decode(base64_decode($line['metrics']), true),
    );

    expect($sample)->toEqual($direct)
        ->and($sample->wallMs)->toBe(182.4)
        ->and($sample->cpuMs)->toBe(90.0)
        ->and($sample->dbMs)->toBe(60.0)
        ->and($sample->queries)->toBe(80)
        ->and($sample->memoryMb)->toBe(48.0)
        ->and($sample->clientMs)->toBe(190.2)
        ->and($sample->servedByProxy)->toBeFalse();
});

it('reads a response with no metrics header as served ahead of PHP', function() {
    $cached = heatRecordedLog()->samples()[3];

    expect($cached->servedByProxy)->toBeTrue()
        ->and($cached->wallMs)->toBe(8.5)
        ->and($cached->isUsable())->toBeTrue();
});

it('keeps an error status as an unusable sample, and a transport error as a failure', function() {
    $samples = heatRecordedLog()->samples();

    expect($samples[1]->status)->toBe(503)
        ->and($samples[1]->isUsable())->toBeFalse()
        ->and($samples[4]->error)->toBe('Get "https://example.test/": context deadline exceeded')
        ->and($samples[4]->isUsable())->toBeFalse();
});

it('tallies failures by reason, most common first', function() {
    $log = heatRecordedLog();

    expect($log->failures)->toBe(2)
        ->and($log->failureReasons)->toBe(['HTTP 503' => 1, 'Get "https://example.test/": context deadline exceeded' => 1])
        ->and($log->failureSummary())->toStartWith('What went wrong: ');
});

it('prices a bare request from the floor phase', function() {
    // Trimmed mean of the four usable, origin-served floor samples: 28, 30, 32 and 31.
    expect(heatRecordedLog()->floorMs())->toEqualWithDelta(30.25, 1e-9);
});

it('explains a refused login, with what usually causes it', function() {
    $skipped = heatRecordedLog()->skipped;

    expect($skipped)->toHaveCount(1)
        ->and($skipped[0])->toStartWith('user — the throwaway account could not sign in (login returned 403).')
        ->and($skipped[0])->toContain('two-factor authentication');
});

it('explains each reason a client stops, in the words the pass has always used', function() {
    $limits = ['maxRequests' => 50, 'maxRunSeconds' => 30, 'abortErrorRate' => 0.25];

    foreach ([
        'maxRequests' => 'Stopped at the 50-request limit',
        'maxRunSeconds' => 'Stopped at the 30-second time budget',
        'errorRate' => 'past the 25% abort threshold',
    ] as $reason => $expected) {
        $log = new PassLog($limits);
        $log->consume(['type' => 'stop', 'reason' => $reason, 'message' => '…']);

        expect($log->stopReason)->toBe($reason)
            ->and($log->notes[0])->toContain($expected);
    }
});

it('refuses a line that is not JSON, and ignores blank lines and unknown events', function() {
    $log = new PassLog(['maxRequests' => 1, 'maxRunSeconds' => 1, 'abortErrorRate' => 0.5]);

    $log->consumeLine('');
    $log->consumeLine("   \n");
    $log->consumeLine('{"type":"telemetry","x":1}');

    expect($log->requests)->toBe(0)
        ->and(fn() => $log->consumeLine('heat-load: connecting…'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $log->consumeLine('{"no":"type"}'))->toThrow(InvalidArgumentException::class);
});

it('decodes metrics headers the one way, and nothing else', function() {
    $payload = base64_encode((string)json_encode(['wallMs' => 12.5]));

    expect(Measurement::decodeMetrics($payload))->toBe(['wallMs' => 12.5])
        ->and(Measurement::decodeMetrics(null))->toBeNull()
        ->and(Measurement::decodeMetrics(''))->toBeNull()
        ->and(Measurement::decodeMetrics('not base64!'))->toBeNull()
        ->and(Measurement::decodeMetrics(base64_encode('"a string"')))->toBeNull();
});

it('leaves workload scenarios ready for the costs', function() {
    $keys = array_unique(array_map(fn(Measurement $m) => $m->scenario, heatRecordedLog()->samples()));

    expect(array_diff($keys, array_keys(Presets::scenarios())))->toBe([]);
});
