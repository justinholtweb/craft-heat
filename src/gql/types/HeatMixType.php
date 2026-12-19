<?php

namespace justinholtweb\heat\gql\types;

use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

/**
 * `HeatMix` — A traffic mix Heat can project.
 */
class HeatMixType
{
    public static function getName(): string
    {
        return 'HeatMix';
    }

    public static function getType(): Type
    {
        if ($type = GqlEntityRegistry::getEntity(self::getName())) {
            return $type;
        }

        return GqlEntityRegistry::createEntity(self::getName(), new ObjectType([
            'name' => self::getName(),
            'description' => 'A traffic mix Heat can project.',
            'fields' => fn() => [
                'handle' => ['type' => Type::nonNull(Type::string())],
                'label' => ['type' => Type::nonNull(Type::string())],
                'description' => ['type' => Type::string()],
                'proOnly' => ['type' => Type::nonNull(Type::boolean())],
            ],
        ]));
    }
}
