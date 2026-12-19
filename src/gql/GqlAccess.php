<?php

namespace justinholtweb\heat\gql;

use Craft;
use craft\errors\GqlException;
use craft\helpers\Gql as GqlHelper;
use craft\models\GqlSchema;

/**
 * Whether the active GraphQL schema may read Heat's projections and runs.
 *
 * A projection says how much traffic it takes to knock the site over and which resource gives out
 * first, which is exactly the information somebody planning to knock it over would want. So it is
 * only for a token whose schema has `heatProjections:read`, and never for the public schema,
 * whatever its scopes.
 */
class GqlAccess
{
    /** The schema component; the permission is `heatProjections:read`. */
    public const SCOPE = 'heatProjections';

    public static function canRead(?GqlSchema $schema = null): bool
    {
        if ($schema === null) {
            try {
                $schema = Craft::$app->getGql()->getActiveSchema();
            } catch (GqlException) {
                return false;
            }
        }

        return !$schema->isPublic && GqlHelper::canSchema(self::SCOPE, 'read', $schema);
    }
}
