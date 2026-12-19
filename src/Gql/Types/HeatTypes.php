<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Gql\Types;

use CraftCms\Cms\Gql\GqlEntityRegistry;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use JustinHoltWeb\Heat\Gql\Queries\HeatQueries;
use JustinHoltWeb\Heat\Support\Presenter;

/**
 * Heat's GraphQL object types, resolved from the arrays {@see Presenter} builds. Names, fields and
 * descriptions match Heat 5's. No machine or environment details and no control panel URLs: a
 * projection over GraphQL says how much the site can take, not how it is built.
 */
final class HeatTypes
{
    public static function projection(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate('HeatProjection', fn () => new ObjectType([
            'name' => 'HeatProjection',
            'description' => 'How the site behaves as simultaneous visitors grow, for one traffic mix.',
            'fields' => fn () => [
                'mix' => ['type' => Type::nonNull(Type::string()), 'description' => 'The traffic mix handle.'],
                'costsSource' => ['type' => Type::nonNull(Type::string()), 'description' => 'measured, or estimated when nothing has been measured on this site yet.'],
                'measuredAt' => ['type' => Type::string(), 'description' => 'When the costs were measured. ISO-8601.'],
                'ceiling' => ['type' => self::wall(), 'description' => 'The resource that runs out first.'],
                'comfortableVisitors' => ['type' => Type::int(), 'description' => 'Most simultaneous visitors served without queueing.'],
                'breakingVisitors' => ['type' => Type::int(), 'description' => 'Fewest simultaneous visitors at which the site falls over, if within the ladder.'],
                'walls' => ['type' => Type::listOf(self::wall()), 'description' => 'Every resource that runs out, first to give out first.'],
                'rows' => ['type' => Type::listOf(self::row())],
                'advice' => ['type' => Type::listOf(self::advice())],
                'warnings' => ['type' => Type::listOf(Type::string()), 'description' => 'Reasons to trust these numbers less.'],
            ],
        ]));
    }

    public static function wall(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate('HeatWall', fn () => new ObjectType([
            'name' => 'HeatWall',
            'description' => 'One resource that runs out, and the request rate at which it does.',
            'fields' => fn () => [
                'resource' => ['type' => Type::nonNull(Type::string()), 'description' => 'workers, cpu, database or db-connections.'],
                'label' => ['type' => Type::nonNull(Type::string())],
                'rps' => ['type' => Type::float(), 'description' => 'Requests per second this resource allows. Null when it imposes no limit.'],
                'servers' => ['type' => Type::float(), 'description' => 'How many of this resource there are: workers, cores, connections.'],
                'detail' => ['type' => Type::string(), 'description' => 'How that number was arrived at.'],
            ],
        ]));
    }

    public static function row(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate('HeatProjectionRow', fn () => new ObjectType([
            'name' => 'HeatProjectionRow',
            'description' => 'What happens at one number of simultaneous visitors.',
            'fields' => fn () => [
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

    public static function advice(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate('HeatAdvice', fn () => new ObjectType([
            'name' => 'HeatAdvice',
            'description' => 'What to do about one resource that runs out.',
            'fields' => fn () => [
                'resource' => ['type' => Type::nonNull(Type::string())],
                'title' => ['type' => Type::nonNull(Type::string())],
                'body' => ['type' => Type::nonNull(Type::string()), 'description' => 'Paragraphs separated by a blank line.'],
            ],
        ]));
    }

    public static function run(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate('HeatRun', fn () => new ObjectType([
            'name' => 'HeatRun',
            'description' => 'A projection kept with the machine and costs it was taken against.',
            'fields' => fn () => [
                'id' => ['type' => Type::nonNull(Type::int())],
                'mix' => ['type' => Type::nonNull(Type::string())],
                'ceilingRps' => ['type' => Type::float(), 'description' => 'Requests per second at the ceiling.'],
                'resource' => ['type' => Type::string(), 'description' => 'The resource that set the ceiling.'],
                'comfortableVisitors' => ['type' => Type::int()],
                'breakingVisitors' => ['type' => Type::int()],
                'costsSource' => ['type' => Type::nonNull(Type::string()), 'description' => 'measured or estimated.'],
                'dateCreated' => ['type' => Type::string(), 'description' => 'ISO-8601.'],
                'projection' => [
                    'type' => self::projection(),
                    'resolve' => HeatQueries::runProjection(...),
                    'description' => 'Replayed against the machine and costs the run was taken with, not today’s.',
                ],
            ],
        ]));
    }

    public static function mix(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate('HeatMix', fn () => new ObjectType([
            'name' => 'HeatMix',
            'description' => 'A traffic mix Heat can project.',
            'fields' => fn () => [
                'handle' => ['type' => Type::nonNull(Type::string())],
                'label' => ['type' => Type::nonNull(Type::string())],
                'description' => ['type' => Type::string()],
                'proOnly' => ['type' => Type::nonNull(Type::boolean())],
            ],
        ]));
    }
}
