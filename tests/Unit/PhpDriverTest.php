<?php

declare(strict_types=1);

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use justinholtweb\heat\measure\drivers\PhpDriver;
use justinholtweb\heat\measure\PassLog;
use justinholtweb\heat\measure\Plan;
use justinholtweb\heat\models\Measurement;

/**
 * The built-in client, against canned responses. What matters most is the last test: a response
 * through this driver and the same response through heat-load's JSON Lines must become the same
 * measurement, because the two are meant to be interchangeable.
 */

/**
 * @param list<array<string, mixed>> $phases
 * @param array<string, mixed> $limits
 */
function heatDriverPlan(array $phases, array $limits = []): Plan
{
    return Plan::build(
        'feedfacecafebeef', 'Heat test', new DateTimeImmutable(), 900, 'test', 'X-Heat-Probe', 'X-Heat-Metrics',
        ['timing' => 'tok-timing', 'composition' => 'tok-composition'],
        Plan::client('Heat/5.0 (+capacity measurement)', true),
        $limits + ['maxRequests' => 400, 'maxRunSeconds' => 120, 'abortErrorRate' => 0.25],
        $phases,
    );
}

/**
 * @param list<Response> $responses
 * @return array{0: list<array<string, mixed>>, 1: list<array{request: \Psr\Http\Message\RequestInterface}>}
 */
function heatDrive(Plan $plan, array $responses): array
{
    $history = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    $events = [];
    (new PhpDriver($stack))
        ->run($plan, function(array $event) use (&$events) {
            $events[] = $event;
        });

    return [$events, $history];
}

function heatMetricsHeader(array $metrics): string
{
    return base64_encode((string)json_encode($metrics));
}

it('runs warmup, timing and composition in order, round-robin over the URLs with one index', function() {
    $plan = heatDriverPlan([Plan::phase('anon-uncached', ['https://example.test/a', 'https://example.test/b'], [], 1, 2, 1)]);

    [$events, $history] = heatDrive($plan, array_fill(0, 4, new Response(200)));

    $samples = array_values(array_filter($events, fn($e) => $e['type'] === 'sample'));

    expect(array_column($samples, 'url'))->toBe([
        'https://example.test/a', 'https://example.test/b', 'https://example.test/a', 'https://example.test/b',
    ])
        ->and(array_column($samples, 'warmup'))->toBe([true, false, false, false])
        ->and(array_column($samples, 'mode'))->toBe(['timing', 'timing', 'timing', 'composition'])
        ->and($events[0]['type'])->toBe('start')
        ->and($events[0]['planId'])->toBe('feedfacecafebeef')
        ->and(end($events)['type'])->toBe('end')
        ->and(end($events)['requests'])->toBe(4);

    // Warmup uses the timing token; composition samples carry their own.
    expect($history[0]['request']->getHeaderLine('X-Heat-Probe'))->toBe('tok-timing')
        ->and($history[3]['request']->getHeaderLine('X-Heat-Probe'))->toBe('tok-composition')
        ->and($history[0]['request']->getHeaderLine('User-Agent'))->toBe('Heat/5.0 (+capacity measurement)')
        ->and($history[0]['request']->getHeaderLine('Cache-Control'))->toBe('no-store');
});

it('passes the metrics header through raw', function() {
    $header = heatMetricsHeader(['wallMs' => 120.0, 'cpuMs' => 60.0, 'dbMs' => 40.0, 'queries' => 30, 'memoryMb' => 32.0]);
    $plan = heatDriverPlan([Plan::phase('anon-uncached', ['https://example.test/'], [], 0, 1, 0)]);

    [$events] = heatDrive($plan, [new Response(200, ['X-Heat-Metrics' => $header])]);

    expect($events[1]['metrics'])->toBe($header)
        ->and($events[1]['status'])->toBe(200)
        ->and($events[1]['error'])->toBeNull();
});

it('does not follow redirects', function() {
    $plan = heatDriverPlan([Plan::phase('anon-cached', ['https://example.test/old'], [], 0, 1, 0)]);

    [$events, $history] = heatDrive($plan, [new Response(301, ['Location' => 'https://example.test/new'])]);

    expect($history)->toHaveCount(1)
        ->and($events[1]['status'])->toBe(301);
});

