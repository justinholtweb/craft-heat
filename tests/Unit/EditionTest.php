<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Capacity\CapacityModel;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Data\ScenarioCost;

/**
 * The Lite/Pro boundary, in the one place it can be checked without an application.
 *
 * Worth testing carefully for a reason unrelated to correctness in the usual sense: every
 * development environment runs as Pro, so the Lite path is the least-exercised code in the plugin,
 * and a boundary nobody ever walks is a boundary that was never really drawn.
 */
const HEAT_PRO_ONLY_ACTORS = [ScenarioCost::ACTOR_EDITOR, ScenarioCost::ACTOR_QUEUE];

it('drops editor and queue work from a Lite workload', function () {
    $pro = Presets::workload(Presets::MIX_EDITORIAL);
    $lite = $pro->withoutActors(HEAT_PRO_ONLY_ACTORS);

    $actors = array_map(fn ($cost) => $cost->actor, $lite->costs());

    expect($actors)->not->toContain(ScenarioCost::ACTOR_EDITOR)
        ->and($actors)->not->toContain(ScenarioCost::ACTOR_QUEUE)
        ->and($lite->costs())->toHaveCount(count($pro->costs()) - 2);
});

it('leaves visitor traffic alone', function () {
    $lite = Presets::workload(Presets::MIX_BROWSING)->withoutActors(HEAT_PRO_ONLY_ACTORS);

    expect($lite->cost(Presets::SCENARIO_ANON_CACHED))->not->toBeNull()
        ->and($lite->cost(Presets::SCENARIO_ANON_UNCACHED))->not->toBeNull()
        ->and($lite->cost(Presets::SCENARIO_USER))->not->toBeNull();
});

it('renormalises the mix rather than leaving a hole in it', function () {
    // Removing a fifth of the weight must not leave shares summing to 0.8 — that would quietly
    // scale every per-request figure down and make Lite report a *faster* site than Pro.
    $lite = Presets::workload(Presets::MIX_EDITORIAL)->withoutActors(HEAT_PRO_ONLY_ACTORS);

    expect(array_sum($lite->shares()))->toEqualWithDelta(1.0, 1e-9);
});

it('still produces a usable projection without the pro scenarios', function () {
    $lite = Presets::workload(Presets::MIX_BROWSING)->withoutActors(HEAT_PRO_ONLY_ACTORS);
    $model = new CapacityModel(heatResources(), $lite);

    expect($model->maxThroughput())->toBeGreaterThan(0.0)
        ->and($model->bottleneck())->not->toBeNull()
        ->and($model->comfortableUsers())->toBeGreaterThan(0);
});

it('makes Lite look better than Pro, which is the honest direction', function () {
    // Lite is not modelling less of the site, it is modelling less of the *load* — no editors, no
    // queue. So its ceiling is legitimately higher, and the report has to be clear that the
    // expensive work was excluded rather than found to be cheap.
    $pro = Presets::workload(Presets::MIX_EDITORIAL);
    $lite = $pro->withoutActors(HEAT_PRO_ONLY_ACTORS);

    expect((new CapacityModel(heatResources(), $lite))->maxThroughput())
        ->toBeGreaterThan((new CapacityModel(heatResources(), $pro))->maxThroughput());
});
