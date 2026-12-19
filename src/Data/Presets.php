<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Data;

/**
 * Starting points: the request kinds Heat knows how to reason about, and a few traffic mixes worth
 * asking about.
 *
 * The costs here are *estimates*, and every one of them is flagged as such all the way through to
 * the report. They exist so that a projection can be produced the minute the plugin is installed —
 * a capacity tool that shows nothing until you have configured it teaches nobody anything — and
 * they are replaced, key by key, the moment a measurement pass runs.
 *
 * The numbers are drawn from what a mid-sized Craft 5 site typically does: an uncached entry page
 * with a nav, a listing and a few relations lands somewhere around two hundred milliseconds and
 * eighty-odd queries; the same page for a logged-in user costs more, because full-page caching is
 * off the table and Craft is doing permission work. They will be wrong for your site. That is
 * fine — being wrong in a way you can see and correct is the point of stating them.
 */
final class Presets
{
    public const MIX_BROWSING = 'browsing';

    public const MIX_LAUNCH = 'launch';

    public const MIX_MEMBERS = 'members';

    public const MIX_EDITORIAL = 'editorial';

    public const SCENARIO_ANON_CACHED = 'anon-cached';

    public const SCENARIO_ANON_UNCACHED = 'anon-uncached';

    public const SCENARIO_USER = 'user';

    public const SCENARIO_EDITOR = 'editor';

    public const SCENARIO_QUEUE = 'queue';

    /**
     * @return array<string, ScenarioCost>
     */
    public static function scenarios(): array
    {
        return [
            self::SCENARIO_ANON_CACHED => new ScenarioCost(
                key: self::SCENARIO_ANON_CACHED,
                label: 'Cached visitor page',
                actor: ScenarioCost::ACTOR_ANONYMOUS,
                wallMs: 8,
                bypassesPhp: true,
            ),
            self::SCENARIO_ANON_UNCACHED => new ScenarioCost(
                key: self::SCENARIO_ANON_UNCACHED,
                label: 'Rendered visitor page',
                actor: ScenarioCost::ACTOR_ANONYMOUS,
                wallMs: 220,
                dbMs: 90,
                memoryMb: 48,
                queries: 85,
            ),
            self::SCENARIO_USER => new ScenarioCost(
                key: self::SCENARIO_USER,
                label: 'Logged-in visitor',
                actor: ScenarioCost::ACTOR_USER,
                // Dearer than the anonymous page for a structural reason rather than an incidental
                // one: a session-bearing request cannot be served from a shared full-page cache at
                // all, so it is always the expensive path, and it arrives with permission and
                // element-status work the anonymous request never does.
                wallMs: 340,
                dbMs: 150,
                memoryMb: 56,
                queries: 130,
            ),
            self::SCENARIO_EDITOR => new ScenarioCost(
                key: self::SCENARIO_EDITOR,
                label: 'Editor saving an entry',
                actor: ScenarioCost::ACTOR_EDITOR,
                // An element save is the most expensive thing a Craft site does in a request:
                // validation, the element and content rows, revisions, search index updates,
                // structure moves, cache invalidation and every plugin listening to all of it.
                wallMs: 900,
                dbMs: 420,
                memoryMb: 96,
                queries: 260,
            ),
            self::SCENARIO_QUEUE => new ScenarioCost(
                key: self::SCENARIO_QUEUE,
                label: 'Queue job',
                actor: ScenarioCost::ACTOR_QUEUE,
                // Modelled as traffic on purpose. With Craft's default `runQueueAutomatically`, the
                // queue is not a background process at all — it is an HTTP request to the site,
                // taking a worker from the same pool as the visitors, which is why a big resave can
                // make a site unreachable on a box that looks under-used.
                wallMs: 1500,
                dbMs: 600,
                memoryMb: 80,
                queries: 200,
            ),
        ];
    }

    /**
     * @return array<string, string> Mix key => human label.
     */
    public static function mixes(): array
    {
        return [
            self::MIX_BROWSING => 'Normal browsing',
            self::MIX_LAUNCH => 'Launch day (cold cache)',
            self::MIX_MEMBERS => 'Membership site',
            self::MIX_EDITORIAL => 'Editorial rush',
        ];
    }

    /**
     * Relative weights per mix. Not percentages — they are normalised on use, so a mix can be
     * adjusted one line at a time without rebalancing the rest.
     *
     * @return array<string, array<string, float>>
     */
    public static function weights(): array
    {
        return [
            // A settled site with a working cache and a trickle of editing.
            self::MIX_BROWSING => [
                self::SCENARIO_ANON_CACHED => 70,
                self::SCENARIO_ANON_UNCACHED => 20,
                self::SCENARIO_USER => 8,
                self::SCENARIO_EDITOR => 1.5,
                self::SCENARIO_QUEUE => 0.5,
            ],
            // The case worth planning for: the campaign lands, the cache is cold, and most of the
            // traffic is arriving at pages nobody has requested yet. Sites do not fall over at
            // their busiest hour, they fall over at their busiest hour with an empty cache.
            self::MIX_LAUNCH => [
                self::SCENARIO_ANON_CACHED => 25,
                self::SCENARIO_ANON_UNCACHED => 65,
                self::SCENARIO_USER => 8,
                self::SCENARIO_EDITOR => 1,
                self::SCENARIO_QUEUE => 1,
            ],
            // Almost nothing cacheable, because almost everyone is signed in.
            self::MIX_MEMBERS => [
                self::SCENARIO_ANON_CACHED => 15,
                self::SCENARIO_ANON_UNCACHED => 15,
                self::SCENARIO_USER => 68,
                self::SCENARIO_EDITOR => 1,
                self::SCENARIO_QUEUE => 1,
            ],
            // A team publishing hard: few visitors, many saves, and a queue full of the
            // invalidation work those saves created.
            self::MIX_EDITORIAL => [
                self::SCENARIO_ANON_CACHED => 45,
                self::SCENARIO_ANON_UNCACHED => 20,
                self::SCENARIO_USER => 5,
                self::SCENARIO_EDITOR => 20,
                self::SCENARIO_QUEUE => 10,
            ],
        ];
    }

    /**
     * Builds a workload from a named mix, optionally with measured costs swapped in.
     *
     * @param  array<string, ScenarioCost>  $measured  Keyed by scenario key.
     */
    public static function workload(string $mix = self::MIX_BROWSING, array $measured = []): Workload
    {
        $weights = self::weights()[$mix] ?? self::weights()[self::MIX_BROWSING];
        $scenarios = self::scenarios();

        $entries = [];

        foreach ($weights as $key => $weight) {
            $cost = $measured[$key] ?? $scenarios[$key] ?? null;

            if ($cost === null) {
                continue;
            }

            $entries[] = ['cost' => $cost, 'weight' => (float) $weight];
        }

        return new Workload(
            label: self::mixes()[$mix] ?? $mix,
            entries: $entries,
            thinkTimeSeconds: $mix === self::MIX_EDITORIAL
                // Someone working in the control panel is not reading the page, they are filling it
                // in. The gap between their requests is a fraction of a visitor's.
                ? 4.0
                : Workload::DEFAULT_THINK_TIME,
        );
    }
}
