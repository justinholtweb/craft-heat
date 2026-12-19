<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Mcp\McpActor;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use JustinHoltWeb\Heat\Jobs\MeasureJob;
use JustinHoltWeb\Heat\Mcp\HeatTools;
use JustinHoltWeb\Heat\Models\RunRecord;
use JustinHoltWeb\Heat\Models\Settings;
use JustinHoltWeb\Heat\Services\Machine;
use Mcp\Exception\ToolCallException;

/** MCP reads the user from Craft's auth guard; outside HTTP the request has no resolver. */
function heatMcpAs(object $test, User $user): HeatTools
{
    $test->actingAs($user, Cms::config()->authGuard);
    $request = Request::create('/');
    $request->setUserResolver(fn () => $user);
    app()->instance(McpActor::class, new McpActor($request));

    return app(HeatTools::class);
}

it('reports status in the shared shape', function () {
    $status = heatMcpAs($this, $this->admin())->status();

    expect(array_keys($status))->toBe(['edition', 'costsSource', 'measuredAt', 'client', 'ceiling', 'comfortableVisitors', 'breakingVisitors', 'mix', 'walls', 'warnings', 'url'])
        ->and($status['edition'])->toBe('lite')
        ->and($status['costsSource'])->toBe('estimated')
        ->and($status['mix'])->toBe('browsing')
        ->and(array_keys($status['ceiling']))->toBe(['rps', 'resource', 'label'])
        ->and($status['url'])->toEndWith('/heat')
        // Lite says it models visitors only.
        ->and(implode(' ', $status['warnings']))->toContain('Lite models visitor traffic only');
});

it('projects a what-if machine without saving anything', function () {
    $tools = heatMcpAs($this, $this->admin());
    $result = $tools->project(mix: 'launch', users: [10, 50], workers: 64, cores: 16.0);

    expect(array_keys($result))->toBe(['mix', 'costsSource', 'measuredAt', 'assumptions', 'ceiling', 'comfortableVisitors', 'breakingVisitors', 'walls', 'rows', 'advice', 'warnings'])
        ->and($result['assumptions']['workers'])->toBe(64)
        ->and($result['assumptions']['cores'])->toBe(16.0)
        ->and(array_column($result['rows'], 'visitors'))->toBe([10, 50])
        ->and($tools->listRuns()['total'])->toBe(0)
        ->and(fn () => $tools->project(mix: 'nope'))->toThrow(ToolCallException::class, 'Unknown mix: nope.')
        ->and(fn () => $tools->project(users: [0]))->toThrow(ToolCallException::class);
});

it('lists mixes and describes the machine', function () {
    $tools = heatMcpAs($this, $this->admin());

    expect(array_column($tools->listMixes()['mixes'], 'handle'))->toBe(['browsing', 'launch', 'members', 'editorial']);

    $machine = $tools->machine();
    expect(array_column($machine['values'], 'key'))->toBe(['phpWorkers', 'cpuCores', 'availableMemoryMb', 'phpMemoryLimitMb', 'dbMaxConnections', 'dbCores', 'requestTimeoutSeconds', 'listenBacklog'])
        ->and(array_column($machine['values'], 'provenance'))->each->toBeIn(['read', 'inferred', 'default', 'override'])
        ->and(array_column($machine['craft'], 'key'))->toContain('appDebug', 'runQueueAutomatically', 'queueDriver');
});

it('marks a value set in Heat’s settings as an override', function () {
    $settings = app(Settings::class);
    $settings->phpWorkers = 48;
    app(Machine::class)->forget();

    $workers = collect(heatMcpAs($this, $this->admin())->machine()['values'])->firstWhere('key', 'phpWorkers');

    expect($workers)->toMatchArray(['value' => 48, 'provenance' => 'override', 'source' => 'Heat’s settings']);
});

it('lists and gets runs, replayed', function () {
    $this->pro();
    $first = $this->keepRun('First');
    $second = $this->keepRun('Second');
    $tools = heatMcpAs($this, $this->admin());

    $list = $tools->listRuns(limit: 1);
    expect($list['total'])->toBe(2)
        ->and($list['runs'])->toHaveCount(1)
        ->and($list['runs'][0]['id'])->toBe($second->id)
        ->and(array_keys($list['runs'][0]))->toBe(['id', 'mix', 'ceilingRps', 'resource', 'comfortableVisitors', 'breakingVisitors', 'costsSource', 'dateCreated', 'url']);

    $run = $tools->getRun($first->id);
    expect(array_keys($run))->toBe(['run', 'machine', 'assumptions', 'rows', 'walls', 'advice', 'warnings'])
        ->and(array_column($run['rows'], 'visitors'))->toBe([10, 100, 1000])
        ->and($tools->getRun()['run']['id'])->toBe($second->id)
        ->and(fn () => $tools->getRun(999999))->toThrow(ToolCallException::class, 'Run not found.');
});

it('answers with headline numbers only when a run cannot be replayed', function () {
    $run = $this->keepRun();
    RunRecord::query()->whereKey($run->id)->update(['payload' => '{}']);

    $result = heatMcpAs($this, $this->admin())->getRun($run->id);

    expect($result['assumptions'])->toBeNull()
        ->and($result['rows'])->toBe([])
        ->and($result['warnings'])->toBe(['This run’s stored detail could not be read, so only its headline numbers survive.']);
});

it('queues a measurement as the user, never runs it inline', function () {
    Bus::fake([MeasureJob::class]);
    $admin = $this->admin();

    $result = heatMcpAs($this, $admin)->measure();

    expect($result['queued'])->toBeTrue();
    Bus::assertDispatched(MeasureJob::class, fn (MeasureJob $job) => $job->creatorId === $admin->id && $job->saveRun);
});

it('refuses a measurement on production with the control panel’s message', function () {
    Bus::fake([MeasureJob::class]);
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => heatMcpAs($this, $this->admin())->measure())->toThrow(ToolCallException::class, 'runs on production are switched off');
    Bus::assertNotDispatched(MeasureJob::class);
});

it('refuses users without Heat’s permissions', function () {
    $viewer = heatMcpAs($this, $this->userWith(['heat:view']));

    expect($viewer->status()['mix'])->toBe('browsing')
        ->and(fn () => $viewer->measure())->toThrow(ToolCallException::class, 'You don’t have permission to do that.');

    $nobody = heatMcpAs($this, $this->userWith([], 'nobody'));
    expect(fn () => $nobody->status())->toThrow(ToolCallException::class, 'You don’t have permission to do that.');
});
