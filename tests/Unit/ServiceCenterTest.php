<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Capacity\ServiceCenter;

it('is servers divided by demand and nothing more', function () {
    $center = new ServiceCenter('workers', 'PHP workers', 12.0, 0.2);

    expect($center->ceiling())->toEqualWithDelta(60.0, 1e-9)
        ->and($center->utilizationAt(30.0))->toEqualWithDelta(0.5, 1e-9)
        ->and($center->offeredLoadAt(30.0))->toEqualWithDelta(6.0, 1e-9);
});

it('imposes no limit when requests never touch it', function () {
    // A workload served entirely from a proxy cache asks nothing of the database.
    $center = new ServiceCenter('database', 'Database', 4.0, 0.0);

    expect($center->ceiling())->toBe(INF)
        ->and($center->utilizationAt(1000.0))->toBe(0.0);
});

it('keeps the ceiling exact when rounding fractional servers for the queue', function () {
    // A cgroup quota of 2.5 cores. Rounding to 3 without rescaling would hand the site 20% more
    // capacity than it has — so the demand moves by the same factor and the ceiling does not move
    // at all.
    $center = new ServiceCenter('cpu', 'CPU', 2.5, 0.1);

    expect($center->queueServers())->toBe(3)
        ->and($center->queueServers() / $center->queueDemand())->toEqualWithDelta($center->ceiling(), 1e-9);
});

it('gives a sub-single-core container one server rather than none', function () {
    $center = new ServiceCenter('cpu', 'CPU', 0.5, 0.1);

    expect($center->queueServers())->toBe(1)
        ->and($center->ceiling())->toEqualWithDelta(5.0, 1e-9)
        ->and($center->queueServers() / $center->queueDemand())->toEqualWithDelta(5.0, 1e-9);
});

it('has no capacity at all when it has no servers', function () {
    $center = new ServiceCenter('workers', 'PHP workers', 0.0, 0.2);

    expect($center->ceiling())->toBe(0.0)
        ->and($center->utilizationAt(1.0))->toBe(1.0);
});
