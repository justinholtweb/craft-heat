<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Support;

use DateTimeInterface;
use JustinHoltWeb\Heat\Capacity\Bottleneck;
use JustinHoltWeb\Heat\Capacity\Projection;
use JustinHoltWeb\Heat\Capacity\ProjectionRow;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Data\Resources;
use JustinHoltWeb\Heat\Data\Run;
use JustinHoltWeb\Heat\Services\Machine;

/**
 * The one output shape for projections, runs, mixes and the machine, shared by the MCP tools,
 * GraphQL and `heat:capacity --json`.
 *
 * Three surfaces reading one function is what stops them drifting: a wall that is called `rps` in
 * one place and `ceiling` in another is a small thing until an agent, a dashboard and a script all
 * disagree about what the site can take. Everything here is plain arrays built from Heat's own
 * models, with no application needed, so the shapes can be pinned by unit tests.
 *
 * The names are a public contract — MCP tool output and GraphQL fields, identical in Heat 5 and 6
 * (this file mirrors Heat 5's `helpers/Presenter.php` line for line). Add keys; never rename one.
 * Numbers are rounded here, once, to the precision they deserve (requests per second to two
 * places, milliseconds to one), so the two major versions serialise the same projection to the
 * same bytes. A value that is infinite — a resource that imposes no limit, a response time past
 * saturation — is null, never the string "INF".
 */
final class Presenter
{
    /** What each mix is for, in the words the README uses. */
    private const array MIX_DESCRIPTIONS = [
        Presets::MIX_BROWSING => 'A settled site with a working cache and a trickle of editing.',
        Presets::MIX_LAUNCH => 'The case worth planning for: the campaign lands and the cache is cold.',
        Presets::MIX_MEMBERS => 'Almost nothing cacheable, because almost everyone is signed in.',
        Presets::MIX_EDITORIAL => 'A team publishing hard, and a queue full of the work those saves created.',
    ];

    public const string COSTS_MEASURED = 'measured';

    public const string COSTS_ESTIMATED = 'estimated';

    /** Machine values reported by `heat_machine`, with their labels and units. */
    private const array MACHINE_VALUES = [
        'phpWorkers' => ['PHP workers', 'workers'],
        'cpuCores' => ['CPU cores', 'cores'],
        'availableMemoryMb' => ['Memory for the worker pool', 'MB'],
        'phpMemoryLimitMb' => ['PHP memory_limit', 'MB'],
        'dbMaxConnections' => ['Database connection limit', 'connections'],
        'dbCores' => ['Query parallelism', 'queries at once'],
        'requestTimeoutSeconds' => ['Request timeout', 'seconds'],
        'listenBacklog' => ['Listen backlog', 'requests'],
    ];

    /**
     * Craft and Laravel settings `heat_machine` reports. Heat 5 reports Craft 5's (`cacheClass`,
     * `generateTransformsBeforePageLoad`…); these are their Craft 6 equivalents, read from the
     * Laravel configuration Craft 6 runs on.
     */
    private const array CRAFT_VALUES = [
        'craftVersion', 'edition', 'environment', 'appDebug', 'devMode', 'templateCaching', 'allowAdminChanges',
        'runQueueAutomatically', 'maxRevisions', 'cacheDriver', 'cacheIsShared', 'sessionDriver', 'queueDriver',
        'configCached', 'routesCached', 'staticCachePlugin', 'siteCount', 'entryCount', 'userCount', 'pluginCount',
    ];

    public static function date(?DateTimeInterface $date): ?string
    {
        return $date?->format(DateTimeInterface::ATOM);
    }

    public static function costsSource(bool $measured): string
    {
        return $measured ? self::COSTS_MEASURED : self::COSTS_ESTIMATED;
    }

    /**
     * One resource that gives out: the `HeatWall` shape.
     *
     * @return array{resource: string, label: string, rps: float|null, servers: float|null, detail: string}
     */
    public static function wall(Bottleneck $bottleneck): array
    {
        return [
            'resource' => $bottleneck->key(),
            'label' => $bottleneck->label(),
            'rps' => self::number($bottleneck->ceiling(), 2),
            'servers' => self::number($bottleneck->center->servers, 2),
            'detail' => $bottleneck->center->capacityNote,
        ];
    }

    /**
     * Every wall, first to give out first.
     *
     * @return list<array{resource: string, label: string, rps: float|null, servers: float|null, detail: string}>
     */
    public static function walls(Projection $projection): array
    {
        return array_map(self::wall(...), $projection->bottlenecks);
    }

