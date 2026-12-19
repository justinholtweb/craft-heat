<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Gql;

use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\GqlHelper;
use Throwable;

/**
 * Whether the active GraphQL schema may read Heat's projections and runs.
 *
 * A projection describes the server — how many workers it has, which resource gives out first, at
 * how many visitors the site falls over — which is a map for anyone planning to knock it over. So it
 * is only for a token's schema with `heatProjections:read`, and never for the public schema, whatever
 * its scopes.
 */
final class GqlAccess
{
    /** The schema component; the permission is `heatProjections:read`. */
    public const string SCOPE = 'heatProjections';

    public static function canRead(?GqlSchema $schema = null): bool
    {
        try {
            $schema ??= app(Gql::class)->getActiveSchema();
        } catch (Throwable) {
            return false;
        }

        return ! $schema->isPublic && GqlHelper::canSchema(self::SCOPE, 'read', $schema);
    }
}
