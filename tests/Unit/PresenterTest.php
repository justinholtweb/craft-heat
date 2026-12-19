<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Capacity\CapacityModel;
use JustinHoltWeb\Heat\Capacity\Projection;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Support\Presenter;

/**
 * The output contract shared by MCP, GraphQL and `--json`, pinned against a described machine.
 */
function heatProjection(): Projection
{
    return new CapacityModel(heatResources(), heatWorkload())->project([10, 100, 1000]);
}

it('shapes walls and rows with the agreed keys and rounding', function () {
    $data = Presenter::projection(heatProjection(), 'browsing');

    expect(array_keys($data))->toBe(['mix', 'costsSource', 'measuredAt', 'ceiling', 'comfortableVisitors', 'breakingVisitors', 'walls', 'rows', 'advice', 'warnings'])
        ->and(array_keys($data['ceiling']))->toBe(['resource', 'label', 'rps', 'servers', 'detail'])
        ->and(array_column($data['walls'], 'resource'))->each->toBeIn(['workers', 'cpu', 'database', 'db-connections'])
        ->and(array_keys($data['rows'][0]))->toBe(['visitors', 'rps', 'utilisation', 'p50Ms', 'p95Ms', 'inFlight', 'verdict'])
        ->and(array_column($data['rows'], 'verdict'))->each->toBeIn(['ok', 'queueing', 'failing'])
        ->and($data['costsSource'])->toBe('measured');

    $row = $data['rows'][0];
    expect($row['rps'])->toBe(round($row['rps'], 2))
        ->and($row['utilisation'])->toBe(round($row['utilisation'], 4))
        ->and($row['p95Ms'])->toBe(round($row['p95Ms'], 1));
});

it('joins each wall’s advice as paragraphs, one per ranked wall', function () {
    $projection = heatProjection();
    $advice = Presenter::advice($projection);

    expect($advice)->toHaveCount(count($projection->bottlenecks))
        ->and($advice[0]['body'])->toStartWith($projection->bottlenecks[0]->summary."\n\n");
});

it('keeps every legacy --json key and adds the presenter’s', function () {
    $projection = heatProjection();
    $json = Presenter::capacityJson($projection, 'launch', null, 'heat-load 1.0.0', ['A warning.']);

    expect(array_keys($json))->toBe([
        ...array_keys($projection->toArray()),
        'mix', 'costsSource', 'measuredAt', 'client', 'ceiling', 'comfortableVisitors', 'breakingVisitors', 'walls', 'advice',
    ])->and($json['client'])->toBe('heat-load 1.0.0')
        ->and($json['rows'][0])->toHaveKey('throughput');
});

it('describes assumptions in the agreed shape', function () {
    expect(array_keys(Presenter::assumptions(heatProjection())))
        ->toBe(['thinkTimeSeconds', 'workers', 'cores', 'memoryMb', 'connections', 'queryParallelism', 'requestTimeoutSeconds', 'notes']);
});

it('lists every mix, none of them Pro-only', function () {
    expect(array_column(Presenter::mixes(), 'handle'))->toBe(array_keys(Presets::mixes()))
        ->and(array_column(Presenter::mixes(), 'proOnly'))->each->toBeFalse();
});

it('turns an unlimited ceiling into null rather than INF', function () {
    $cached = heatCost(['bypassesPhp' => true]);
    $projection = new CapacityModel(heatResources(), heatWorkload([['cost' => $cached, 'weight' => 1.0]]))->project([10]);

    expect(Presenter::status($projection, 'browsing', 'pro', null, null)['ceiling'])->toBe(['rps' => null, 'resource' => null, 'label' => null]);
});
