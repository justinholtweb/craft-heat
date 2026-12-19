<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Capacity\CapacityModel;
use JustinHoltWeb\Heat\Data\Workload;

/**
 * The advice is the product, so it is tested like one.
 *
 * Not the wording — the wording will change — but the judgements: that Heat spots the outbound call
 * eating the pool, that it refuses to recommend a bigger pool on a machine without the RAM for one,
 * and that it says when fixing the first bottleneck buys nothing because the second is right
 * behind it.
 */
function heatAdvice(Workload $workload, array $resourceOverrides = []): array
{
    $model = new CapacityModel(heatResources($resourceOverrides), $workload);
    $bottleneck = $model->bottleneck();

    return [
        'key' => $bottleneck->key(),
        'title' => $bottleneck->title,
        'summary' => $bottleneck->summary,
        'text' => $bottleneck->summary.' '.implode(' ', $bottleneck->steps),
    ];
}

it('names the outbound call holding the pool open', function () {
    // Three seconds a request, almost all of it waiting on somebody else's API. Twelve workers
    // serve four requests a second while the CPU sits idle — the failure that looks like nothing
    // is wrong.
    $advice = heatAdvice(heatWorkload([
        ['cost' => heatCost(['wallMs' => 3000, 'dbMs' => 50, 'externalMs' => 2800]), 'weight' => 1.0],
    ]));

    expect($advice['key'])->toBe('workers')
        ->and($advice['text'])->toContain('blocked on an outbound HTTP call')
        ->and($advice['text'])->toContain('93%');
});

it('refuses to recommend a bigger pool than the machine can hold', function () {
    $advice = heatAdvice(
        heatWorkload([['cost' => heatCost(['wallMs' => 2000, 'dbMs' => 100, 'externalMs' => 1800, 'memoryMb' => 256]), 'weight' => 1.0]]),
        ['phpWorkers' => 200, 'availableMemoryMb' => 4096.0],
    );

    expect($advice['key'])->toBe('workers')
        ->and($advice['text'])->toContain('Do not raise the pool')
        ->and($advice['text'])->toContain('OOM killer');
});

it('offers a bigger pool when there is room, and says where the gain stops', function () {
    $advice = heatAdvice(
        heatWorkload([['cost' => heatCost(['wallMs' => 1500, 'dbMs' => 60, 'externalMs' => 1400, 'memoryMb' => 40]), 'weight' => 1.0]]),
        ['phpWorkers' => 8, 'availableMemoryMb' => 8192.0],
    );

    expect($advice['key'])->toBe('workers')
        ->and($advice['text'])->toContain('Raising pm.max_children')
        ->and($advice['text'])->toContain('check the next wall before you do');
});

it('tells caching apart from the fixes that merely add capacity', function () {
    $advice = heatAdvice(
        heatWorkload([['cost' => heatCost(['wallMs' => 1200, 'dbMs' => 100, 'memoryMb' => 40]), 'weight' => 1.0]]),
        ['phpWorkers' => 2, 'cpuCores' => 8.0],
    );

    expect($advice['key'])->toBe('workers')
        ->and($advice['text'])->toContain('multiplies capacity')
        ->and($advice['text'])->toContain('Only 0% of the modelled traffic is served without touching PHP');
});

it('separates database parallelism from the connection limit', function () {
    // A query-heavy request on a two-core database. The connection limit is nowhere near binding,
    // and saying so is the point — raising it is the fix people reach for first.
    $advice = heatAdvice(
        heatWorkload([['cost' => heatCost(['wallMs' => 300, 'dbMs' => 260, 'queries' => 210]), 'weight' => 1.0]]),
        ['dbCores' => 2.0, 'cpuCores' => 16.0, 'phpWorkers' => 200],
    );

    expect($advice['key'])->toBe('database')
        ->and($advice['text'])->toContain('The limit is parallelism, not connections')
        ->and($advice['text'])->toContain('210 queries');
});

it('calls out eager-loading only when the query count justifies it', function () {
    $heavy = heatAdvice(
        heatWorkload([['cost' => heatCost(['wallMs' => 300, 'dbMs' => 260, 'queries' => 210]), 'weight' => 1.0]]),
        ['dbCores' => 2.0, 'cpuCores' => 16.0, 'phpWorkers' => 200],
    );

    $lean = heatAdvice(
        heatWorkload([['cost' => heatCost(['wallMs' => 300, 'dbMs' => 260, 'queries' => 6]), 'weight' => 1.0]]),
        ['dbCores' => 2.0, 'cpuCores' => 16.0, 'phpWorkers' => 200],
    );

    expect($heavy['text'])->toContain('eager-loading')
        ->and($lean['text'])->not->toContain('eager-loading');
});

it('explains a CPU wall in terms of what can be bought and what cannot', function () {
    $advice = heatAdvice(
        heatWorkload([['cost' => heatCost(['wallMs' => 400, 'dbMs' => 20]), 'weight' => 1.0]]),
        ['cpuCores' => 1.0, 'phpWorkers' => 60],
    );

    expect($advice['key'])->toBe('cpu')
        ->and($advice['text'])->toContain('OPcache')
        ->and($advice['text'])->toContain('doubling cores doubles it');
});

it('spots a worker pool sized past the connection limit', function () {
    $advice = heatAdvice(
        heatWorkload([['cost' => heatCost(['wallMs' => 200, 'dbMs' => 10, 'externalMs' => 180, 'memoryMb' => 20]), 'weight' => 1.0]]),
        ['phpWorkers' => 400, 'cpuCores' => 64.0, 'dbCores' => 64.0, 'dbMaxConnections' => 100, 'availableMemoryMb' => 65536.0],
    );

    expect($advice['key'])->toBe('db-connections')
        ->and($advice['text'])->toContain('Too many connections')
        ->and($advice['text'])->toContain('pooler');
});
