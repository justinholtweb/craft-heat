<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Capacity\CapacityModel;
use JustinHoltWeb\Heat\Capacity\Verdict;
use JustinHoltWeb\Heat\Data\Workload;

/**
 * The described machine used by most of these tests:
 *
 *   12 PHP workers, 4 cores, 8 GB free, a database on its own host with 4 cores and 151 connections
 *   a request: 200ms wall, of which 80ms is the database, so 120ms is CPU; 48 MB; no outbound calls
 *   a visitor: pauses 10 seconds between pages
 *
 * which gives four ceilings that can be worked out on paper — 12/0.2 = 60 rps of workers, 4/0.12 =
 * 33.3 of CPU, 4/0.08 = 50 of database, 150/0.2 = 750 of connections — and that is the point. If
 * the model cannot reproduce arithmetic anyone can check by hand, nothing it says about ten
 * thousand visitors is worth reading.
 */
function heatModel(?Workload $workload = null, array $resourceOverrides = []): CapacityModel
{
    return new CapacityModel(heatResources($resourceOverrides), $workload ?? heatWorkload());
}

it('computes each ceiling as servers divided by demand', function () {
    $centers = collect(heatModel()->centers())->keyBy(fn ($center) => $center->key);

    expect($centers['workers']->ceiling())->toEqualWithDelta(60.0, 1e-9)
        ->and($centers['cpu']->ceiling())->toEqualWithDelta(33.333333, 1e-5)
        ->and($centers['database']->ceiling())->toEqualWithDelta(50.0, 1e-9)
        ->and($centers['db-connections']->ceiling())->toEqualWithDelta(750.0, 1e-9);
});

it('takes the smallest ceiling as the answer', function () {
    expect(heatModel()->maxThroughput())->toEqualWithDelta(33.333333, 1e-5);
});

it('ranks every resource in the order it gives out', function () {
    $keys = array_map(fn ($b) => $b->key(), heatModel()->bottlenecks());

    expect($keys)->toBe(['cpu', 'database', 'workers', 'db-connections']);
});

it('charges database CPU to the web tier only when they share a machine', function () {
    // 120ms of its own CPU plus 60% of 80ms of the database's = 168ms, so 4 cores gives 23.8 rps
    // rather than 33.3. Moving the database off the box is worth 40% here without touching a query.
    $shared = heatModel(null, ['databaseSharesHost' => true]);

    expect($shared->maxThroughput())->toEqualWithDelta(4 / 0.168, 1e-5)
        ->and($shared->maxThroughput())->toBeLessThan(heatModel()->maxThroughput());
});

it('turns visitors into requests through the think time', function () {
    // Ten people, each waiting 10s plus a 200ms page, is just under one request per second — not
    // ten. This factor of a hundred is the whole reason the model is closed rather than open.
    $row = heatModel()->row(10);

    expect($row->throughput)->toEqualWithDelta(10 / 10.2, 1e-3)
        ->and($row->verdict)->toBe(Verdict::Ok);
});

it('serves an idle site at its unloaded speed', function () {
    $row = heatModel()->row(5);

    expect($row->meanSeconds)->toEqualWithDelta(0.2, 1e-3)
        ->and($row->p95Seconds)->toBeGreaterThan($row->p50Seconds);
});

it('never promises more throughput than the ceiling, however many people arrive', function () {
    foreach ([1000, 10000, 100000, 1000000] as $users) {
        expect(heatModel()->throughputAt($users))->toBeLessThanOrEqual(33.333334);
    }
});

it('keeps throughput rising and never falling as load grows', function () {
    $model = heatModel();
    $previous = 0.0;

    foreach ([1, 10, 50, 100, 250, 500, 1000, 5000, 20000] as $users) {
        $throughput = $model->throughputAt($users);

        expect($throughput)->toBeGreaterThanOrEqual($previous - 1e-9);
        $previous = $throughput;
    }
});

it('turns extra load into latency once throughput has flattened', function () {
    $model = heatModel();

    $light = $model->row(50);
    $heavy = $model->row(5000);

    expect($heavy->throughput)->toBeGreaterThan($light->throughput)
        ->and($heavy->meanSeconds)->toBeGreaterThan($light->meanSeconds * 10)
        // Past saturation the ceiling is fixed, so response time is (N / X) - Z: linear in N.
        ->and($heavy->meanSeconds)->toEqualWithDelta(5000 / $heavy->throughput - 10, 1e-6);
});

it('keeps throughput and response time consistent with each other', function () {
    // Little's law for a closed system: N = X · (Z + R). A model that computed the two separately
    // would eventually disagree with itself at exactly the load someone was making a decision at.
    foreach ([10, 100, 1000, 10000] as $users) {
        $row = heatModel()->row($users);

        expect($row->throughput * (10 + $row->meanSeconds))->toEqualWithDelta((float) $users, 1e-3);
    }
});

