<?php

declare(strict_types=1);

use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use JustinHoltWeb\Heat\Data\Measurement;
use JustinHoltWeb\Heat\Events\MeasurementCompleted;
use JustinHoltWeb\Heat\Http\Middleware\MeasureRequest;
use JustinHoltWeb\Heat\Http\Probe;
use JustinHoltWeb\Heat\Jobs\MeasureJob;
use JustinHoltWeb\Heat\Measure\Drivers\BinaryDriver;
use JustinHoltWeb\Heat\Measure\Drivers\HeatLoadUnavailable;
use JustinHoltWeb\Heat\Measure\Drivers\PhpDriver;
use JustinHoltWeb\Heat\Measure\PassLog;
use JustinHoltWeb\Heat\Measure\Plan;
use JustinHoltWeb\Heat\Measure\PlanBuilder;
use JustinHoltWeb\Heat\Measure\TestUser;
use JustinHoltWeb\Heat\Models\Settings;
use JustinHoltWeb\Heat\Services\Costs;
use JustinHoltWeb\Heat\Services\Measure;
use JustinHoltWeb\Heat\Services\Runs;

use function CraftCms\Cms\action_url;

/** A plan the PHP client can run quickly against faked responses. */
function heatPlan(array $settings = []): Plan
{
    $config = app(Settings::class);

    foreach (['samplesPerScenario' => 2, 'warmupRequests' => 1] + $settings as $key => $value) {
        $config->$key = $value;
    }

    return app(PlanBuilder::class)->build(900, forBinary: false);
}

/** Runs a plan with the PHP client and reads it back as heat-load's report would be read. */
function heatRunPhp(Plan $plan): PassLog
{
    $log = new PassLog($plan->limits);
    new PhpDriver()->run($plan, $log->consume(...));

    return $log;
}

function heatMetrics(string $mode, float $wall): string
{
    return base64_encode((string) json_encode(['mode' => $mode, 'wallMs' => $wall, 'cpuMs' => $wall / 2, 'dbMs' => $wall / 4, 'queries' => 12, 'memoryMb' => 30]));
}

it('builds a version 1 plan with signed tokens and Laravel’s sign-in dance', function () {
    $plan = heatPlan();
    $data = json_decode($plan->toJson(), true);
    $raw = $plan->toJson();

    expect($data['version'])->toBe(1)
        ->and($data['id'])->toMatch('/^[a-f0-9]{16}$/')
        ->and($data['probeHeader'])->toBe('X-Heat-Probe')
        ->and($data['metricsHeader'])->toBe('X-Heat-Metrics')
        ->and(Probe::modeFrom($data['tokens']['timing']))->toBe('timing')
        ->and(Probe::modeFrom($data['tokens']['composition']))->toBe('composition')
        ->and($data['client']['followRedirects'])->toBeFalse()
        ->and($data['limits'])->toBe(['maxRequests' => 400, 'maxRunSeconds' => 120, 'abortErrorRate' => 0.25, 'abortAfterRequests' => 10])
        ->and(array_column($data['phases'], 'scenario'))->toBe(['floor', 'anon-uncached', 'anon-cached', 'user'])
        // An empty header map is a JSON object, never [].
        ->and($raw)->toContain('"headers":{}')
        ->and($data['phases'][0])->toMatchArray(['warmup' => 0, 'timingSamples' => 3, 'compositionSamples' => 2])
        ->and($data['phases'][1]['urls'][0])->toContain('heat-probe=');

    $session = $data['phases'][3]['session'];
    expect($session['csrf'])->toMatchArray(['source' => 'cookie', 'pointer' => 'XSRF-TOKEN'])
        ->and($session['login']['headers']['X-XSRF-TOKEN'])->toBe('{csrf}')
        ->and($session['login']['form']['loginName'])->toStartWith(TestUser::PREFIX)
        ->and($session['verify'])->toMatchArray(['pointer' => '/isGuest', 'equals' => false]);

    $plan->account?->destroy();
});

it('creates a throwaway account that can sign in through the ordinary login action', function () {
    $account = TestUser::create(now()->getTimestamp() + 900);

    $this->post(action_url('users/login'), ['loginName' => $account->username, 'password' => $account->password], ['Accept' => 'application/json'])
        ->assertOk();
    $this->getJson(action_url('users/session-info'))->assertJson(['isGuest' => false]);

    $account->destroy();
    expect(User::find()->username($account->username)->status(null)->exists())->toBeFalse();
});

