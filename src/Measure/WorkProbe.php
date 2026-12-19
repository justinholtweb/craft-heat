<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Search\Jobs\UpdateSearchIndex;
use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Heat\Data\Measurement;
use JustinHoltWeb\Heat\Plugin;
use Throwable;

/**
 * Measuring the two kinds of work that never arrive as an ordinary page request.
 *
 * An editor saving an entry and a queue job chewing through a resave are the most expensive things a
 * Craft site does, and neither can be measured by fetching a URL: the first needs a control-panel
 * session and a real entry to modify, the second does not involve HTTP at all. So both are measured
 * in-process, doing the actual work, with the same {@see Meter} the request instrumentation uses —
 * which is what keeps an editor's cost commensurable with a visitor's, since the model adds them
 * together. They stay in PHP whichever client runs the HTTP half of the pass.
 *
 * **The editor probe duplicates a real entry rather than saving an empty one.** A blank entry saves
 * quickly and proves nothing; what makes a save expensive is the content — the nested entries, the
 * relations, the search index terms, the revision, the cache invalidation of everything that
 * referenced it. Duplicating an entry that actually exists on this site carries all of that. The
 * copy is created disabled, kept out of any structure, and hard-deleted immediately.
 *
 * **It is a proxy, and the report says so.** A duplicate is not identical to a re-save: it writes
 * new rows where a re-save updates existing ones, and it skips the diffing an editor's changes would
 * trigger. It is the closest thing to an editor save that does not require mutating content the site
 * is actually serving, which is not a trade worth making inside somebody's production database.
 */
final class WorkProbe
{
    /** Title given to the throwaway copies, so an orphan is obvious. */
    public const string TITLE_PREFIX = 'Heat probe — ';

    /**
     * Times an entry save, repeatedly.
     *
     * @param  float  $requestFloorMs  What a bare Craft request costs before doing anything, added
     *                                 because a save reaches the site as a control-panel request that has to be routed,
     *                                 authenticated and answered like any other.
     * @return list<Measurement>
     */
    public static function editorSaves(string $scenario, int $timingSamples, int $compositionSamples, float $requestFloorMs): array
    {
        $source = self::representativeEntry();

        if ($source === null) {
            return [Measurement::failed($scenario, Measurement::MODE_TIMING, 'in-process', 'No live entry to model a save against.')];
        }

        return self::sample(
            $scenario,
            $timingSamples,
            $compositionSamples,
            $requestFloorMs,
            static fn (): mixed => self::duplicateAndDiscard($source),
        );
    }

    /**
     * Times a real queue job — a search-index update for an existing entry.
     *
     * Chosen because it is the job every content change produces, it is bounded, and it is entirely
     * idempotent: running it writes the same index rows Craft would have written anyway. Handled
     * directly rather than dispatched, so a measurement pass cannot drain a queue somebody was
     * relying on being processed in order. (Outside a worker the job has no queue record, so its
     * progress reporting is a no-op, which is what we want.)
     *
     * @return list<Measurement>
     */
    public static function queueJobs(string $scenario, int $timingSamples, int $compositionSamples, float $requestFloorMs): array
    {
        $source = self::representativeEntry();

        if ($source === null) {
            return [Measurement::failed($scenario, Measurement::MODE_TIMING, 'in-process', 'No live entry to run a job against.')];
        }

        return self::sample(
            $scenario,
            $timingSamples,
            $compositionSamples,
            $requestFloorMs,
            static function () use ($source): mixed {
                new UpdateSearchIndex(Entry::class, (int) $source->id, (int) $source->siteId)->handle();

                return null;
            },
        );
    }

    /**
     * Runs the work under the meter, in both modes.
     *
     * @param  callable(): mixed  $work
     * @return list<Measurement>
     */
    private static function sample(
        string $scenario,
        int $timingSamples,
        int $compositionSamples,
        float $requestFloorMs,
        callable $work,
    ): array {
        $measurements = [];

        foreach ([
            [Measurement::MODE_TIMING, $timingSamples, false],
            [Measurement::MODE_COMPOSITION, $compositionSamples, true],
        ] as [$mode, $count, $profile]) {
            for ($i = 0; $i < $count; $i++) {
                $meter = new Meter($requestFloorMs);

                if ($profile) {
                    $meter->profileDatabase();
                }

                try {
                    $work();
                    $metrics = $meter->read();

                    $measurements[] = new Measurement(
                        scenario: $scenario,
                        mode: $mode,
                        url: 'in-process',
                        status: 200,
                        wallMs: $metrics['wallMs'],
                        clientMs: $metrics['wallMs'],
                        cpuMs: $metrics['cpuMs'],
                        dbMs: $metrics['dbMs'],
                        queries: $metrics['queries'],
                        memoryMb: $metrics['memoryMb'],
                    );
                } catch (Throwable $e) {
                    $measurements[] = Measurement::failed($scenario, $mode, 'in-process', $e->getMessage());
                } finally {
                    $meter->release();
                }
            }
        }

        return $measurements;
    }

    /**
     * Copies an entry, then removes the copy.
     *
     * `placeInStructure: false` matters on a structure section — placing it would reorder real
     * content, and a measurement that rearranges the site's navigation is not a measurement anybody
     * would run twice.
     */
    private static function duplicateAndDiscard(Entry $source): mixed
    {
        $copy = null;

        try {
            $copy = Elements::duplicateElement($source, [
                'title' => self::TITLE_PREFIX.$source->title,
                'slug' => null,
                'uri' => null,
                'enabled' => false,
            ], placeInStructure: false);
        } finally {
            if ($copy instanceof ElementInterface && $copy->id !== null) {
                try {
                    Elements::deleteElement($copy, true);
                } catch (Throwable $e) {
                    Log::channel(Plugin::LOG_CHANNEL)->warning('Heat could not remove a probe copy: '.$e->getMessage());
                }
            }
        }

        return null;
    }

    /**
     * An entry worth measuring against.
     *
     * The most recently edited live entry, on the assumption that whatever the team is working on is
     * what the team will keep saving. Not the newest — a just-created entry is often a stub.
     */
    private static function representativeEntry(): ?Entry
    {
        $entry = Entry::find()
            ->status(Entry::STATUS_LIVE)
            ->orderBy('dateUpdated', 'desc')
            ->one();

        return $entry instanceof Entry ? $entry : null;
    }

    /**
     * Removes copies left behind by a run that died mid-probe.
     */
    public static function purgeOrphans(): int
    {
        $orphans = Entry::find()
            ->title(self::TITLE_PREFIX.'*')
            ->status(null)
            ->drafts(null)
            ->all();

        $removed = 0;

        foreach ($orphans as $orphan) {
            try {
                Elements::deleteElement($orphan, true);
                $removed++;
            } catch (Throwable) {
                // Nothing useful to do; the next run tries again.
            }
        }

        return $removed;
    }
}