    /**
     * One rung of the ladder: the `HeatProjectionRow` shape. `verdict` is `ok`, `queueing` or
     * `failing` — the words, never a colour.
     *
     * @return array{visitors: int, rps: float|null, utilisation: float|null, p50Ms: float|null, p95Ms: float|null, inFlight: float|null, verdict: string}
     */
    public static function row(ProjectionRow $row): array
    {
        return [
            'visitors' => $row->users,
            'rps' => self::number($row->throughput, 2),
            'utilisation' => self::number($row->utilization, 4),
            'p50Ms' => self::number($row->p50Seconds * 1000, 1),
            'p95Ms' => self::number($row->p95Seconds * 1000, 1),
            'inFlight' => self::number($row->inFlight, 2),
            'verdict' => $row->verdict->value,
        ];
    }

    /**
     * What to do about each wall, in the order they give out: the `HeatAdvice` shape. The body is
     * the summary followed by each step, as paragraphs separated by a blank line.
     *
     * @return list<array{resource: string, title: string, body: string}>
     */
    public static function advice(Projection $projection): array
    {
        $advice = [];

        foreach ($projection->bottlenecks as $bottleneck) {
            if ($bottleneck->title === '') {
                continue;
            }

            $advice[] = [
                'resource' => $bottleneck->key(),
                'title' => $bottleneck->title,
                'body' => implode("\n\n", array_values(array_filter(
                    [$bottleneck->summary, ...$bottleneck->steps],
                    static fn (string $paragraph): bool => trim($paragraph) !== '',
                ))),
            ];
        }

        return $advice;
    }

    /**
     * The warnings that belong to the screen a projection is shown on rather than to the projection
     * itself — the same ones the overview shows above it.
     *
     * @return list<string>
     */
    public static function contextWarnings(bool $isPro, bool $measuredElsewhere): array
    {
        $warnings = [];

        if (! $isPro) {
            $warnings[] = 'Lite models visitor traffic only. Editors saving entries and the queue work those saves create are excluded, and both are expensive — so this ceiling is higher than the one a site with people working in it would see.';
        }

        if ($measuredElsewhere) {
            $warnings[] = 'These costs were measured on a different environment from this one. Costs from a laptop and a machine configured for production are each reasonable and together meaningless — measure again here, or set the machine overrides deliberately.';
        }

        return $warnings;
    }

    /**
     * A projection: the `HeatProjection` shape.
     *
     * @param  list<string>  $extraWarnings  See {@see contextWarnings()}.
     * @return array<string, mixed>
     */
    public static function projection(Projection $projection, string $mix, ?DateTimeInterface $measuredAt = null, array $extraWarnings = []): array
    {
        $bottleneck = $projection->bottleneck();

        return [
            'mix' => $mix,
            'costsSource' => self::costsSource($projection->isMeasured()),
            'measuredAt' => self::date($measuredAt),
            'ceiling' => $bottleneck !== null ? self::wall($bottleneck) : null,
            'comfortableVisitors' => $projection->comfortableUsers,
            'breakingVisitors' => $projection->breakingUsers,
            'walls' => self::walls($projection),
            'rows' => array_map(self::row(...), $projection->rows),
            'advice' => self::advice($projection),
            'warnings' => self::warnings($projection, $extraWarnings),
        ];
    }

    /**
     * What a projection was computed against: the machine it modelled, the think time, and every
     * judgement call it rests on, in words.
     *
     * @return array<string, mixed>
     */
    public static function assumptions(Projection $projection): array
    {
        $resources = $projection->resources;

        return [
            'thinkTimeSeconds' => self::number($projection->workload->thinkTimeSeconds, 2),
            'workers' => $resources->phpWorkers,
            'cores' => self::number($resources->cpuCores, 2),
            'memoryMb' => self::number($resources->availableMemoryMb, 0),
            'connections' => $resources->dbMaxConnections,
            'queryParallelism' => self::number($resources->dbCores, 2),
            'requestTimeoutSeconds' => self::number($resources->requestTimeoutSeconds, 2),
            'notes' => $projection->assumptions,
        ];
    }

