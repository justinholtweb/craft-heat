<?php

namespace justinholtweb\heat\gql\types;

use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

/**
 * `HeatProjection` — How the site behaves as simultaneous visitors grow, for one traffic mix.
 */
class HeatProjectionType
{
    public static function getName(): string
    {
        return 'HeatProjection';
    }

    public static function getType(): Type
    {
        if ($type = GqlEntityRegistry::getEntity(self::getName())) {
            return $type;
        }

        return GqlEntityRegistry::createEntity(self::getName(), new ObjectType([
            'name' => self::getName(),
            'description' => 'How the site behaves as simultaneous visitors grow, for one traffic mix.',
            'fields' => fn() => [
                'mix' => ['type' => Type::nonNull(Type::string()), 'description' => 'The traffic mix handle.'],
                'costsSource' => ['type' => Type::nonNull(Type::string()), 'description' => 'measured, or estimated when nothing has been measured on this site yet.'],
                'measuredAt' => ['type' => Type::string(), 'description' => 'When the costs were measured. ISO-8601.'],
                'ceiling' => ['type' => HeatWallType::getType(), 'description' => 'The resource that runs out first.'],
                'comfortableVisitors' => ['type' => Type::int(), 'description' => 'Most simultaneous visitors served without queueing.'],
                'breakingVisitors' => ['type' => Type::int(), 'description' => 'Fewest simultaneous visitors at which the site falls over, if within the ladder.'],
                'walls' => ['type' => Type::listOf(HeatWallType::getType()), 'description' => 'Every resource that runs out, first to give out first.'],
                'rows' => ['type' => Type::listOf(HeatProjectionRowType::getType())],
                'advice' => ['type' => Type::listOf(HeatAdviceType::getType())],
                'warnings' => ['type' => Type::listOf(Type::string()), 'description' => 'Reasons to trust these numbers less.'],
            ],
        ]));
    }
}
