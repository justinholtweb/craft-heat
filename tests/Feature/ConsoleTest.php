<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use JustinHoltWeb\Heat\Services\Measure;

it('prints the capacity JSON heat-load validate reads', function () {
    expect(Artisan::call('heat:capacity', ['--json' => true, '--users' => '10,100', '--workers' => '8']))->toBe(0);
    $json = json_decode(Artisan::output(), true);

    expect($json)->toHaveKeys(['resources', 'workload', 'rows', 'centers', 'bottlenecks', 'maxThroughput', 'baselineSeconds', 'comfortableUsers', 'breakingUsers', 'assumptions', 'warnings', 'measured', 'mix', 'costsSource', 'measuredAt', 'client', 'ceiling', 'comfortableVisitors', 'breakingVisitors', 'walls', 'advice'])
        ->and(array_column($json['rows'], 'users'))->toBe([10, 100])
        ->and($json['resources']['phpWorkers'])->toBe(8)
        ->and($json['costsSource'])->toBe('estimated');
});

it('keeps the Craft 5 command names as aliases', function () {
    $this->artisan('craft:heat/capacity/mixes')->assertSuccessful()->expectsOutputToContain('Launch day (cold cache)');
    $this->artisan('craft:heat/capacity/machine')->assertSuccessful()->expectsOutputToContain('This machine');
    $this->artisan('craft:heat/measure/forget')->assertSuccessful()->expectsOutputToContain('Cleared 0 measured cost(s).');
});

it('projects a table with the verdicts in words', function () {
    $this->artisan('heat:capacity', ['--users' => '10,100000'])
        ->assertSuccessful()
        ->expectsOutputToContain('Comfortable')
        ->expectsOutputToContain('Falling over');
});

it('writes a private plan file and warns that it holds a credential', function () {
    $out = sys_get_temp_dir().'/heat-plan-'.bin2hex(random_bytes(4)).'.json';

    $this->artisan('heat:measure:plan', ['--out' => $out, '--ttl' => 600])
        ->assertSuccessful()
        ->expectsOutputToContain('heat-load run --plan')
        ->expectsOutputToContain('short-lived credential');

    $plan = json_decode((string) file_get_contents($out), true);

    expect(fileperms($out) & 0777)->toBe(0600)
        ->and(app(Measure::class)->issuedPlan($plan['id']))->not->toBeNull();

    $this->artisan('heat:measure:plan', ['--out' => $out])->assertExitCode(2);
    $this->artisan('heat:measure:plan', ['--out' => $out, '--ttl' => 7200, '--force' => true])->assertExitCode(2);

    unlink($out);
});

it('ingests a results file from the command line', function () {
    $out = sys_get_temp_dir().'/heat-plan-'.bin2hex(random_bytes(4)).'.json';
    $this->artisan('heat:measure:plan', ['--out' => $out])->assertSuccessful();
    $id = json_decode((string) file_get_contents($out), true)['id'];
    unlink($out);

    $results = sys_get_temp_dir().'/heat-results-'.$id.'.jsonl';
    file_put_contents($results, str_replace('__PLAN_ID__', $id, (string) file_get_contents(heatFixture('heat-load-results.jsonl'))));

    $this->artisan('heat:measure:ingest', ['file' => $results, '--save' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('sent by heat-load 1.0.0')
        ->expectsOutputToContain('Saved as run #');

    $this->artisan('heat:measure:ingest', ['file' => $results])->assertFailed();

    unlink($results);
});
