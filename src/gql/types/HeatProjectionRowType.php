<?php

namespace justinholtweb\heat\gql\types;

use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

/**
 * `HeatProjectionRow` — What happens at one number of simultaneous visitors.
 */
class HeatProjectionRowType
{
    public static function getName(): string
    {
        return 'HeatProjectionRow';
    }

    public static function getType(): Type
    {
        if ($type = GqlEntityRegistry::getEntity(self::getName())) {
            return $type;
        }

        return GqlEntityRegistry::createEntity(self::getName(), new ObjectType([
            'name' => self::getName(),
            'description' => 'What happens at one number of simultaneous visitors.',
            'fields' => fn() => [
                'visitors' => ['type' => Type::nonNull(Type::int()), 'description' => 'Simultaneous people, each pausing between pages — not requests.'],
                'rps' => ['type' => Type::float(), 'description' => 'Requests per second actually completed.'],
                'utilisation' => ['type' => Type::float(), 'description' => 'How busy the limiting resource is, from 0 to 1.'],
                'p50Ms' => ['type' => Type::float(), 'description' => 'Typical (median) response time, in milliseconds.'],
                'p95Ms' => ['type' => Type::float(), 'description' => 'Response time of the slowest 5% of requests, in milliseconds.'],
                'inFlight' => ['type' => Type::float(), 'description' => 'Requests inside the server at once, on average.'],
                'verdict' => ['type' => Type::nonNull(Type::string()), 'description' => 'ok, queueing or failing.'],
            ],
        ]));
    }
}
