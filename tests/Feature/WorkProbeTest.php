<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use JustinHoltWeb\Heat\Data\Measurement;
use JustinHoltWeb\Heat\Measure\WorkProbe;

/**
 * The in-process probes against a real entry: a duplicate saved and hard-deleted, and a real
 * search-index job handled directly — the two kinds of work no HTTP client can measure.
 */
it('says so when there is no live entry to measure against', function () {
    $result = WorkProbe::editorSaves('editor', 1, 1, 10.0);

    expect($result)->toHaveCount(1)
        ->and($result[0]->error)->toBe('No live entry to model a save against.');
});

it('times an entry save and a queue job, in both modes, and leaves nothing behind', function () {
    // Craft's own model factories, which live outside the namespace Laravel guesses.
    Factory::guessFactoryNamesUsing(fn (string $model) => 'CraftCms\\Cms\\Database\\Factories\\'.class_basename($model).'Factory');
    EntryModel::factory()->create();
    $before = Entry::find()->status(null)->count();

    $saves = WorkProbe::editorSaves('editor', 2, 1, 10.0);
    $jobs = WorkProbe::queueJobs('queue', 2, 1, 10.0);

    expect(array_map(fn (Measurement $m) => $m->error, [...$saves, ...$jobs]))->each->toBeNull()
        ->and(array_column(array_map(fn (Measurement $m) => $m->toArray(), $saves), 'mode'))->toBe(['timing', 'timing', 'composition'])
        // The floor is charged to every in-process sample, as the request that carries the work.
        ->and($saves[0]->wallMs)->toBeGreaterThanOrEqual(10.0)
        // Composition mode counts the queries a save runs.
        ->and($saves[2]->queries)->toBeGreaterThan(0)
        ->and(Entry::find()->status(null)->count())->toBe($before)
        ->and(WorkProbe::purgeOrphans())->toBe(0);
});