it('runs a plan with the PHP client: warm-ups, round robin and the metrics header', function () {
    Http::fake([
        '*actions/users/session-info*' => Http::response('{"isGuest":false}', 200, ['X-Heat-Metrics' => heatMetrics('timing', 30)]),
        '*heat-probe=*' => Http::response('rendered', 200, ['X-Heat-Metrics' => heatMetrics('timing', 200)]),
        '*actions/app/health-check' => Http::response('up', 200, ['Set-Cookie' => 'XSRF-TOKEN=abc%3D; path=/']),
        '*actions/users/login' => Http::response('{}', 200),
        '*' => Http::response('cached', 200),
    ]);

    $plan = heatPlan();
    $log = heatRunPhp($plan);
    $plan->account?->destroy();

    expect($log->started)->toBeTrue()
        ->and($log->ended)->toBeTrue()
        ->and($log->clientVersion)->toBeNull()
        ->and($log->floorMs())->toBe(30.0)
        ->and($log->failures)->toBe(0)
        ->and($log->skipped)->toBe([]);

    // Every request carried a probe token, warm-ups the timing one; the cookie's value came back
    // URL-decoded in the XSRF header.
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'users/login') && $request->header('X-XSRF-TOKEN') === ['abc=']);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'heat-probe=') && Probe::modeFrom($request->header('X-Heat-Probe')[0] ?? null) === 'timing');

    $cached = array_values(array_filter($log->samples(), fn (Measurement $m) => $m->scenario === 'anon-cached'));
    expect($cached[0]->servedByProxy)->toBeTrue();
});

it('skips the logged-in phase, after the verify request, when sign-in does not take', function () {
    Http::fake([
        '*actions/app/health-check' => Http::response('up', 200, ['Set-Cookie' => 'XSRF-TOKEN=abc; path=/']),
        '*actions/users/login' => Http::response('{"message":"Invalid"}', 403),
        '*actions/users/session-info' => Http::response('{"isGuest":true}', 200),
        '*' => Http::response('ok', 200),
    ]);

    $plan = heatPlan();
    $log = heatRunPhp($plan);
    $plan->account?->destroy();

    Http::assertSentCount(5 + 4 + 4 + 3); // floor, uncached, cached (each a warm-up and samples) and csrf, login, verify
    expect($log->skipped[0])->toStartWith('user — the throwaway account could not sign in (login returned 403).');
});

it('never follows a redirect', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'https://elsewhere.example/'])]);

    $plan = heatPlan();
    $log = heatRunPhp($plan);
    $plan->account?->destroy();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'elsewhere'));
    expect($log->failures)->toBe(0)->and($log->samples())->not->toBeEmpty();
});

it('stops at the request budget, counting warm-ups and sign-in', function () {
    Http::fake(['*' => Http::response('ok', 200)]);

    $plan = heatPlan(['maxRequests' => 4]);
    $log = heatRunPhp($plan);
    $plan->account?->destroy();

    expect($log->requests)->toBe(4)
        ->and($log->stopReason)->toBe('maxRequests')
        ->and($log->notes)->toBe(['Stopped at the 4-request limit; some scenarios have fewer samples than asked for.']);
});

it('gives up past the error rate, and says why', function () {
    Http::fake(['*' => Http::response('down', 503)]);

    $plan = heatPlan(['samplesPerScenario' => 12]);
    $log = heatRunPhp($plan);
    $plan->account?->destroy();

    expect($log->stopReason)->toBe('errorRate')
        ->and($log->requests)->toBe(10)
        ->and($log->notes[0])->toBe('Stopped: 10 of 10 requests failed, past the 25% abort threshold. Nothing measured after that point would describe the site. What went wrong: HTTP 503 (×10).');
});