it('degrades through queueing before it fails', function () {
    $model = heatModel();

    $comfortable = $model->comfortableUsers();
    $breaking = $model->breakingUsers();

    expect($comfortable)->toBeGreaterThan(0)
        ->and($breaking)->not->toBeNull()
        ->and($breaking)->toBeGreaterThan($comfortable)
        ->and($model->row($comfortable)->verdict)->toBe(Verdict::Ok)
        ->and($model->row($comfortable + 1)->verdict)->not->toBe(Verdict::Ok)
        ->and($model->row($breaking)->verdict)->toBe(Verdict::Failing)
        ->and($model->row($breaking - 1)->verdict)->not->toBe(Verdict::Failing);
});

it('says why it failed rather than only that it did', function () {
    $row = heatModel()->row(100000);

    expect($row->verdict)->toBe(Verdict::Failing)
        ->and($row->notes)->not->toBeEmpty()
        ->and(implode(' ', $row->notes))->toContain('502');
});

it('projects the ladder in ascending order whatever order it was given', function () {
    $projection = heatModel()->project([500, 10, 100]);

    expect(array_map(fn ($row) => $row->users, $projection->rows))->toBe([10, 100, 500]);
});

it('models the pool RAM allows rather than the pool that was configured', function () {
    // 400 workers configured, 1 GB free, 48 MB a request: the machine supports 21, and the
    // configured number describes a box that cannot exist.
    $model = heatModel(null, ['phpWorkers' => 400, 'availableMemoryMb' => 1024.0]);

    $workers = collect($model->centers())->firstWhere('key', 'workers');

    expect($workers->servers)->toBe(21.0)
        ->and($model->project()->warnings)->toContain(
            'pm.max_children (400) is larger than RAM supports (21). Heat models the smaller number, because the larger one does not describe a machine that can exist — under load the pool will fork past available memory rather than queueing.'
        );
});

it('refuses to draw conclusions about an origin no request reaches', function () {
    $workload = heatWorkload([
        ['cost' => heatCost(['wallMs' => 8, 'bypassesPhp' => true]), 'weight' => 1.0],
    ]);

    $projection = heatModel($workload)->project([100, 10000]);

    expect($projection->maxThroughput)->toBe(INF)
        ->and($projection->rowFor(10000)->verdict)->toBe(Verdict::Ok)
        ->and(implode(' ', $projection->warnings))->toContain('says nothing at all about what the origin can take');
});

it('flags an expensive minority the pool is not sized for', function () {
    $workload = heatWorkload([
        ['cost' => heatCost(['key' => 'page', 'memoryMb' => 40]), 'weight' => 95.0],
        ['cost' => heatCost(['key' => 'import', 'memoryMb' => 400]), 'weight' => 5.0],
    ]);

    expect(implode(' ', heatModel($workload)->project()->warnings))
        ->toContain('enough expensive requests arriving together can still exhaust RAM');
});

it('carries the guesses it made into the result', function () {
    $model = heatModel(heatWorkload([
        ['cost' => heatCost(['label' => 'A page', 'source' => 'estimated']), 'weight' => 1.0],
    ]));

    $projection = $model->project();

    expect($projection->isMeasured())->toBeFalse()
        ->and(implode(' ', $projection->warnings))->toContain('Never measured: A page')
        ->and($projection->assumptions)->not->toBeEmpty();
});

it('survives a workload with nothing in it', function () {
    $projection = heatModel(new Workload('Empty', []))->project([10, 1000]);

    expect($projection->maxThroughput)->toBe(INF)
        ->and($projection->rows)->toHaveCount(2);
});

it('puts the boundaries on the default ladder so the interesting region cannot be skipped', function () {
    // Without this the ladder can step from 250 visitors (fine) to 500 (in ruins) and never show
    // the range in between, which is the only range anybody is actually asking about.
    $model = heatModel();
    $projection = $model->project();

    $users = array_map(fn ($row) => $row->users, $projection->rows);

    expect($users)->toContain($model->comfortableUsers())
        ->and($users)->toContain($model->breakingUsers())
        ->and($users)->toBe(array_values(array_unique($users)))
        ->and($projection->rowFor($model->comfortableUsers())->verdict)->toBe(Verdict::Ok);
});

it('leaves an explicitly requested ladder exactly as asked for', function () {
    $projection = heatModel()->project([100, 200]);

    expect(array_map(fn ($row) => $row->users, $projection->rows))->toBe([100, 200]);
});
