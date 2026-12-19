<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Data\Measurement;
use JustinHoltWeb\Heat\Data\ScenarioCost;
use JustinHoltWeb\Heat\Measure\Aggregate;

function heatSample(array $overrides = []): Measurement
{
    $data = array_merge([
        'scenario' => 'page',
        'mode' => Measurement::MODE_TIMING,
        'url' => 'https://example.test/',
        'status' => 200,
        'wallMs' => 200.0,
        'clientMs' => 210.0,
        'cpuMs' => 90.0,
        'dbMs' => 80.0,
        'queries' => 40,
        'memoryMb' => 48.0,
        'servedByProxy' => false,
        'error' => null,
    ], $overrides);

    return new Measurement(...$data);
}

it('averages, and ignores the extremes at both ends', function () {
    // Eighteen ordinary samples and two absurd ones. The mean would be dragged 45% by the pair; the
    // trimmed mean should not notice them.
    $values = array_fill(0, 18, 100.0);
    $values[] = 0.1;
    $values[] = 5000.0;

    expect(Aggregate::trimmedMean($values))->toEqualWithDelta(100.0, 1e-9);
});

it('does not trim away a small sample', function () {
    expect(Aggregate::trimmedMean([10.0, 20.0, 30.0]))->toEqualWithDelta(20.0, 1e-9)
        ->and(Aggregate::trimmedMean([42.0]))->toBe(42.0)
        ->and(Aggregate::trimmedMean([]))->toBe(0.0);
});

it('computes medians and percentiles', function () {
    expect(Aggregate::median([3.0, 1.0, 2.0]))->toBe(2.0)
        ->and(Aggregate::median([4.0, 1.0, 3.0, 2.0]))->toBe(2.5)
        ->and(Aggregate::percentile([1.0, 2.0, 3.0, 4.0, 5.0], 50))->toBe(3.0)
        ->and(Aggregate::percentile(range(1, 100), 95))->toEqualWithDelta(95.05, 0.01);
});

it('throws away errors and error pages rather than averaging them in', function () {
    // A 500 is not a slow page, it is a cheap one — counting it would report that the site got
    // faster while it was breaking.
    $samples = [
        heatSample(['wallMs' => 200.0]),
        heatSample(['wallMs' => 200.0]),
        heatSample(['status' => 500, 'wallMs' => 4.0]),
        heatSample(['status' => 0, 'error' => 'timed out']),
    ];

    $cost = Aggregate::cost('page', 'A page', ScenarioCost::ACTOR_ANONYMOUS, $samples);

    expect($cost->wallMs)->toEqualWithDelta(200.0, 1e-9)
        ->and($cost->samples)->toBe(2);
});

it('returns nothing when nothing was usable', function () {
    expect(Aggregate::cost('page', 'A page', ScenarioCost::ACTOR_ANONYMOUS, [
        heatSample(['status' => 502]),
    ]))->toBeNull();
});

it('takes timing from one pass and composition from the other', function () {
    // The profiler inflates wall and CPU, so those must come from the unprofiled samples while the
    // query count comes from the profiled ones. Getting this backwards would report a site 40%
    // slower than it is, and only when it was being measured.
    $samples = [
        heatSample(['mode' => Measurement::MODE_TIMING, 'wallMs' => 200.0, 'cpuMs' => 90.0, 'dbMs' => 0.0, 'queries' => 0, 'memoryMb' => 48.0]),
        heatSample(['mode' => Measurement::MODE_TIMING, 'wallMs' => 200.0, 'cpuMs' => 90.0, 'dbMs' => 0.0, 'queries' => 0, 'memoryMb' => 48.0]),
        heatSample(['mode' => Measurement::MODE_COMPOSITION, 'wallMs' => 340.0, 'cpuMs' => 220.0, 'dbMs' => 80.0, 'queries' => 131, 'memoryMb' => 60.0]),
        heatSample(['mode' => Measurement::MODE_COMPOSITION, 'wallMs' => 340.0, 'cpuMs' => 220.0, 'dbMs' => 80.0, 'queries' => 131, 'memoryMb' => 60.0]),
    ];

    $cost = Aggregate::cost('page', 'A page', ScenarioCost::ACTOR_ANONYMOUS, $samples);

    expect($cost->wallMs)->toEqualWithDelta(200.0, 1e-9)
        ->and($cost->memoryMb)->toEqualWithDelta(48.0, 1e-9)
        ->and($cost->dbMs)->toEqualWithDelta(80.0, 1e-9)
        ->and($cost->queries)->toBe(131);
});