it('feeds heat-load’s stdout through the same reader', function () {
    $fixture = (string) file_get_contents(heatFixture('heat-load-results.jsonl'));
    Process::fake(['*' => Process::result(output: $fixture)]);

    $plan = heatPlan();
    $driver = new BinaryDriver(__FILE__);
    $log = new PassLog($plan->limits);
    $driver->run($plan, $log->consume(...));
    $plan->account?->destroy();

    expect($driver->name())->toBe('heat-load 1.0.0')
        ->and($log->samples())->toHaveCount(36);

    Process::assertRan(fn ($process) => $process->command === [__FILE__, 'run', '--plan', '-'] && str_contains((string) $process->input, '"version":1'));
});

it('treats heat-load that exits before starting as unavailable, and a later failure as a stop', function () {
    $plan = heatPlan();

    Process::fake(['*' => Process::result(output: '', errorOutput: "plan expired\n", exitCode: 3)]);
    expect(fn () => new BinaryDriver(__FILE__)->run($plan, fn () => null))
        ->toThrow(HeatLoadUnavailable::class, 'heat-load exited with code 3 before running anything: plan expired');

    Process::fake(['*' => Process::result(output: '{"type":"start","planId":"x","heatLoad":"1.0.0"}'."\n", errorOutput: 'write: broken pipe', exitCode: 1)]);
    expect(fn () => new BinaryDriver(__FILE__)->run($plan, fn () => null))
        ->toThrow(RuntimeException::class, 'heat-load exited with code 1: write: broken pipe');

    $plan->account?->destroy();
});

it('finds heat-load only as an executable file, the configured path winning', function () {
    $dir = sys_get_temp_dir().'/heat-'.bin2hex(random_bytes(4));
    mkdir($dir);
    touch($dir.'/heat-load');

    expect(BinaryDriver::locate(null, null, null, $dir)['path'])->toBeNull();

    chmod($dir.'/heat-load', 0755);
    expect(BinaryDriver::locate(null, null, null, $dir)['path'])->toBe($dir.'/heat-load')
        ->and(BinaryDriver::locate('/nope/heat-load', null, null, $dir)['path'])->toBeNull();

    unlink($dir.'/heat-load');
    rmdir($dir);
});

it('fails a pass set to binary when heat-load is missing, and falls back on auto', function () {
    $settings = app(Settings::class);
    $settings->loadGeneratorPath = '/nope/heat-load';
    Http::fake(['*' => Http::response('ok', 200)]);

    expect(fn () => app(Measure::class)->run(loadGenerator: Settings::LOAD_GENERATOR_BINARY))
        ->toThrow(RuntimeException::class, 'Heat is set to measure with heat-load, but the configured path /nope/heat-load is not an executable file.');

    $settings->samplesPerScenario = 1;
    $settings->warmupRequests = 0;
    $run = app(Measure::class)->run(loadGenerator: Settings::LOAD_GENERATOR_AUTO);

    expect($run->client)->toBe('php')
        ->and($run->notes[0])->toStartWith('Sent by the built-in PHP client, because the configured path /nope/heat-load is not an executable file.')
        ->and(User::find()->username(TestUser::PREFIX.'*')->status(null)->count())->toBe(0);
});

it('exports a plan, then ingests its results as a local pass would end', function () {
    $this->pro();
    $measure = app(Measure::class);

    ['plan' => $plan] = $measure->plan(600);
    $username = $plan->account?->username;

    expect($measure->issuedPlan($plan->id))->toMatchArray(['username' => $username, 'hasFloor' => true])
        ->and(User::find()->username($username)->status(null)->exists())->toBeTrue();

    $lines = explode("\n", str_replace('__PLAN_ID__', $plan->id, (string) file_get_contents(heatFixture('heat-load-results.jsonl'))));
    $run = $measure->ingest($lines);

    expect($run->client)->toBe('heat-load 1.0.0')
        ->and($run->notes[0])->toBe(sprintf('Measured by heat-load 1.0.0 from plan %s, run remotely and ingested here.', $plan->id))
        ->and($run->requestFloorMs)->toEqualWithDelta(220 / 7, 0.0001)
        ->and($run->costs)->toHaveKeys(['anon-uncached', 'anon-cached'])
        ->and($run->costs['anon-cached']->bypassesPhp)->toBeTrue()
        ->and($run->skipped[0])->toStartWith('user — the throwaway account could not sign in (login returned 403).')
        // The account is gone and the plan cannot be ingested twice.
        ->and(User::find()->username($username)->status(null)->exists())->toBeFalse()
        ->and($measure->issuedPlan($plan->id))->toBeNull()
        ->and(fn () => $measure->ingest($lines))->toThrow(InvalidArgumentException::class, 'did not issue plan');

    $measure->record($run);
    expect(app(Costs::class)->provenance()['client'])->toBe('heat-load 1.0.0');
});

