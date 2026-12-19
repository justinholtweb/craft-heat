<?php

declare(strict_types=1);

use justinholtweb\heat\measure\PassLog;
use justinholtweb\heat\measure\Plan;
use justinholtweb\heat\models\Presets;

/**
 * The plan is the contract with heat-load (loadgen/PROTOCOL.md, version 1). Its key names are
 * read by another program in another language, so they are pinned here rather than trusted.
 */

function heatPlan(array $phases = [], int $ttl = 900): Plan
{
    $base = 'https://example.test/';

    return Plan::build(
        id: 'a1b2c3d4e5f6a7b8',
        generator: 'Heat 5.0.0 (Craft 5.10.0)',
        createdAt: new DateTimeImmutable('2026-12-19T10:00:00+00:00'),
        ttlSeconds: $ttl,
        environment: 'staging',
        probeHeader: 'X-Heat-Probe',
        metricsHeader: 'X-Heat-Metrics',
        tokens: ['timing' => 'signed-timing', 'composition' => 'signed-composition'],
        client: Plan::client('Heat/5.0 (+capacity measurement; heat-load)', true),
        limits: ['maxRequests' => 400, 'maxRunSeconds' => 120, 'abortErrorRate' => 0.25],
        phases: $phases ?: [
            Plan::phase(PassLog::FLOOR, [$base . 'actions/users/session-info'], ['Accept' => 'application/json'], 0, Plan::floorTimingSamples(12), Plan::compositionSamples(Plan::floorTimingSamples(12))),
            Plan::phase(Presets::SCENARIO_ANON_UNCACHED, [$base . '?heat-probe=abc'], [], 3, 12, Plan::compositionSamples(12)),
            Plan::phase(
                Presets::SCENARIO_USER,
                [$base],
                [],
                3,
                12,
                6,
                Plan::craftSession($base, 'actions/users/session-info', 'heat-probe-xyz', 'secret', 'CRAFT_CSRF_TOKEN'),
            ),
        ],
    );
}

it('writes the top-level keys of protocol version 1, in order', function() {
    expect(array_keys(heatPlan()->data))->toBe([
        'version', 'id', 'generator', 'createdAt', 'expiresAt', 'environment', 'probeHeader',
        'metricsHeader', 'tokens', 'client', 'limits', 'phases',
    ]);

    $data = heatPlan()->data;

    expect($data['version'])->toBe(1)
        ->and($data['createdAt'])->toBe('2026-12-19T10:00:00Z')
        ->and($data['expiresAt'])->toBe('2026-12-19T10:15:00Z')
        ->and($data['tokens'])->toBe(['timing' => 'signed-timing', 'composition' => 'signed-composition'])
        ->and($data['limits'])->toBe(['maxRequests' => 400, 'maxRunSeconds' => 120, 'abortErrorRate' => 0.25, 'abortAfterRequests' => 10]);
});

it('expires after its TTL, in UTC whatever the input zone', function() {
    $plan = Plan::build(
        'x', 'g', new DateTimeImmutable('2026-12-19T05:00:00-05:00'), 3600, 'e', 'X-Heat-Probe', 'X-Heat-Metrics',
        ['timing' => 't', 'composition' => 'c'], Plan::client('ua', true),
        ['maxRequests' => 1, 'maxRunSeconds' => 1, 'abortErrorRate' => 0.5], [],
    );

    expect($plan->data['expiresAt'])->toBe('2026-12-19T11:00:00Z')
        ->and($plan->isExpired(new DateTimeImmutable('2026-12-19T10:59:59Z')))->toBeFalse()
        ->and($plan->isExpired(new DateTimeImmutable('2026-12-19T11:00:00Z')))->toBeTrue();
});

it('never follows redirects and never caches', function() {
    $client = Plan::client('ua', false);

    expect(array_keys($client))->toBe(['userAgent', 'headers', 'timeoutSeconds', 'connectTimeoutSeconds', 'verifyTls', 'followRedirects'])
        ->and($client['followRedirects'])->toBeFalse()
        ->and($client['verifyTls'])->toBeFalse()
        ->and($client['headers'])->toBe(['Cache-Control' => 'no-store']);
});

it('describes a phase the way the protocol does', function() {
    $phase = heatPlan()->phases()[1];

    expect(array_keys($phase))->toBe(['scenario', 'urls', 'headers', 'warmup', 'timingSamples', 'compositionSamples', 'session'])
        ->and($phase['scenario'])->toBe('anon-uncached')
        ->and($phase['warmup'])->toBe(3)
        ->and($phase['timingSamples'])->toBe(12)
        ->and($phase['compositionSamples'])->toBe(6)
        ->and($phase['session'])->toBeNull();
});

it('puts the floor first, without warmup, at half the samples and never fewer than three', function() {
    $floor = heatPlan()->phases()[0];

    expect($floor['scenario'])->toBe('floor')
        ->and($floor['warmup'])->toBe(0)
        ->and($floor['timingSamples'])->toBe(6)
        ->and($floor['compositionSamples'])->toBe(3)
        ->and(Plan::floorTimingSamples(1))->toBe(3)
        ->and(Plan::compositionSamples(1))->toBe(1)
        ->and(Plan::compositionSamples(5))->toBe(3);
});

it('encodes empty header maps as JSON objects, not arrays', function() {
    $json = heatPlan()->toJson();
    $decoded = json_decode($json);

    expect($decoded->phases[1]->headers)->toBeInstanceOf(stdClass::class)
        ->and($json)->toContain('"headers":{}')
        ->and($json)->toContain('"urls":["https://example.test/?heat-probe=abc"]');
});

it('signs in through Craft 5’s login action, verified by asking session-info', function() {
    $session = heatPlan()->phases()[2]['session'];

    expect(array_keys($session))->toBe(['csrf', 'login', 'verify'])
        ->and($session['csrf'])->toBe([
            'url' => 'https://example.test/actions/users/session-info',
            'headers' => ['Accept' => 'application/json'],
            'source' => 'json',
            'pointer' => '/csrfTokenValue',
        ])
        ->and($session['login']['url'])->toBe('https://example.test/actions/users/login')
        ->and($session['login']['method'])->toBe('POST')
        ->and($session['login']['headers'])->toBe(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
        ->and($session['login']['form'])->toBe(['loginName' => 'heat-probe-xyz', 'password' => 'secret', 'CRAFT_CSRF_TOKEN' => '{csrf}'])
        ->and($session['verify'])->toBe([
            'url' => 'https://example.test/actions/users/session-info',
            'headers' => ['Accept' => 'application/json'],
            'pointer' => '/isGuest',
            'equals' => false,
        ]);
});

it('round-trips through JSON as the same plan', function() {
    $plan = heatPlan();
    $again = new Plan(json_decode($plan->toJson(), true));

    expect($again->id())->toBe('a1b2c3d4e5f6a7b8')
        ->and($again->limits())->toBe($plan->limits())
        ->and($again->token('composition'))->toBe('signed-composition')
        ->and(count($again->phases()))->toBe(3);
});
