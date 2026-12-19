<?php

declare(strict_types=1);

use justinholtweb\heat\capacity\CapacityModel;
use justinholtweb\heat\capacity\Projection;
use justinholtweb\heat\helpers\Presenter;
use justinholtweb\heat\models\Presets;
use justinholtweb\heat\models\Resources;
use justinholtweb\heat\models\Run;

/**
 * The MCP tools, GraphQL and `heat/capacity --json` share these shapes, and so do Heat 5 and 6.
 * Renaming a key is a breaking change for every agent, query and script using it, so the keys —
 * and their order, since the two versions should serialise to the same bytes — are pinned here.
 */

function heatProjection(array $ladder = [10, 100, 1000]): Projection
{
    return (new CapacityModel(heatResources(), Presets::workload(Presets::MIX_LAUNCH)))->project($ladder);
}

it('pins the heat_status shape', function() {
    $data = Presenter::status(
        heatProjection(),
        'launch',
        'pro',
        new DateTime('2026-12-19T10:00:00+00:00'),
        'heat-load 1.0.0',
        ['A context warning.'],
        'https://example.test/admin/heat',
    );

    expect(array_keys($data))->toBe([
        'edition', 'costsSource', 'measuredAt', 'client', 'ceiling', 'comfortableVisitors', 'breakingVisitors',
        'mix', 'walls', 'warnings', 'url',
    ])
        ->and(array_keys($data['ceiling']))->toBe(['rps', 'resource', 'label'])
        ->and($data['costsSource'])->toBe('estimated')
        ->and($data['measuredAt'])->toBe('2026-12-19T10:00:00+00:00')
        ->and($data['client'])->toBe('heat-load 1.0.0')
        ->and($data['mix'])->toBe('launch')
        ->and($data['warnings'])->toContain('A context warning.')
        ->and($data['ceiling']['resource'])->toBe($data['walls'][0]['resource'])
        ->and($data['ceiling']['rps'])->toBe($data['walls'][0]['rps']);
});

it('pins the HeatProjection shape and its parts', function() {
    $data = Presenter::projection(heatProjection(), 'launch');

    expect(array_keys($data))->toBe([
        'mix', 'costsSource', 'measuredAt', 'ceiling', 'comfortableVisitors', 'breakingVisitors', 'walls', 'rows',
        'advice', 'warnings',
    ])
        ->and(array_keys($data['ceiling']))->toBe(['resource', 'label', 'rps', 'servers', 'detail'])
        ->and(array_keys($data['walls'][0]))->toBe(['resource', 'label', 'rps', 'servers', 'detail'])
        ->and(array_keys($data['rows'][0]))->toBe(['visitors', 'rps', 'utilisation', 'p50Ms', 'p95Ms', 'inFlight', 'verdict'])
        ->and(array_keys($data['advice'][0]))->toBe(['resource', 'title', 'body'])
        ->and(array_column($data['rows'], 'visitors'))->toBe([10, 100, 1000])
        ->and($data['measuredAt'])->toBeNull();
});

it('pins heat_project, which is a projection with its assumptions', function() {
    $data = Presenter::project(heatProjection(), 'launch');

    expect(array_keys($data))->toBe([
        'mix', 'costsSource', 'measuredAt', 'assumptions', 'ceiling', 'comfortableVisitors', 'breakingVisitors',
        'walls', 'rows', 'advice', 'warnings',
    ])
        ->and(array_keys($data['assumptions']))->toBe([
            'thinkTimeSeconds', 'workers', 'cores', 'memoryMb', 'connections', 'queryParallelism',
            'requestTimeoutSeconds', 'notes',
        ])
        ->and($data['assumptions']['workers'])->toBe(12)
        ->and($data['assumptions']['notes'])->not->toBeEmpty();
});

it('rounds numbers once, and never prints an infinity', function() {
    $rows = Presenter::projection(heatProjection([1, 100000]), 'launch')['rows'];

    foreach ($rows as $row) {
        foreach (['rps', 'utilisation', 'p50Ms', 'p95Ms', 'inFlight'] as $key) {
            expect($row[$key] === null || is_float($row[$key]))->toBeTrue();
        }
    }

    expect($rows[1]['verdict'])->toBe('failing')
        ->and(Presenter::number(INF, 2))->toBeNull()
        ->and(Presenter::number(NAN, 2))->toBeNull()
        ->and(Presenter::number(41.23456, 2))->toBe(41.23)
        ->and(Presenter::number(7, 1))->toBe(7.0);

    // Every value has to survive JSON encoding: an INF would make json_encode fail outright.
    expect(json_encode(Presenter::projection(heatProjection([1, 100000]), 'launch'), JSON_THROW_ON_ERROR))->toBeString();
});

it('writes advice as the summary followed by each step', function() {
    $projection = heatProjection();
    $first = $projection->bottleneck();
    $advice = Presenter::advice($projection)[0];

    expect($advice['resource'])->toBe($first->key())
        ->and($advice['title'])->toBe($first->title)
        ->and($advice['body'])->toStartWith($first->summary)
        ->and(substr_count($advice['body'], "\n\n"))->toBe(count($first->steps));
});