    /**
     * `heat_project`: the projection with its assumptions. Never saved.
     *
     * @param  list<string>  $extraWarnings
     * @return array<string, mixed>
     */
    public static function project(Projection $projection, string $mix, ?DateTimeInterface $measuredAt = null, array $extraWarnings = []): array
    {
        $data = self::projection($projection, $mix, $measuredAt, $extraWarnings);

        return [
            'mix' => $data['mix'],
            'costsSource' => $data['costsSource'],
            'measuredAt' => $data['measuredAt'],
            'assumptions' => self::assumptions($projection),
            'ceiling' => $data['ceiling'],
            'comfortableVisitors' => $data['comfortableVisitors'],
            'breakingVisitors' => $data['breakingVisitors'],
            'walls' => $data['walls'],
            'rows' => $data['rows'],
            'advice' => $data['advice'],
            'warnings' => $data['warnings'],
        ];
    }

    /**
     * `heat_status`: the headline for the default mix.
     *
     * @param  list<string>  $extraWarnings
     * @return array<string, mixed>
     */
    public static function status(
        Projection $projection,
        string $mix,
        string $edition,
        ?DateTimeInterface $measuredAt,
        ?string $client,
        array $extraWarnings = [],
        ?string $url = null,
    ): array {
        $bottleneck = $projection->bottleneck();

        return [
            'edition' => $edition,
            'costsSource' => self::costsSource($projection->isMeasured()),
            'measuredAt' => self::date($measuredAt),
            'client' => $client,
            'ceiling' => [
                'rps' => self::number($projection->maxThroughput, 2),
                'resource' => $bottleneck?->key(),
                'label' => $bottleneck?->label(),
            ],
            'comfortableVisitors' => $projection->comfortableUsers,
            'breakingVisitors' => $projection->breakingUsers,
            'mix' => $mix,
            'walls' => self::walls($projection),
            'warnings' => self::warnings($projection, $extraWarnings),
            'url' => $url,
        ];
    }

    /**
     * The preset mixes: the `HeatMix` shape.
     *
     * @return list<array{handle: string, label: string, description: string, proOnly: bool}>
     */
    public static function mixes(): array
    {
        $mixes = [];

        foreach (Presets::mixes() as $handle => $label) {
            $mixes[] = [
                'handle' => $handle,
                'label' => $label,
                'description' => self::MIX_DESCRIPTIONS[$handle] ?? '',
                // Every mix runs on Lite: Lite drops the editor and queue share from whichever mix is
                // chosen rather than refusing a mix, so none of them is Pro-only.
                'proOnly' => false,
            ];
        }

        return $mixes;
    }

    /**
     * `heat_machine`: each value the model uses, and how Heat came by it.
     *
     * `provenance` is `read` (taken from the machine), `inferred` (worked out from something else),
     * `default` (guessed) or `override` (set in Heat's settings, which wins). `craft` lists the Craft
     * and Laravel configuration that changes capacity, each with the concern it raises, if any.
     *
     * @param  array<string, mixed>  $report  {@see Machine::report()}
     * @param  list<array<string, mixed>>  $findings  {@see Machine::findings()}
     * @param  list<string>  $overridden  Resource fields set in Heat's settings.
     * @return array{values: list<array<string, mixed>>, craft: list<array<string, mixed>>}
     */
    public static function machine(Resources $resources, array $report, array $findings = [], array $overridden = []): array
    {
        $values = [];
        $resourceValues = $resources->toArray();
        $sources = self::sources($report);

        foreach (self::MACHINE_VALUES as $key => [$label, $unit]) {
            if (in_array($key, $overridden, true)) {
                $provenance = 'override';
                $source = 'Heat’s settings';
            } else {
                $provenance = $resources->sources[$key] ?? self::impliedProvenance($key, $report);
                $source = $sources[$key] ?? null;
            }

            $value = $resourceValues[$key] ?? null;

            $values[] = [
                'key' => $key,
                'label' => $label,
                'value' => is_float($value) ? self::number($value, 2) : $value,
                'unit' => $unit,
                'provenance' => $provenance,
                'source' => $source,
            ];
        }

        $concerns = [];

        foreach ($findings as $finding) {
            if (isset($finding['key'], $finding['message']) && ! isset($concerns[$finding['key']])) {
                $concerns[(string) $finding['key']] = (string) $finding['message'];
            }
        }

        $craft = [];
        $craftReport = (array) ($report['craft'] ?? []);

        foreach (self::CRAFT_VALUES as $key) {
            if (! array_key_exists($key, $craftReport)) {
                continue;
            }

            $craft[] = [
                'key' => $key,
                'value' => $craftReport[$key],
                'concern' => $concerns[$key] ?? null,
            ];
        }

        return ['values' => $values, 'craft' => $craft];
    }

