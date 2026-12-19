<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Data\Measurement;
use JustinHoltWeb\Heat\Measure\PassLog;

/**
 * Reading a client's report: the one place a response becomes a measurement, for either client.
 * Pure — the recorded fixtures stand in for heat-load, so no binary is needed.
 */
function heatLog(string $fixture = 'heat-load-results.jsonl'): PassLog
{
    $log = new PassLog(['maxRequests' => 400, 'maxRunSeconds' => 120, 'abortErrorRate' => 0.25]);

    foreach (file(heatFixture($fixture)) ?: [] as $line) {
        $log->consumeLine($line);
    }

    return $log;
}

it('reads the plan and client from the start line', function () {
    $log = heatLog();

    expect($log->planId)->toBe('__PLAN_ID__')
        ->and($log->clientVersion)->toBe('1.0.0')
        ->and($log->started)->toBeTrue()
        ->and($log->ended)->toBeTrue()
        ->and($log->clientSeconds)->toBe(21.4);
});

it('counts warm-ups and sign-in requests toward the budget but never as samples', function () {
    $log = heatLog();

    // 9 floor + 1 warm-up + 18 uncached + 18 cached + 3 sign-in.
    expect($log->requests)->toBe(49)
        ->and($log->floorSamples())->toHaveCount(9)
        ->and($log->samples())->toHaveCount(36);
});

it('decodes the raw metrics header through Measurement::fromResponse', function () {
    $uncached = array_values(array_filter(heatLog()->samples(), fn (Measurement $m) => $m->scenario === 'anon-uncached'));

    expect($uncached[0]->wallMs)->toBe(200.0)
        ->and($uncached[0]->cpuMs)->toBe(100.0)
        ->and($uncached[0]->clientMs)->toBe(205.0)
        ->and($uncached[0]->servedByProxy)->toBeFalse()
        ->and($uncached[12]->queries)->toBe(85);
});

it('reads a missing metrics header as served ahead of PHP', function () {
    $cached = array_values(array_filter(heatLog()->samples(), fn (Measurement $m) => $m->scenario === 'anon-cached' && $m->isUsable()));

    expect($cached)->not->toBeEmpty()
        ->and($cached[0]->servedByProxy)->toBeTrue()
        ->and($cached[0]->wallMs)->toBe($cached[0]->clientMs);
});

it('tallies a transport error reported with a null status and trace', function () {
    $log = heatLog();

    expect($log->failures)->toBe(1)
        ->and($log->failureReasons)->toBe(['Get "https://localhost/": context deadline exceeded' => 1])
        ->and($log->failureSummary())->toBe('What went wrong: Get "https://localhost/": context deadline exceeded (×1).');

    $failed = array_values(array_filter($log->samples(), fn (Measurement $m) => ! $m->isUsable()));
    expect($failed)->toHaveCount(1)->and($failed[0]->status)->toBe(0);
});

it('wraps a skip reason in Heat’s own sentence', function () {
    expect(heatLog()->skipped)->toBe([
        'user — the throwaway account could not sign in (login returned 403). A site with two-factor authentication, a required user field or a custom login flow will do this; the logged-in path is the expensive one, so it is worth setting up a way to measure it.',
    ]);
});

it('prices the floor from origin-served floor samples', function () {
    expect(heatLog()->floorMs())->toEqualWithDelta(220 / 7, 0.0001);
});

it('writes Heat 5’s note for each stop reason', function () {
    $log = heatLog('heat-load-stopped.jsonl');

    expect($log->stopReason)->toBe('maxRequests')
        ->and($log->notes)->toBe(['Stopped at the 400-request limit; some scenarios have fewer samples than asked for.']);

    $log = new PassLog(['maxRequests' => 400, 'maxRunSeconds' => 120, 'abortErrorRate' => 0.25]);
    $log->consume(['type' => 'stop', 'reason' => 'somethingNew', 'message' => 'Interrupted.']);
    expect($log->notes)->toBe(['The client stopped early: Interrupted.']);
});

it('refuses a line that is not an event, and ignores event types it does not know', function () {
    $log = new PassLog(['maxRequests' => 400, 'maxRunSeconds' => 120, 'abortErrorRate' => 0.25]);
    $log->consumeLine('{"type":"telemetry","anything":1}');

    expect($log->requests)->toBe(0)
        ->and(fn () => $log->consumeLine('not json'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $log->consumeLine('{"no":"type"}'))->toThrow(InvalidArgumentException::class, 'A result line has no "type".');
});
