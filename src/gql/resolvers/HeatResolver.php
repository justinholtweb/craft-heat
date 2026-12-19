<?php

namespace justinholtweb\heat\gql\resolvers;

use justinholtweb\heat\gql\GqlAccess;
use justinholtweb\heat\helpers\Presenter;
use justinholtweb\heat\models\Run;
use justinholtweb\heat\Plugin;

/**
 * Resolvers for Heat's GraphQL queries. Each re-checks the active schema, so a query that slipped
 * into a schema without the scope, or the public schema, still returns nothing.
 *
 * Everything resolves to {@see Presenter} arrays, minus control panel URLs.
 */
class HeatResolver
{
    /** The most simultaneous visitors a projection will be asked about. */
    private const MAX_VISITORS = 10_000_000;

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>|null
     */
    public static function capacity(mixed $source, array $arguments): ?array
    {
        if (!GqlAccess::canRead()) {
            return null;
        }

        $plugin = Plugin::getInstance();
        $mix = $plugin->capacity->mixOrDefault(isset($arguments['mix']) ? (string)$arguments['mix'] : null);

        $ladder = array_values(array_filter(
            array_map('intval', (array)($arguments['users'] ?? [])),
            static fn(int $count): bool => $count >= 1 && $count <= self::MAX_VISITORS,
        ));

        $think = isset($arguments['thinkTimeSeconds'])
            ? max(0.0, min(3600.0, (float)$arguments['thinkTimeSeconds']))
            : null;

        return Presenter::projection(
            $plugin->capacity->projectFor($mix, $ladder === [] ? null : $ladder, $think),
            $mix,
            $plugin->costs->provenance()['measuredAt'],
            $plugin->capacity->contextWarnings(),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     * @return list<array<string, mixed>>
     */
    public static function runs(mixed $source, array $arguments): array
    {
        if (!GqlAccess::canRead()) {
            return [];
        }

        $limit = max(1, min(100, (int)($arguments['limit'] ?? 20)));
        $offset = max(0, (int)($arguments['offset'] ?? 0));

        return array_values(array_map(
            [self::class, 'runData'],
            Plugin::getInstance()->runs->page($limit, $offset),
        ));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>|null
     */
    public static function run(mixed $source, array $arguments): ?array
    {
        if (!GqlAccess::canRead()) {
            return null;
        }

        $runs = Plugin::getInstance()->runs;
        $run = isset($arguments['id']) ? $runs->byId((int)$arguments['id']) : $runs->latest();

        return $run !== null ? self::runData($run) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function mixes(): array
    {
        if (!GqlAccess::canRead()) {
            return [];
        }

        return Presenter::mixes();
    }

    /**
     * `HeatRun.projection`, replayed only when asked for: a list of fifty runs should not rebuild
     * fifty projections nobody requested.
     *
     * @param array<string, mixed> $source
     * @return array<string, mixed>|null
     */
    public static function runProjection(array $source): ?array
    {
        if (!GqlAccess::canRead()) {
            return null;
        }

        $runs = Plugin::getInstance()->runs;
        $run = $runs->byId((int)$source['id']);

        if ($run === null) {
            return null;
        }

        $projection = $runs->replay($run);

        return $projection !== null ? Presenter::projection($projection, $run->mix, $run->measuredAt) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function runData(Run $run): array
    {
        $data = Presenter::run($run);
        unset($data['url']);

        return $data;
    }
}