it('derives blocked time as whatever was neither CPU nor database', function () {
    // 3s wall, 150ms of CPU, 50ms of database: 2.8 seconds spent waiting on somebody else's server.
    // This is the number that explains a site falling over with an idle CPU graph.
    $samples = [
        heatSample(['mode' => Measurement::MODE_TIMING, 'wallMs' => 3000.0, 'cpuMs' => 150.0]),
        heatSample(['mode' => Measurement::MODE_COMPOSITION, 'dbMs' => 50.0, 'queries' => 12]),
    ];

    $cost = Aggregate::cost('page', 'A page', ScenarioCost::ACTOR_ANONYMOUS, $samples);

    expect($cost->externalMs)->toEqualWithDelta(2800.0, 1e-9)
        // And the derived CPU has to come back out equal to what was measured, or the model and the
        // measurement disagree about the same request.
        ->and($cost->cpuMs())->toEqualWithDelta(150.0, 1e-9);
});

it('never derives negative blocked time', function () {
    $samples = [
        heatSample(['mode' => Measurement::MODE_TIMING, 'wallMs' => 100.0, 'cpuMs' => 95.0]),
        heatSample(['mode' => Measurement::MODE_COMPOSITION, 'dbMs' => 40.0]),
    ];

    expect(Aggregate::cost('page', 'A page', ScenarioCost::ACTOR_ANONYMOUS, $samples)->externalMs)->toBe(0.0);
});

it('treats a scenario as cache-served only when most of it was', function () {
    $mostly = [
        heatSample(['servedByProxy' => true, 'clientMs' => 9.0]),
        heatSample(['servedByProxy' => true, 'clientMs' => 11.0]),
        heatSample(['servedByProxy' => false, 'wallMs' => 220.0]),
    ];

    $cost = Aggregate::cost('cached', 'Cached', ScenarioCost::ACTOR_ANONYMOUS, $mostly);

    expect($cost->bypassesPhp)->toBeTrue()
        ->and($cost->wallMs)->toEqualWithDelta(10.0, 1e-9)
        ->and($cost->phpWallMs())->toBe(0.0);
});

it('does not call a scenario cached when the cache only sometimes hits', function () {
    // Half a cache is not a cache. Modelling it as free is the optimistic lie that makes a launch
    // fail, so anything short of a majority counts as origin-served.
    $half = [
        heatSample(['servedByProxy' => true, 'clientMs' => 10.0]),
        heatSample(['servedByProxy' => false, 'wallMs' => 220.0]),
    ];

    expect(Aggregate::cost('cached', 'Cached', ScenarioCost::ACTOR_ANONYMOUS, $half)->bypassesPhp)->toBeFalse();
});

it('marks everything it produces as measured', function () {
    $cost = Aggregate::cost('page', 'A page', ScenarioCost::ACTOR_ANONYMOUS, [heatSample()]);

    expect($cost->isMeasured())->toBeTrue()
        ->and($cost->samples)->toBe(1);
});

it('summarises the spread, including what failed', function () {
    $spread = Aggregate::spread([
        heatSample(['wallMs' => 100.0]),
        heatSample(['wallMs' => 200.0]),
        heatSample(['wallMs' => 300.0]),
        heatSample(['status' => 500]),
        heatSample(['servedByProxy' => true]),
    ]);

    expect($spread['samples'])->toBe(5)
        ->and($spread['usable'])->toBe(4)
        ->and($spread['failed'])->toBe(1)
        ->and($spread['proxied'])->toBe(1)
        ->and($spread['min'])->toBe(100.0)
        ->and($spread['max'])->toBe(300.0);
});

it('reads a missing metrics header as “PHP never ran”', function () {
    // The single most informative outcome a pass can have: a 200 with no instrumentation means a
    // proxy, a static cache or a CDN edge answered and the origin was never involved.
    $sample = Measurement::fromResponse('cached', Measurement::MODE_TIMING, 'https://example.test/', 200, 9.0, null);

    expect($sample->servedByProxy)->toBeTrue()
        ->and($sample->wallMs)->toBe(9.0)
        ->and($sample->isUsable())->toBeTrue();
});
