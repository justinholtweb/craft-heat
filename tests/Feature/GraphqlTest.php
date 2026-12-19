<?php

declare(strict_types=1);

use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use JustinHoltWeb\Heat\Gql\Types\HeatTypes;

function heatGql(array $scope, string $query, bool $public = false): array
{
    $gql = app(Gql::class);
    $gql->invalidateCaches();

    return $gql->executeQuery(new GqlSchema(['name' => 'Test', 'scope' => $scope, 'isPublic' => $public]), $query);
}

it('answers a schema with the scope', function () {
    $run = $this->keepRun();

    $result = heatGql(['heatProjections:read'], '{
        heatCapacity(mix: "launch", users: [10, 0, 100], thinkTimeSeconds: 99999) {
            mix costsSource ceiling { resource label rps servers detail } comfortableVisitors
            rows { visitors rps utilisation p50Ms p95Ms inFlight verdict } advice { resource title body } warnings
        }
        heatRuns { id mix ceilingRps resource costsSource dateCreated }
        heatRun { id projection { rows { visitors } } }
        heatMixes { handle label description proOnly }
    }');

    expect($result['errors'] ?? null)->toBeNull()
        ->and($result['data']['heatCapacity']['mix'])->toBe('launch')
        // Clamped silently: the 0 is dropped and the think time held at an hour.
        ->and(array_column($result['data']['heatCapacity']['rows'], 'visitors'))->toBe([10, 100])
        ->and($result['data']['heatRuns'][0]['id'])->toBe($run->id)
        ->and(array_column($result['data']['heatRun']['projection']['rows'], 'visitors'))->toBe([10, 100, 1000])
        ->and(array_column($result['data']['heatMixes'], 'handle'))->toBe(['browsing', 'launch', 'members', 'editorial']);
});

it('has the agreed fields and no client, url or machine details', function () {
    expect(array_keys(HeatTypes::projection()->getFields()))->toBe(['mix', 'costsSource', 'measuredAt', 'ceiling', 'comfortableVisitors', 'breakingVisitors', 'walls', 'rows', 'advice', 'warnings'])
        ->and(array_keys(HeatTypes::run()->getFields()))->toBe(['id', 'mix', 'ceilingRps', 'resource', 'comfortableVisitors', 'breakingVisitors', 'costsSource', 'dateCreated', 'projection'])
        ->and(array_keys(HeatTypes::wall()->getFields()))->toBe(['resource', 'label', 'rps', 'servers', 'detail'])
        ->and(array_keys(HeatTypes::row()->getFields()))->toBe(['visitors', 'rps', 'utilisation', 'p50Ms', 'p95Ms', 'inFlight', 'verdict'])
        ->and(array_keys(HeatTypes::mix()->getFields()))->toBe(['handle', 'label', 'description', 'proOnly'])
        ->and(array_keys(HeatTypes::advice()->getFields()))->toBe(['resource', 'title', 'body']);
});

it('gives nothing to a schema without the scope, or to the public schema', function () {
    $without = heatGql([], '{ heatRuns { id } }');
    expect($without['data']['heatRuns'] ?? null)->toBeNull();

    $public = heatGql(['heatProjections:read'], '{ heatRuns { id } heatMixes { handle } }', public: true);
    expect($public['data']['heatRuns'] ?? null)->toBeEmpty()
        ->and($public['data']['heatMixes'] ?? null)->toBeEmpty();
});
