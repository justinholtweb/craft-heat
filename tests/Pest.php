<?php

declare(strict_types=1);

use justinholtweb\heat\models\Resources;
use justinholtweb\heat\models\ScenarioCost;
use justinholtweb\heat\models\Workload;

/*
 |--------------------------------------------------------------------------
 | Suites
 |--------------------------------------------------------------------------
 |
 | Unit — plain PHP, no Craft application.
 |
 */

uses()->group('unit')->in('Unit');

/*
 |--------------------------------------------------------------------------
 | Helpers
 |--------------------------------------------------------------------------
 |
 | Describing a machine and a workload in one line each, so a test can be read as the scenario it
 | is about rather than as ten lines of constructor.
 |
 */

/**
 * @param array<string, mixed> $overrides
 */
function heatResources(array $overrides = []): Resources
{
    return Resources::fromArray(array_merge([
        'phpWorkers' => 12,
        'cpuCores' => 4.0,
        'availableMemoryMb' => 8192.0,
        'phpMemoryLimitMb' => 256.0,
        'dbMaxConnections' => 151,
        'dbReservedConnections' => 1,
        'dbCores' => 4.0,
        'databaseSharesHost' => false,
        'listenBacklog' => 511,
        'requestTimeoutSeconds' => 60.0,
        'sources' => [
            'phpWorkers' => Resources::SOURCE_READ,
            'cpuCores' => Resources::SOURCE_READ,
            'availableMemoryMb' => Resources::SOURCE_READ,
            'dbMaxConnections' => Resources::SOURCE_READ,
            'dbCores' => Resources::SOURCE_READ,
        ],
    ], $overrides));
}

/**
 * A one-scenario workload, for tests that care about the arithmetic rather than the mix.
 */
function heatCost(array $overrides = []): ScenarioCost
{
    return ScenarioCost::fromArray(array_merge([
        'key' => 'page',
        'label' => 'A page',
        'actor' => ScenarioCost::ACTOR_ANONYMOUS,
        'wallMs' => 200.0,
        'dbMs' => 80.0,
        'externalMs' => 0.0,
        'memoryMb' => 48.0,
        'queries' => 80,
        'bypassesPhp' => false,
        'source' => ScenarioCost::SOURCE_MEASURED,
        'samples' => 20,
    ], $overrides));
}

/**
 * @param list<array{cost: ScenarioCost, weight: float}>|null $entries
 */
function heatWorkload(?array $entries = null, float $thinkTime = 10.0): Workload
{
    return new Workload(
        label: 'Test workload',
        entries: $entries ?? [['cost' => heatCost(), 'weight' => 1.0]],
        thinkTimeSeconds: $thinkTime,
    );
}