it('signs in with a CSRF token from JSON, then measures with the session', function() {
    $session = Plan::craftSession('https://example.test/', 'actions/users/session-info', 'heat-probe-abc', 'pw', 'CRAFT_CSRF_TOKEN');
    $plan = heatDriverPlan([Plan::phase('user', ['https://example.test/'], [], 0, 1, 0, $session)]);

    [$events, $history] = heatDrive($plan, [
        new Response(200, ['Set-Cookie' => 'CraftSessionId=s1; Path=/'], '{"isGuest":true,"csrfTokenValue":"tok123"}'),
        new Response(200, [], '{"success":true}'),
        new Response(200, [], '{"isGuest":false,"id":5}'),
        new Response(200),
    ]);

    $types = array_column($events, 'type');
    parse_str((string)$history[1]['request']->getBody(), $form);

    expect($types)->toBe(['start', 'session', 'session', 'session', 'sample', 'end'])
        ->and(array_column(array_slice($events, 1, 3), 'step'))->toBe(['csrf', 'login', 'verify'])
        ->and($history[1]['request']->getMethod())->toBe('POST')
        ->and($form)->toBe(['loginName' => 'heat-probe-abc', 'password' => 'pw', 'CRAFT_CSRF_TOKEN' => 'tok123'])
        ->and($history[1]['request']->getHeaderLine('X-Requested-With'))->toBe('XMLHttpRequest')
        ->and($history[3]['request']->getHeaderLine('Cookie'))->toContain('CraftSessionId=s1');
});

it('reads a CSRF token from a cookie when told to', function() {
    $session = Plan::craftSession('https://example.test/', 'actions/users/session-info', 'u', 'p', '_token');
    $session['csrf']['source'] = Plan::CSRF_SOURCE_COOKIE;
    $session['csrf']['pointer'] = 'XSRF-TOKEN';
    $session['login']['headers']['X-XSRF-TOKEN'] = '{csrf}';

    $plan = heatDriverPlan([Plan::phase('user', ['https://example.test/'], [], 0, 1, 0, $session)]);

    [, $history] = heatDrive($plan, [
        new Response(200, ['Set-Cookie' => 'XSRF-TOKEN=ab%2Bc; Path=/'], '{}'),
        new Response(200),
        new Response(200, [], '{"isGuest":false}'),
        new Response(200),
    ]);

    parse_str((string)$history[1]['request']->getBody(), $form);

    expect($form['_token'])->toBe('ab+c')
        ->and($history[1]['request']->getHeaderLine('X-XSRF-TOKEN'))->toBe('ab+c');
});

it('skips the phase when the site does not think it is signed in', function() {
    $session = Plan::craftSession('https://example.test/', 'actions/users/session-info', 'u', 'p', 'CRAFT_CSRF_TOKEN');
    $plan = heatDriverPlan([Plan::phase('user', ['https://example.test/'], [], 0, 3, 1, $session)]);

    [$events, $history] = heatDrive($plan, [
        new Response(200, [], '{"csrfTokenValue":"t"}'),
        new Response(403, [], '{"message":"Invalid username or password."}'),
        new Response(200, [], '{"isGuest":true}'),
    ]);

    $skip = array_values(array_filter($events, fn($e) => $e['type'] === 'skip'))[0];

    expect($history)->toHaveCount(3)
        ->and($skip)->toBe(['type' => 'skip', 'scenario' => 'user', 'reason' => 'the throwaway account could not sign in (login returned 403)']);
});

it('stops at the request limit', function() {
    $plan = heatDriverPlan([Plan::phase('anon-uncached', ['https://example.test/'], [], 2, 12, 6)], ['maxRequests' => 3]);

    [$events, $history] = heatDrive($plan, array_fill(0, 3, new Response(200)));

    $stop = array_values(array_filter($events, fn($e) => $e['type'] === 'stop'))[0];

    expect($history)->toHaveCount(3)
        ->and($stop['reason'])->toBe('maxRequests')
        ->and(end($events)['type'])->toBe('end');
});

it('stops when too many requests fail, once there are enough to judge', function() {
    $plan = heatDriverPlan([Plan::phase('anon-uncached', ['https://example.test/'], [], 0, 20, 0)]);

    [$events, $history] = heatDrive($plan, array_fill(0, 10, new Response(500)));

    $stop = array_values(array_filter($events, fn($e) => $e['type'] === 'stop'))[0];

    expect($history)->toHaveCount(Plan::ABORT_AFTER_REQUESTS)
        ->and($stop['reason'])->toBe('errorRate')
        ->and(end($events)['failures'])->toBe(10);
});

