<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Gql\Queries;

use CraftCms\Cms\Gql\Queries\Query;
use GraphQL\Type\Definition\Type;
use JustinHoltWeb\Heat\Data\Run;
use JustinHoltWeb\Heat\Gql\GqlAccess;
use JustinHoltWeb\Heat\Gql\Types\HeatTypes;
use JustinHoltWeb\Heat\Services\Capacity;
use JustinHoltWeb\Heat\Services\Costs;
use JustinHoltWeb\Heat\Services\Runs;
use JustinHoltWeb\Heat\Support\Presenter;
use Override;

/**
 * `heatCapacity`, `heatRuns`, `heatRun`, `heatMixes`. Read-only, and only for a schema with
 * `heatProjections:read` that isn't the public schema ({@see GqlAccess}). Every resolver checks
 * again, so a cached schema can never outlive a token losing the scope.
 */
final class HeatQueries extends Query
{
    /** The most simultaneous visitors a projection will be asked about. */
    private const int MAX_VISITORS = 10_000_000;

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public static function getQueries(bool $checkToken = true): array
    {
        if ($checkToken && ! GqlAccess::canRead()) {
            return [];
        }

        return [
            'heatCapacity' => [
                'type' => HeatTypes::projection(),
                'args' => [
                    'mix' => ['type' => Type::string(), 'description' => 'A mix handle from heatMixes. Defaults to the site’s default mix.'],
                    'users' => ['type' => Type::listOf(Type::int()), 'description' => 'Simultaneous visitor counts to project, 1 to 10,000,000. Defaults to Heat’s ladder.'],
                    'thinkTimeSeconds' => ['type' => Type::float(), 'description' => 'Seconds a visitor pauses between pages, 0 to 3600. Defaults to the mix’s own figure.'],
                ],
                'resolve' => self::capacity(...),
                'description' => 'How this site behaves as simultaneous visitors grow, projected now for this machine. Nothing is saved.',
            ],
            'heatRuns' => [
                'type' => Type::listOf(HeatTypes::run()),
                'args' => [
                    'limit' => ['type' => Type::int(), 'defaultValue' => 20, 'description' => '1–100.'],
                    'offset' => ['type' => Type::int(), 'defaultValue' => 0],
                ],
                'resolve' => self::runs(...),
                'description' => 'Kept projections, newest first.',
            ],
            'heatRun' => [
                'type' => HeatTypes::run(),
                'args' => [
                    'id' => ['type' => Type::int(), 'description' => 'Omit for the latest.'],
                ],
                'resolve' => self::run(...),
                'description' => 'One kept projection, or the latest.',
            ],
            'heatMixes' => [
                'type' => Type::listOf(HeatTypes::mix()),
                'resolve' => self::mixes(...),
                'description' => 'The traffic mixes Heat can project.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null
     */
    public static function capacity(mixed $source, array $arguments): ?array
    {
        if (! GqlAccess::canRead()) {
            return null;
        }

        $capacity = app(Capacity::class);
        $mix = $capacity->mix(isset($arguments['mix']) ? (string) $arguments['mix'] : null);

        $ladder = array_values(array_filter(
            array_map('intval', (array) ($arguments['users'] ?? [])),
            static fn (int $count): bool => $count >= 1 && $count <= self::MAX_VISITORS,
        ));

        $think = isset($arguments['thinkTimeSeconds'])
            ? max(0.0, min(3600.0, (float) $arguments['thinkTimeSeconds']))
            : null;

        return Presenter::projection(
            $capacity->projectFor($mix, $ladder === [] ? null : $ladder, $think),
            $mix,
            app(Costs::class)->provenance()['measuredAt'],
            $capacity->contextWarnings(),
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<array<string, mixed>>
     */
    public static function runs(mixed $source, array $arguments): array
    {
        if (! GqlAccess::canRead()) {
            return [];
        }

        $limit = max(1, min(100, (int) ($arguments['limit'] ?? 20)));
        $offset = max(0, (int) ($arguments['offset'] ?? 0));

        return array_map(self::runData(...), app(Runs::class)->all($limit, $offset));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null
     */
    public static function run(mixed $source, array $arguments): ?array
    {
        if (! GqlAccess::canRead()) {
            return null;
        }

        $runs = app(Runs::class);
        $run = isset($arguments['id']) ? $runs->byId((int) $arguments['id']) : $runs->latest();

        return $run !== null ? self::runData($run) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function mixes(): array
    {
        if (! GqlAccess::canRead()) {
            return [];
        }

        return Presenter::mixes();
    }

    /**
     * A run's projection, replayed only when the query asks for it — a list of fifty runs should
     * not cost fifty projections nobody requested.
     *
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>|null
     */
    public static function runProjection(array $source): ?array
    {
        if (! GqlAccess::canRead()) {
            return null;
        }

        $runs = app(Runs::class);
        $run = $runs->byId((int) $source['id']);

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