it('pins the run summary shape', function() {
    $run = new Run(
        id: 7,
        label: 'Before the release',
        mix: 'launch',
        environment: 'production',
        measured: true,
        maxThroughput: 41.23456,
        comfortableUsers: 294,
        breakingUsers: 416,
        bottleneck: 'workers',
        dateCreated: new DateTime('2026-12-19T10:00:00+00:00'),
    );

    expect(Presenter::run($run, 'https://example.test/admin/heat/runs/7'))->toBe([
        'id' => 7,
        'mix' => 'launch',
        'ceilingRps' => 41.23,
        'resource' => 'workers',
        'comfortableVisitors' => 294,
        'breakingVisitors' => 416,
        'costsSource' => 'measured',
        'dateCreated' => '2026-12-19T10:00:00+00:00',
        'url' => 'https://example.test/admin/heat/runs/7',
    ]);
});

it('lists every preset mix, none of them Pro-only', function() {
    $mixes = Presenter::mixes();

    expect(array_column($mixes, 'handle'))->toBe(array_keys(Presets::mixes()))
        ->and(array_keys($mixes[0]))->toBe(['handle', 'label', 'description', 'proOnly'])
        ->and(array_unique(array_column($mixes, 'proOnly')))->toBe([false]);

    foreach ($mixes as $mix) {
        expect($mix['description'])->not->toBe('');
    }
});

it('says how each machine value was found, overrides included', function() {
    $resources = heatResources()->withOverrides(['phpWorkers' => 64]);

    $data = Presenter::machine(
        Resources::fromArray(array_merge($resources->toArray(), [
            'sources' => array_merge($resources->sources, ['dbCores' => Resources::SOURCE_INFERRED]),
        ])),
        [
            'server' => ['cpuSource' => 'cgroup v2 quota', 'memorySource' => '/proc/meminfo'],
            'php' => ['poolFile' => '/etc/php/8.3/fpm/pool.d/www.conf', 'memoryLimitMb' => 256.0, 'listenBacklog' => 511],
            'database' => ['driver' => 'mysql', 'coreSource' => 'same host as PHP'],
            'craft' => ['devMode' => true, 'runQueueAutomatically' => false, 'cacheClass' => 'yii\caching\FileCache'],
        ],
        [['key' => 'devMode', 'level' => 'critical', 'message' => 'devMode is on.']],
        ['phpWorkers'],
    );

    $values = array_column($data['values'], null, 'key');

    expect(array_keys($data))->toBe(['values', 'craft'])
        ->and(array_keys($data['values'][0]))->toBe(['key', 'label', 'value', 'unit', 'provenance', 'source'])
        ->and($values['phpWorkers']['provenance'])->toBe('override')
        ->and($values['phpWorkers']['value'])->toBe(64)
        ->and($values['phpWorkers']['source'])->toBe('Heat’s settings')
        ->and($values['cpuCores']['provenance'])->toBe('read')
        ->and($values['cpuCores']['source'])->toBe('cgroup v2 quota')
        ->and($values['dbCores']['provenance'])->toBe('inferred')
        ->and($values['dbMaxConnections']['source'])->toBe('mysql max_connections')
        ->and($values['requestTimeoutSeconds']['provenance'])->toBe('inferred')
        ->and($data['craft'])->toBe([
            ['key' => 'devMode', 'value' => true, 'concern' => 'devMode is on.'],
            ['key' => 'runQueueAutomatically', 'value' => false, 'concern' => null],
            ['key' => 'cacheClass', 'value' => 'yii\caching\FileCache', 'concern' => null],
        ]);
});

it('says what the overview says above a projection, when it applies', function() {
    expect(Presenter::contextWarnings(true, false))->toBe([])
        ->and(Presenter::contextWarnings(false, false)[0])->toStartWith('Lite models visitor traffic only.')
        ->and(Presenter::contextWarnings(true, true)[0])->toStartWith('These costs were measured on a different environment');
});

it('keeps every key heat/capacity --json has always printed, and only adds to it', function() {
    $projection = heatProjection([1, 100000]);
    $legacy = $projection->toArray();
    $data = Presenter::capacityJson($projection, 'launch', null, 'php', ['A context warning.']);

    expect(array_slice(array_keys($data), 0, count($legacy)))->toBe(array_keys($legacy))
        ->and(array_slice(array_keys($data), count($legacy)))->toBe([
            'mix', 'costsSource', 'measuredAt', 'client', 'ceiling', 'comfortableVisitors', 'breakingVisitors', 'walls', 'advice',
        ])
        // The old keys keep their old shapes, which heat-load validate --projection reads.
        ->and(array_keys($data['rows'][0]))->toBe(array_keys($legacy['rows'][0]))
        ->and($data['rows'][0]['users'])->toBe(1)
        ->and($data['warnings'])->toBe($legacy['warnings'])
        ->and($data['assumptions'])->toBe($legacy['assumptions'])
        ->and($data['client'])->toBe('php');

    // …and, unlike before, it can always be encoded.
    expect(json_encode($data, JSON_THROW_ON_ERROR))->toBeString();
});