it('refuses results it cannot attribute', function () {
    $measure = app(Measure::class);

    expect(fn () => $measure->ingest(['{"type":"end"}']))->toThrow(InvalidArgumentException::class, 'no start line')
        ->and(fn () => $measure->ingest(['{"type":"start","planId":"0123456789abcdef","heatLoad":"1.0.0"}']))->toThrow(InvalidArgumentException::class, 'did not issue plan 0123456789abcdef')
        ->and(fn () => $measure->ingest(['nonsense']))->toThrow(InvalidArgumentException::class, 'Line 1 of the results');
});

it('spares a live exported plan’s account when a local pass clears orphans, even once the cache forgets the plan', function () {
    $measure = app(Measure::class);
    ['plan' => $plan] = $measure->plan(600);
    $orphan = TestUser::create(now()->getTimestamp() - 1);

    Cache::forget(Measure::PLANS_CACHE_KEY);

    expect(TestUser::sweep())->toBe(1)
        ->and(User::find()->username($plan->account?->username)->status(null)->exists())->toBeTrue()
        ->and(User::find()->username($orphan->username)->status(null)->exists())->toBeFalse();

    $plan->account?->destroy();
});

it('instruments a request carrying a valid token, and no other', function () {
    $middleware = new MeasureRequest;
    $next = fn () => response('ok');

    $plain = $middleware->handle(Illuminate\Http\Request::create('/'), $next);
    expect($plain->headers->has(Probe::METRICS_HEADER))->toBeFalse();

    $forged = Illuminate\Http\Request::create('/', server: ['HTTP_X_HEAT_PROBE' => 'not-a-token']);
    expect($middleware->handle($forged, $next)->headers->has(Probe::METRICS_HEADER))->toBeFalse();

    $signed = Illuminate\Http\Request::create('/', server: ['HTTP_X_HEAT_PROBE' => Probe::mint('composition')]);
    $metrics = Measurement::decodeMetrics($middleware->handle($signed, function () {
        DB::select('select 1');

        return response('ok');
    })->headers->get(Probe::METRICS_HEADER));

    expect($metrics)->toHaveKeys(['mode', 'wallMs', 'cpuMs', 'dbMs', 'queries', 'memoryMb'])
        ->and($metrics['mode'])->toBe('composition')
        ->and($metrics['queries'])->toBeGreaterThanOrEqual(1);
});

it('refuses an expired token', function () {
    $token = Probe::mint('timing', 1);
    expect(Probe::modeFrom($token))->toBe('timing');

    $this->travel(5)->seconds();
    expect(Probe::modeFrom($token))->toBeNull();
});

it('runs a queued pass end to end and announces that it finished', function () {
    Event::fake([MeasurementCompleted::class]);
    Http::fake([
        '*heat-probe=*' => Http::response('rendered', 200, ['X-Heat-Metrics' => heatMetrics('timing', 200)]),
        '*actions/users/session-info*' => Http::response('{"isGuest":true}', 200, ['X-Heat-Metrics' => heatMetrics('timing', 30)]),
        '*' => Http::response('cached', 200),
    ]);

    $settings = app(Settings::class);
    $settings->loadGenerator = Settings::LOAD_GENERATOR_PHP;
    $settings->samplesPerScenario = 2;
    $settings->warmupRequests = 1;

    MeasureJob::dispatchSync(true, null);

    expect(app(Measure::class)->state()['state'])->toBe('finished')
        ->and(app(Costs::class)->provenance()['client'])->toBe('php')
        ->and(app(Costs::class)->all())->toHaveKeys(['anon-uncached', 'anon-cached'])
        ->and(app(Runs::class)->latest()?->client)->toBe('php')
        ->and(app(Measure::class)->lastPass()['notes'][0])->toStartWith('Sent by the built-in PHP client, as configured.');

    Event::assertDispatched(MeasurementCompleted::class);
});
