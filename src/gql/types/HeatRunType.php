<?php

namespace justinholtweb\heat\gql\types;

use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use justinholtweb\heat\gql\resolvers\HeatResolver;

/**
 * `HeatRun` — A projection kept with the machine and costs it was taken against.
 */
class HeatRunType
{
    public static function getName(): string
    {
        return 'HeatRun';
    }

    public static function getType(): Type
    {
        if ($type = GqlEntityRegistry::getEntity(self::getName())) {
            return $type;
        }

        return GqlEntityRegistry::createEntity(self::getName(), new ObjectType([
            'name' => self::getName(),
            'description' => 'A projection kept with the machine and costs it was taken against.',
            'fields' => fn() => [
                'id' => ['type' => Type::nonNull(Type::int())],
                'mix' => ['type' => Type::nonNull(Type::string())],
                'ceilingRps' => ['type' => Type::float(), 'description' => 'Requests per second at the ceiling.'],
                'resource' => ['type' => Type::string(), 'description' => 'The resource that set the ceiling.'],
                'comfortableVisitors' => ['type' => Type::int()],
                'breakingVisitors' => ['type' => Type::int()],
                'costsSource' => ['type' => Type::nonNull(Type::string()), 'description' => 'measured or estimated.'],
                'dateCreated' => ['type' => Type::string(), 'description' => 'ISO-8601.'],
                'projection' => [
                    'type' => HeatProjectionType::getType(),
                    'resolve' => [HeatResolver::class, 'runProjection'],
                    'description' => 'Replayed against the machine and costs the run was taken with, not today’s.',
                ],
            ],
        ]));
    }
}
