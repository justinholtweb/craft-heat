<?php

namespace justinholtweb\heat\gql\queries;

use craft\gql\base\Query;
use GraphQL\Type\Definition\Type;
use justinholtweb\heat\gql\GqlAccess;
use justinholtweb\heat\gql\resolvers\HeatResolver;
use justinholtweb\heat\gql\types\HeatMixType;
use justinholtweb\heat\gql\types\HeatProjectionType;
use justinholtweb\heat\gql\types\HeatRunType;

/**
 * Heat's read-only GraphQL queries. In the schema only when it has `heatProjections:read` and isn't
 * the public schema.
 *
 * Deliberately narrower than the MCP tools: no machine report, no environment, no control panel
 * URLs, and no way to start a pass. GraphQL tokens end up in front-end builds and CI variables, and
 * none of that belongs anywhere a token can leak to.
 */
class HeatQueries extends Query
{
    /**
     * @return array<string, mixed>
     */
    public static function getQueries(bool $checkToken = true): array
    {
        if ($checkToken && !GqlAccess::canRead()) {
            return [];
        }

        return [
            'heatCapacity' => [
                'type' => HeatProjectionType::getType(),
                'args' => [
                    'mix' => ['type' => Type::string(), 'description' => 'A mix handle from heatMixes. Defaults to the site’s default mix.'],
                    'users' => ['type' => Type::listOf(Type::int()), 'description' => 'Simultaneous visitor counts to project, 1 to 10,000,000. Defaults to Heat’s ladder.'],
                    'thinkTimeSeconds' => ['type' => Type::float(), 'description' => 'Seconds a visitor pauses between pages, 0 to 3600. Defaults to the mix’s own figure.'],
                ],
                'resolve' => [HeatResolver::class, 'capacity'],
                'description' => 'How this site behaves as simultaneous visitors grow, projected now for this machine. Nothing is saved.',
            ],
            'heatRuns' => [
                'type' => Type::listOf(HeatRunType::getType()),
                'args' => [
                    'limit' => ['type' => Type::int(), 'defaultValue' => 20, 'description' => '1–100.'],
                    'offset' => ['type' => Type::int(), 'defaultValue' => 0],
                ],
                'resolve' => [HeatResolver::class, 'runs'],
                'description' => 'Kept projections, newest first.',
            ],
            'heatRun' => [
                'type' => HeatRunType::getType(),
                'args' => [
                    'id' => ['type' => Type::int(), 'description' => 'Omit for the latest.'],
                ],
                'resolve' => [HeatResolver::class, 'run'],
                'description' => 'One kept projection, or the latest.',
            ],
            'heatMixes' => [
                'type' => Type::listOf(HeatMixType::getType()),
                'resolve' => [HeatResolver::class, 'mixes'],
                'description' => 'The traffic mixes Heat can project.',
            ],
        ];
    }
}
