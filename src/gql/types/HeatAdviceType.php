<?php

namespace justinholtweb\heat\gql\types;

use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

/**
 * `HeatAdvice` — What to do about one resource that runs out.
 */
class HeatAdviceType
{
    public static function getName(): string
    {
        return 'HeatAdvice';
    }

    public static function getType(): Type
    {
        if ($type = GqlEntityRegistry::getEntity(self::getName())) {
            return $type;
        }

        return GqlEntityRegistry::createEntity(self::getName(), new ObjectType([
            'name' => self::getName(),
            'description' => 'What to do about one resource that runs out.',
            'fields' => fn() => [
                'resource' => ['type' => Type::nonNull(Type::string())],
                'title' => ['type' => Type::nonNull(Type::string())],
                'body' => ['type' => Type::nonNull(Type::string()), 'description' => 'Paragraphs separated by a blank line.'],
            ],
        ]));
    }
}
