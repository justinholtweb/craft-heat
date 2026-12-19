<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Data\Resources;

it('caps the worker pool at what RAM supports', function () {
    // 2 GB and 128 MB a request: sixteen workers, whatever the pool file claims.
    $resources = heatResources(['phpWorkers' => 40, 'availableMemoryMb' => 2048.0]);

    expect($resources->memoryLimitedWorkers(128.0))->toBe(16)
        ->and($resources->effectiveWorkers(128.0))->toBe(16)
        ->and($resources->isOverProvisioned(128.0))->toBeTrue();
});

it('leaves a pool alone when there is memory for it', function () {
    $resources = heatResources(['phpWorkers' => 12, 'availableMemoryMb' => 8192.0]);

    expect($resources->effectiveWorkers(48.0))->toBe(12)
        ->and($resources->isOverProvisioned(48.0))->toBeFalse();
});

it('does not pretend to know a memory limit it could not read', function () {
    $resources = heatResources(['phpWorkers' => 40, 'availableMemoryMb' => 0.0]);

    expect($resources->memoryLimitedWorkers(128.0))->toBe(PHP_INT_MAX)
        ->and($resources->effectiveWorkers(128.0))->toBe(40)
        ->and($resources->isOverProvisioned(128.0))->toBeFalse();
});

it('subtracts reserved database connections', function () {
    $resources = heatResources(['dbMaxConnections' => 151, 'dbReservedConnections' => 3]);

    expect($resources->usableDbConnections())->toBe(148);
});

it('treats a stated value as better evidence than a probed one', function () {
    // Somebody typed --workers=64 because that is what production runs. That is a fact, not an
    // inference, and the report should stop hedging about it.
    $resources = Resources::fromArray([
        'phpWorkers' => 10,
        'sources' => ['phpWorkers' => Resources::SOURCE_INFERRED],
    ]);

    expect($resources->guessedFields())->toContain('phpWorkers');

    $overridden = $resources->withOverrides(['phpWorkers' => 64]);

    expect($overridden->phpWorkers)->toBe(64)
        ->and($overridden->wasRead('phpWorkers'))->toBeTrue()
        ->and($overridden->guessedFields())->not->toContain('phpWorkers')
        ->and($overridden->notes)->toHaveCount(1);
});

it('ignores overrides for fields that do not exist', function () {
    $resources = heatResources()->withOverrides(['nonsense' => 5, 'phpWorkers' => 20]);

    expect($resources->phpWorkers)->toBe(20)
        ->and($resources->notes)->toHaveCount(1);
});

it('names every field it had to guess at', function () {
    $resources = Resources::fromArray([
        'sources' => [
            'phpWorkers' => Resources::SOURCE_READ,
            'cpuCores' => Resources::SOURCE_READ,
        ],
    ]);

    expect($resources->guessedFields())->toBe(['availableMemoryMb', 'dbMaxConnections', 'dbCores']);
});