    /**
     * A stored run's headline: the `HeatRun` summary shape.
     *
     * @return array<string, mixed>
     */
    public static function run(Run $run, ?string $url = null): array
    {
        return [
            'id' => (int) $run->id,
            'mix' => $run->mix,
            'ceilingRps' => $run->maxThroughput !== null ? self::number($run->maxThroughput, 2) : null,
            'resource' => $run->bottleneck !== '' ? $run->bottleneck : null,
            'comfortableVisitors' => $run->comfortableUsers,
            'breakingVisitors' => $run->breakingUsers,
            'costsSource' => self::costsSource($run->measured),
            'dateCreated' => self::date($run->dateCreated),
            'url' => $url,
        ];
    }

    /**
     * `heat:capacity --json`.
     *
     * Every key the command has always printed keeps its old name and shape — `heat-load validate
     * --projection` reads them — with the presenter's fields added alongside. Where a presenter
     * field would collide with an old key (`rows`, `assumptions`, `warnings`), the old one stays.
     * Infinite values, which the old output could not encode at all, become null.
     *
     * @param  list<string>  $extraWarnings
     * @return array<string, mixed>
     */
    public static function capacityJson(
        Projection $projection,
        string $mix,
        ?DateTimeInterface $measuredAt = null,
        ?string $client = null,
        array $extraWarnings = [],
    ): array {
        $legacy = self::finite($projection->toArray());
        $presented = self::projection($projection, $mix, $measuredAt, $extraWarnings);

        $additions = [
            'mix' => $presented['mix'],
            'costsSource' => $presented['costsSource'],
            'measuredAt' => $presented['measuredAt'],
            'client' => $client,
            'ceiling' => $presented['ceiling'],
            'comfortableVisitors' => $presented['comfortableVisitors'],
            'breakingVisitors' => $presented['breakingVisitors'],
            'walls' => $presented['walls'],
            'advice' => $presented['advice'],
        ];

        return $legacy + $additions;
    }

    /**
     * Rounds a number for output, and turns anything infinite or undefined into null.
     */
    public static function number(float|int $value, int $precision): ?float
    {
        $value = (float) $value;

        if (! is_finite($value)) {
            return null;
        }

        return round($value, $precision);
    }

    /**
     * @param  list<string>  $extra
     * @return list<string>
     */
    private static function warnings(Projection $projection, array $extra): array
    {
        return array_values(array_unique(array_merge($projection->warnings, $extra)));
    }

    /**
     * Replaces infinities and NaN anywhere in a nested array with null.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private static function finite(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::finite($value);
            } elseif (is_float($value) && ! is_finite($value)) {
                $data[$key] = null;
            }
        }

        return $data;
    }

    /**
     * Where each machine value came from, in words, from the probe report.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, string|null>
     */
    private static function sources(array $report): array
    {
        $server = (array) ($report['server'] ?? []);
        $php = (array) ($report['php'] ?? []);
        $database = (array) ($report['database'] ?? []);

        $driver = isset($database['driver']) ? (string) $database['driver'] : null;

        return [
            'phpWorkers' => isset($php['poolFile']) ? (string) $php['poolFile'] : (isset($php['workerSource']) ? (string) $php['workerSource'] : null),
            'cpuCores' => isset($server['cpuSource']) ? (string) $server['cpuSource'] : null,
            'availableMemoryMb' => isset($server['memorySource']) ? (string) $server['memorySource'] : null,
            'phpMemoryLimitMb' => 'memory_limit',
            'dbMaxConnections' => $driver !== null ? $driver.' max_connections' : null,
            'dbCores' => isset($database['coreSource']) ? (string) $database['coreSource'] : null,
            'requestTimeoutSeconds' => 'max_execution_time, capped at the usual 60-second web server timeout',
            'listenBacklog' => 'listen.backlog',
        ];
    }

    /**
     * Provenance for the values the probes do not track one by one.
     *
     * @param  array<string, mixed>  $report
     */
    private static function impliedProvenance(string $key, array $report): string
    {
        $php = (array) ($report['php'] ?? []);

        return match ($key) {
            'phpMemoryLimitMb' => isset($php['memoryLimitMb']) ? Resources::SOURCE_READ : Resources::SOURCE_DEFAULT,
            'listenBacklog' => isset($php['listenBacklog']) ? Resources::SOURCE_READ : Resources::SOURCE_DEFAULT,
            'requestTimeoutSeconds' => Resources::SOURCE_INFERRED,
            default => Resources::SOURCE_DEFAULT,
        };
    }
}