it('stops at the time budget', function() {
    $plan = heatDriverPlan([Plan::phase('anon-uncached', ['https://example.test/'], [], 0, 5, 0)], ['maxRunSeconds' => 0]);

    [$events, $history] = heatDrive($plan, [new Response(200)]);

    expect($history)->toHaveCount(0)
        ->and($events[1]['type'])->toBe('stop')
        ->and($events[1]['reason'])->toBe('maxRunSeconds');
});

it('makes the same measurements heat-load’s output does, for the same responses', function() {
    $origin = heatMetricsHeader(['mode' => 'timing', 'wallMs' => 182.4, 'cpuMs' => 90.0, 'dbMs' => 60.0, 'queries' => 80, 'memoryMb' => 48.0]);
    $profiled = heatMetricsHeader(['mode' => 'composition', 'wallMs' => 240.0, 'cpuMs' => 95.0, 'dbMs' => 70.0, 'queries' => 84, 'memoryMb' => 50.0]);

    $plan = heatDriverPlan([
        Plan::phase('anon-uncached', ['https://example.test/', 'https://example.test/about'], [], 0, 2, 1),
        Plan::phase('anon-cached', ['https://example.test/'], [], 0, 1, 0),
    ]);

    [$events] = heatDrive($plan, [
        new Response(200, ['X-Heat-Metrics' => $origin]),
        new Response(503),
        new Response(200, ['X-Heat-Metrics' => $profiled]),
        new Response(200),
    ]);

    $viaPhp = new PassLog($plan->limits());
    array_map([$viaPhp, 'consume'], $events);

    // The same four responses, as heat-load would have written them.
    $viaBinary = new PassLog($plan->limits());

    foreach ([
        '{"type":"start","planId":"feedfacecafebeef","heatLoad":"1.0.0","startedAt":"2026-12-19T10:00:00Z"}',
        '{"type":"sample","scenario":"anon-uncached","mode":"timing","url":"https://example.test/","status":200,"clientMs":1,"metrics":"' . $origin . '","warmup":false,"error":null,"trace":null}',
        '{"type":"sample","scenario":"anon-uncached","mode":"timing","url":"https://example.test/about","status":503,"clientMs":1,"metrics":null,"warmup":false,"error":null,"trace":null}',
        '{"type":"sample","scenario":"anon-uncached","mode":"composition","url":"https://example.test/","status":200,"clientMs":1,"metrics":"' . $profiled . '","warmup":false,"error":null,"trace":null}',
        '{"type":"sample","scenario":"anon-cached","mode":"timing","url":"https://example.test/","status":200,"clientMs":1,"metrics":null,"warmup":false,"error":null,"trace":null}',
        '{"type":"end","requests":4,"failures":1,"failureReasons":{"HTTP 503":1},"durationSeconds":0.1}',
    ] as $line) {
        $viaBinary->consumeLine($line);
    }

    // Client-side time is the one thing that legitimately differs between two clients — and for a
    // response answered ahead of PHP it is also the wall time, since that is all there is.
    $comparable = static function(Measurement $m): array {
        $data = $m->toArray();
        unset($data['clientMs']);

        if ($m->servedByProxy) {
            unset($data['wallMs']);
        }

        return $data;
    };

    expect(array_map($comparable, $viaPhp->samples()))->toBe(array_map($comparable, $viaBinary->samples()))
        ->and($viaPhp->requests)->toBe($viaBinary->requests)
        ->and($viaPhp->failureReasons)->toBe($viaBinary->failureReasons);
});

it('resolves JSON Pointers, escapes included', function() {
    $doc = ['a' => ['b/c' => 1, 'd~e' => false], 'list' => [10, 20]];

    expect(PhpDriver::pointer($doc, '/a/b~1c'))->toBe([true, 1])
        ->and(PhpDriver::pointer($doc, '/a/d~0e'))->toBe([true, false])
        ->and(PhpDriver::pointer($doc, '/list/1'))->toBe([true, 20])
        ->and(PhpDriver::pointer($doc, '/missing'))->toBe([false, null])
        ->and(PhpDriver::pointer($doc, ''))->toBe([true, $doc])
        ->and(PhpDriver::pointer('scalar', '/x'))->toBe([false, null]);
});

it('keeps a transport error to its first line, and short', function() {
    $e = new RuntimeException("cURL error 60: SSL certificate problem\nfull request dump\n" . str_repeat('x', 500));

    expect(PhpDriver::describe($e))->toBe('cURL error 60: SSL certificate problem')
        ->and(mb_strlen(PhpDriver::describe(new RuntimeException(str_repeat('y', 400)))))->toBe(160);
});
