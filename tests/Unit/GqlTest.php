<?php

declare(strict_types=1);

use craft\gql\GqlEntityRegistry;
use craft\models\GqlSchema;
use GraphQL\Type\Definition\ObjectType;
use justinholtweb\heat\gql\GqlAccess;
use justinholtweb\heat\gql\queries\HeatQueries;
use justinholtweb\heat\gql\types\HeatAdviceType;
use justinholtweb\heat\gql\types\HeatMixType;
use justinholtweb\heat\gql\types\HeatProjectionRowType;
use justinholtweb\heat\gql\types\HeatProjectionType;
use justinholtweb\heat\gql\types\HeatRunType;
use justinholtweb\heat\gql\types\HeatWallType;

/**
 * Heat's GraphQL schema, which Heat 6 has to match field for field, and the rule about who may
 * read it. Built without a Craft application: an empty type prefix keeps the registry from asking
 * the general config for one.
 */

beforeEach(function() {
    GqlEntityRegistry::setPrefix('');
    GqlEntityRegistry::flush();
});

/**
 * @return list<string>
 */
function heatFields(string $typeClass): array
{
    $type = $typeClass::getType();
    assert($type instanceof ObjectType);

    return array_keys($type->getFields());
}

it('declares the types the contract names, field for field', function() {
    expect(heatFields(HeatProjectionType::class))->toBe([
        'mix', 'costsSource', 'measuredAt', 'ceiling', 'comfortableVisitors', 'breakingVisitors', 'walls', 'rows', 'advice', 'warnings',
    ])
        ->and(heatFields(HeatWallType::class))->toBe(['resource', 'label', 'rps', 'servers', 'detail'])
        ->and(heatFields(HeatProjectionRowType::class))->toBe(['visitors', 'rps', 'utilisation', 'p50Ms', 'p95Ms', 'inFlight', 'verdict'])
        ->and(heatFields(HeatAdviceType::class))->toBe(['resource', 'title', 'body'])
        ->and(heatFields(HeatRunType::class))->toBe([
            'id', 'mix', 'ceilingRps', 'resource', 'comfortableVisitors', 'breakingVisitors', 'costsSource', 'dateCreated', 'projection',
        ])
        ->and(heatFields(HeatMixType::class))->toBe(['handle', 'label', 'description', 'proOnly']);
});

it('declares the four queries with the contract’s arguments and defaults', function() {
    $queries = HeatQueries::getQueries(false);

    expect(array_keys($queries))->toBe(['heatCapacity', 'heatRuns', 'heatRun', 'heatMixes'])
        ->and(array_keys($queries['heatCapacity']['args']))->toBe(['mix', 'users', 'thinkTimeSeconds'])
        ->and(array_keys($queries['heatRuns']['args']))->toBe(['limit', 'offset'])
        ->and($queries['heatRuns']['args']['limit']['defaultValue'])->toBe(20)
        ->and($queries['heatRuns']['args']['offset']['defaultValue'])->toBe(0)
        ->and(array_keys($queries['heatRun']['args']))->toBe(['id'])
        ->and($queries['heatMixes'])->not->toHaveKey('args');
});

it('only answers a private schema with the heatProjections:read scope', function() {
    $schema = static fn(array $scope, bool $public) => new GqlSchema(['scope' => $scope, 'isPublic' => $public]);

    expect(GqlAccess::canRead($schema(['heatProjections:read'], false)))->toBeTrue()
        ->and(GqlAccess::canRead($schema(['heatProjections:read'], true)))->toBeFalse()
        ->and(GqlAccess::canRead($schema(['sections.news:read'], false)))->toBeFalse()
        ->and(GqlAccess::canRead($schema([], false)))->toBeFalse();
});
