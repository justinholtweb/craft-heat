<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Data\ScenarioCost;
use JustinHoltWeb\Heat\Data\Workload;

it('normalises weights into shares regardless of what scale they were written on', function () {
    $workload = heatWorkload([
        ['cost' => heatCost(['key' => 'a']), 'weight' => 3.0],
        ['cost' => heatCost(['key' => 'b']), 'weight' => 1.0],
    ]);

    expect($workload->shares())->toBe(['a' => 0.75, 'b' => 0.25]);
});

it('splits wall time into CPU, database and external', function () {
    $cost = heatCost(['wallMs' => 300, 'dbMs' => 100, 'externalMs' => 50]);

    expect($cost->cpuMs())->toBe(150.0);
});

it('never credits negative CPU back when the parts overshoot the whole', function () {
    // Sampling noise puts database time above wall time. The honest answer is "no CPU worth
    // mentioning", not a negative number that quietly hands capacity back to the model.
    $cost = heatCost(['wallMs' => 100, 'dbMs' => 140]);

    expect($cost->cpuMs())->toBe(0.0);
});

it('charges a proxy-cache hit no worker time, CPU, queries or memory', function () {
    $cost = heatCost(['wallMs' => 8, 'dbMs' => 2, 'memoryMb' => 40, 'queries' => 3, 'bypassesPhp' => true]);

    expect($cost->phpWallMs())->toBe(0.0)
        ->and($cost->phpCpuMs())->toBe(0.0)
        ->and($cost->phpDbMs())->toBe(0.0)
        ->and($cost->phpMemoryMb())->toBe(0.0);
});

it('still counts a cache hit in the response time a visitor experiences', function () {
    // The visitor waited 8ms. That it cost the origin nothing does not make it instant for them.
    $workload = heatWorkload([
        ['cost' => heatCost(['key' => 'cached', 'wallMs' => 10, 'bypassesPhp' => true]), 'weight' => 1.0],
        ['cost' => heatCost(['key' => 'live', 'wallMs' => 210]), 'weight' => 1.0],
    ]);

    expect($workload->serviceSeconds())->toEqualWithDelta(0.110, 1e-9)
        ->and($workload->workerSeconds())->toEqualWithDelta(0.105, 1e-9);
});

it('sizes worker memory off the requests that actually take a worker', function () {
    // Nine cache hits and one real page. Averaging all ten would claim a worker needs 4.8 MB and
    // that the machine therefore supports two hundred of them — the error grows with how good the
    // cache is, which is exactly backwards.
    $workload = heatWorkload([
        ['cost' => heatCost(['key' => 'cached', 'memoryMb' => 0, 'bypassesPhp' => true]), 'weight' => 9.0],
        ['cost' => heatCost(['key' => 'live', 'memoryMb' => 48]), 'weight' => 1.0],
    ]);

    expect($workload->workerMemoryMb())->toBe(48.0)
        ->and($workload->proxyHitRate())->toBe(0.9);
});

it('reports the hungriest PHP-served request as the peak', function () {
    $workload = heatWorkload([
        ['cost' => heatCost(['key' => 'page', 'memoryMb' => 48]), 'weight' => 9.0],
        ['cost' => heatCost(['key' => 'save', 'memoryMb' => 220]), 'weight' => 1.0],
    ]);

    expect($workload->peakMemoryMb())->toBe(220.0);
});

it('swaps measured costs in by key and leaves the mix alone', function () {
    $workload = heatWorkload([
        ['cost' => heatCost(['key' => 'page', 'wallMs' => 200, 'source' => ScenarioCost::SOURCE_ESTIMATED]), 'weight' => 4.0],
        ['cost' => heatCost(['key' => 'other', 'wallMs' => 100, 'source' => ScenarioCost::SOURCE_ESTIMATED]), 'weight' => 1.0],
    ]);

    $updated = $workload->withMeasuredCosts([
        'page' => heatCost(['key' => 'page', 'wallMs' => 640]),
    ]);

    expect($updated->cost('page')->wallMs)->toBe(640.0)
        ->and($updated->cost('other')->wallMs)->toBe(100.0)
        ->and($updated->shares())->toBe($workload->shares());
});

it('knows which of its costs are still guesses', function () {
    $workload = heatWorkload([
        ['cost' => heatCost(['key' => 'measured']), 'weight' => 1.0],
        ['cost' => heatCost(['key' => 'guessed', 'source' => ScenarioCost::SOURCE_ESTIMATED]), 'weight' => 1.0],
    ]);

    expect($workload->isFullyMeasured())->toBeFalse()
        ->and($workload->estimatedCosts())->toHaveCount(1)
        ->and($workload->estimatedCosts()[0]->key)->toBe('guessed');
});

it('ignores an unmeasured scenario that carries no weight', function () {
    // A scenario switched off is not a hole in the evidence.
    $workload = heatWorkload([
        ['cost' => heatCost(['key' => 'measured']), 'weight' => 1.0],
        ['cost' => heatCost(['key' => 'unused', 'source' => ScenarioCost::SOURCE_ESTIMATED]), 'weight' => 0.0],
    ]);

    expect($workload->isFullyMeasured())->toBeTrue();
});

it('survives an empty mix without dividing by zero', function () {
    $workload = new Workload('Empty', []);

    expect($workload->shares())->toBe([])
        ->and($workload->serviceSeconds())->toBe(0.0)
        ->and($workload->workerMemoryMb())->toBe(0.0)
        ->and($workload->proxyHitRate())->toBe(0.0)
        ->and($workload->isFullyMeasured())->toBeFalse();
});

it('round-trips through an array', function () {
    $workload = heatWorkload([['cost' => heatCost(), 'weight' => 2.5]], 7.5);
    $restored = Workload::fromArray($workload->toArray());

    expect($restored->thinkTimeSeconds)->toBe(7.5)
        ->and($restored->serviceSeconds())->toBe($workload->serviceSeconds())
        ->and($restored->cost('page')->queries)->toBe(80);
});
