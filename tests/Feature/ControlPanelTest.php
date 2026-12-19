<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use JustinHoltWeb\Heat\Jobs\MeasureJob;
use JustinHoltWeb\Heat\Services\Measure;
use JustinHoltWeb\Heat\Services\Runs;

use function CraftCms\Cms\cp_url;

it('shows the overview, the runs and a run', function () {
    $run = $this->keepRun('Before the launch');
    $this->actingAs($this->admin());

    $this->get(cp_url('heat'))->assertOk()->assertSee('What runs out, and in what order')->assertSee('aria-live=\\"polite\\"', false);
    $this->get(cp_url('heat', ['mix' => 'launch']))->assertOk()->assertSee('Launch day');
    $this->get(cp_url('heat/runs'))->assertOk()->assertSee('Before the launch');
    $this->get(cp_url('heat/runs/'.$run->id))->assertOk()->assertSee('Replayed against the machine');
    $this->get(cp_url('heat/runs/999999'))->assertNotFound();
    $this->get(cp_url('settings/plugins/heat'))->assertOk();
    $this->get(cp_url('heat/settings'))->assertRedirect(cp_url('settings/plugins/heat'));
});

it('queues a pass from the control panel, and reports its state', function () {
    Bus::fake([MeasureJob::class]);
    $this->actingAs($this->admin());

    $this->post(cp_url('heat/measure'), ['return' => 'heat?mix=launch'])->assertRedirect(cp_url('heat?mix=launch'));
    $this->post(cp_url('heat/measure'), ['return' => 'https://evil.example.com'])->assertRedirect(cp_url('heat'));

    Bus::assertDispatchedTimes(MeasureJob::class, 2);

    $this->getJson(cp_url('heat/measure/status'))->assertOk()->assertJson(['state' => 'queued']);
});

it('keeps and deletes a projection', function () {
    $this->pro();
    $this->actingAs($this->admin());

    $response = $this->post(cp_url('heat/save'), ['mix' => 'members', 'label' => 'Members, before']);
    $run = app(Runs::class)->latest();

    expect($run?->label)->toBe('Members, before')->and($run?->mix)->toBe('members');
    $response->assertRedirect(cp_url('heat/runs/'.$run->id));

    $this->post(cp_url('heat/runs/'.$run->id.'/delete'))->assertRedirect(cp_url('heat/runs'));
    expect(app(Runs::class)->total())->toBe(0);
});

it('keeps Heat from people without its permissions', function () {
    Bus::fake([MeasureJob::class]);

    $this->actingAs($this->userWith([]));
    $this->get(cp_url('heat'))->assertForbidden();

    $this->actingAs($this->userWith(['heat:view'], 'viewer'));
    $this->get(cp_url('heat'))->assertOk()->assertDontSee('Measure this site');
    $this->post(cp_url('heat/measure'))->assertForbidden();
    $this->post(cp_url('heat/forget'))->assertForbidden();
    $this->get(cp_url('heat/settings'))->assertForbidden();

    Bus::assertNothingDispatched();
});

it('refuses to queue a pass on production', function () {
    Bus::fake([MeasureJob::class]);
    app()->detectEnvironment(fn () => 'production');
    $this->actingAs($this->admin());

    $this->post(cp_url('heat/measure'));

    Bus::assertNotDispatched(MeasureJob::class);
    expect(app(Measure::class)->state()['state'])->toBe('idle');
});
