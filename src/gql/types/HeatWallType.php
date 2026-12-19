<?php

namespace justinholtweb\heat\gql\types;

use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

/**
 * `HeatWall` — One resource that runs out, and the request rate at which it does.
 */
class HeatWallType
{
    public static function getName(): string
    {
        return 'HeatWall';
    }

    public static function getType(): Type
    {
        if ($type = GqlEntityRegistry::getEntity(self::getName())) {
            return $type;
        }

        return GqlEntityRegistry::createEntity(self::getName(), new ObjectType([
            'name' => self::getName(),
            'description' => 'One resource that runs out, and the request rate at which it does.',
            'fields' => fn() => [
                'resource' => ['type' => Type::nonNull(Type::string()), 'description' => 'workers, cpu, database or db-connections.'],
                'label' => ['type' => Type::nonNull(Type::string())],
                'rps' => ['type' => Type::float(), 'description' => 'Requests per second this resource allows. Null when it imposes no limit.'],
                'servers' => ['type' => Type::float(), 'description' => 'How many of this resource there are: workers, cores, connections.'],
                'detail' => ['type' => Type::string(), 'description' => 'How that number was arrived at.'],
            ],
        ]));
    }
}
