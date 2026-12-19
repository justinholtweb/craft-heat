<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Capacity\CapacityModel;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Data\ScenarioCost;

it('builds a usable workload for every mix it offers', function () {
    foreach (array_keys(Presets::mixes()) as $mix) {
        $workload = Presets::workload($mix);

        expect($workload->entries)->not->toBeEmpty()
            ->and($workload->serviceSeconds())->toBeGreaterThan(0.0)
            ->and(array_sum($workload->shares()))->toEqualWithDelta(1.0, 1e-9);
    }
});

it('weights only scenarios it actually defines', function () {
    $known = array_keys(Presets::scenarios());

    foreach (Presets::weights() as $mix => $weights) {
        expect(array_diff(array_keys($weights), $known))->toBe([], "mix {$mix} references an unknown scenario");
    }
});

it('presents every preset cost as an estimate', function () {
    foreach (Presets::scenarios() as $cost) {
        expect($cost->source)->toBe(ScenarioCost::SOURCE_ESTIMATED)
            ->and($cost->samples)->toBe(0);
    }
});

it('makes a cold cache the expensive case', function () {
    // The point of the launch mix: sites do not fall over at their busiest hour, they fall over at
    // their busiest hour with an empty cache.
    $browsing = new CapacityModel(heatResources(), Presets::workload(Presets::MIX_BROWSING));
    $launch = new CapacityModel(heatResources(), Presets::workload(Presets::MIX_LAUNCH));

    expect($launch->maxThroughput())->toBeLessThan($browsing->maxThroughput())
        ->and($launch->comfortableUsers())->toBeLessThan($browsing->comfortableUsers());
});

it('gives control-panel work a shorter think time than reading a page', function () {
    expect(Presets::workload(Presets::MIX_EDITORIAL)->thinkTimeSeconds)
        ->toBeLessThan(Presets::workload(Presets::MIX_BROWSING)->thinkTimeSeconds);
});

it('falls back to the browsing mix rather than an empty one', function () {
    expect(Presets::workload('nonsense')->shares())->toBe(Presets::workload(Presets::MIX_BROWSING)->shares());
});

it('swaps measured costs into a preset mix', function () {
    $workload = Presets::workload(Presets::MIX_BROWSING, [
        Presets::SCENARIO_ANON_UNCACHED => heatCost(['key' => Presets::SCENARIO_ANON_UNCACHED, 'wallMs' => 999]),
    ]);

    expect($workload->cost(Presets::SCENARIO_ANON_UNCACHED)->wallMs)->toBe(999.0)
        ->and($workload->cost(Presets::SCENARIO_ANON_UNCACHED)->isMeasured())->toBeTrue()
        ->and($workload->isFullyMeasured())->toBeFalse();
});
