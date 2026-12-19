<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Data\Resources;
use JustinHoltWeb\Heat\Data\ScenarioCost;
use JustinHoltWeb\Heat\Data\Workload;
use JustinHoltWeb\Heat\Tests\TestCase;

/*
 |--------------------------------------------------------------------------
 | Suites
 |--------------------------------------------------------------------------
 |
 | Unit — plain PHP, no Craft application. The capacity model, the Erlang-C solver, the workload
 | arithmetic and the cost models are plain PHP over plain numbers by design, ported from Heat 5
 | unchanged, and their tests prove the numbers did not move.
 |
 | Feature — a real Craft 6 install with Heat installed, on in-memory SQLite
 | (CraftCms\Cms\Plugin\Testing\PluginTestCase), so nothing touches a shared database.
 |
 */

uses()->group('unit')->in('Unit');
uses(TestCase::class)->group('feature')->in('Feature');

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
 * @param  array<string, mixed>  $overrides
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
 *
 * @param  array<string, mixed>  $overrides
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
 * @param  list<array{cost: ScenarioCost, weight: float}>|null  $entries
 */
function heatWorkload(?array $entries = null, float $thinkTime = 10.0): Workload
{
    return new Workload(
        label: 'Test workload',
        entries: $entries ?? [['cost' => heatCost(), 'weight' => 1.0]],
        thinkTimeSeconds: $thinkTime,
    );
}

/** A recorded fixture's absolute path. */
function heatFixture(string $name): string
{
    return __DIR__.'/Fixtures/'.$name;
}
