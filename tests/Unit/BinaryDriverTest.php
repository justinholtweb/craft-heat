<?php

declare(strict_types=1);

use justinholtweb\heat\measure\drivers\BinaryDriver;
use justinholtweb\heat\measure\drivers\HeatLoadUnavailable;
use justinholtweb\heat\measure\PassLog;
use justinholtweb\heat\measure\Plan;

/**
 * Spawning heat-load, without heat-load: each test writes a small shell script that behaves the
 * way the real binary does — reads a plan on stdin, writes JSON Lines to stdout — or the way it
 * fails. What is under test is the plumbing: argv rather than a shell, the plan on stdin, stdout
 * parsed as it arrives, stderr kept for the error, and the hard time limit.
 */

function heatTempDir(): string
{
    $dir = sys_get_temp_dir() . '/heat-binary-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);

    return $dir;
}

function heatFakeBinary(string $dir, string $body, string $name = 'heat-load'): string
{
    $path = $dir . '/' . $name;
    file_put_contents($path, "#!/bin/sh\n" . $body . "\n");
    chmod($path, 0755);

    return $path;
}

function heatBinaryPlan(int $maxRunSeconds = 120): Plan
{
    return Plan::build(
        'a1b2c3d4e5f6a7b8', 'Heat test', new DateTimeImmutable(), 900, 'test', 'X-Heat-Probe', 'X-Heat-Metrics',
        ['timing' => 't', 'composition' => 'c'], Plan::client('ua', true),
        ['maxRequests' => 400, 'maxRunSeconds' => $maxRunSeconds, 'abortErrorRate' => 0.25],
        [Plan::phase('anon-uncached', ['https://example.test/'], [], 0, 1, 0)],
    );
}

beforeEach(function() {
    if (!BinaryDriver::procOpenAvailable()) {
        $this->markTestSkipped('proc_open() is disabled here.');
    }
});

it('sends the plan on stdin, with argv rather than a shell, and reads JSON Lines back', function() {
    $dir = heatTempDir();
    $fixture = realpath(__DIR__ . '/../fixtures/heat-load-results.jsonl');
    $binary = heatFakeBinary($dir, sprintf('cat > %1$s/stdin.json; printf "%%s\n" "$@" > %1$s/argv.txt; cat %2$s', $dir, $fixture));

    $plan = heatBinaryPlan();
    $driver = new BinaryDriver($binary);
    $log = new PassLog($plan->limits());
    $driver->run($plan, [$log, 'consume']);

    expect(file_get_contents($dir . '/stdin.json'))->toBe($plan->toJson())
        ->and(file($dir . '/argv.txt', FILE_IGNORE_NEW_LINES))->toBe(['run', '--plan', '-'])
        ->and($driver->name())->toBe('heat-load 1.0.0')
        ->and($log->requests)->toBe(13)
        ->and($log->samples())->toHaveCount(5)
        ->and($log->ended)->toBeTrue();
});

it('ignores lines on stdout that are not results, and counts them', function() {
    $dir = heatTempDir();
    $binary = heatFakeBinary($dir, 'cat > /dev/null; echo "warming up"; echo \'{"type":"start","planId":"p","heatLoad":"1.2.3"}\'; echo \'{"type":"end","requests":0}\'');

    $events = [];
    $driver = new BinaryDriver($binary);
    $driver->run(heatBinaryPlan(), function(array $event) use (&$events) {
        $events[] = $event['type'];
    });

    expect($events)->toBe(['start', 'end'])
        ->and($driver->invalidLines())->toBe(1);
});

it('reports a binary that exits before running anything as unavailable, with its stderr', function() {
    $dir = heatTempDir();
    $binary = heatFakeBinary($dir, 'cat > /dev/null; echo "plan expired at 10:15" >&2; exit 3');

    expect(fn() => (new BinaryDriver($binary))->run(heatBinaryPlan(), fn() => null))
        ->toThrow(HeatLoadUnavailable::class, 'heat-load exited with code 3 before running anything: plan expired at 10:15');
});

it('treats a failure after the run has started as a failure, not as unavailable', function() {
    $dir = heatTempDir();
    $binary = heatFakeBinary($dir, 'cat > /dev/null; echo \'{"type":"start","planId":"p","heatLoad":"1.0.0"}\'; echo "boom" >&2; exit 1');

    $thrown = null;

    try {
        (new BinaryDriver($binary))->run(heatBinaryPlan(), fn() => null);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($thrown)->not->toBeInstanceOf(HeatLoadUnavailable::class)
        ->and($thrown->getMessage())->toBe('heat-load exited with code 1: boom');
});

it('stops a binary that runs past the time limit, keeping what it reported', function() {
    $dir = heatTempDir();
    $binary = heatFakeBinary($dir, 'cat > /dev/null; echo \'{"type":"start","planId":"p","heatLoad":"1.0.0"}\'; sleep 30');

    $events = [];
    $started = microtime(true);

    $thrown = null;

    try {
        (new BinaryDriver($binary, 0))->run(heatBinaryPlan(1), function(array $e) use (&$events) {
            $events[] = $e['type'];
        });
    } catch (RuntimeException $e) {
        $thrown = $e;
    }

    expect($thrown?->getMessage())->toContain('was still running 1 seconds in')
        ->and($events)->toBe(['start'])
        ->and(microtime(true) - $started)->toBeLessThan(10.0);
});

it('finds the binary: configured path only, else HEAT_LOAD_BINARY, vendor/bin, then the PATH', function() {
    $dir = heatTempDir();
    mkdir($dir . '/vendor-bin');
    mkdir($dir . '/path-a');
    mkdir($dir . '/path-b');

    $onPath = heatFakeBinary($dir . '/path-b', 'exit 0');
    file_put_contents($dir . '/path-a/heat-load', 'not executable');
    $explicit = heatFakeBinary($dir, 'exit 0', 'custom-heat-load');

    $path = $dir . '/path-a' . PATH_SEPARATOR . $dir . '/path-b';

    expect(BinaryDriver::locate(null, null, $dir . '/vendor-bin', $path)['path'])->toBe($onPath);

    $inVendor = heatFakeBinary($dir . '/vendor-bin', 'exit 0');

    expect(BinaryDriver::locate(null, null, $dir . '/vendor-bin', $path)['path'])->toBe($inVendor)
        ->and(BinaryDriver::locate(null, $explicit, $dir . '/vendor-bin', $path)['path'])->toBe($explicit)
        ->and(BinaryDriver::locate($explicit, null, $dir . '/vendor-bin', $path)['path'])->toBe($explicit);

    // A configured path that is not runnable is not quietly swapped for another binary.
    $missing = BinaryDriver::locate($dir . '/nope', null, $dir . '/vendor-bin', $path);

    expect($missing['path'])->toBeNull()
        ->and($missing['looked'])->toBe([$dir . '/nope']);
});

it('accepts only an existing, executable regular file', function() {
    $dir = heatTempDir();
    file_put_contents($dir . '/plain', 'x');

    expect(BinaryDriver::isRunnable($dir))->toBeFalse()
        ->and(BinaryDriver::isRunnable($dir . '/plain'))->toBeFalse()
        ->and(BinaryDriver::isRunnable($dir . '/missing'))->toBeFalse()
        ->and(BinaryDriver::isRunnable(heatFakeBinary($dir, 'exit 0')))->toBeTrue();
});
