<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Capacity;

use JustinHoltWeb\Heat\Data\Resources;
use JustinHoltWeb\Heat\Data\Workload;

/**
 * What to actually do about the wall you are going to hit.
 *
 * Naming a bottleneck is the easy half and the useless half. "You are worker-bound" is true of
 * nearly every Craft site under load and tells nobody what to change on Monday morning. The text
 * here is written to be the part worth reading: it quotes the numbers Heat measured on *this*
 * machine, it says which fix multiplies capacity and which merely adds to it, and — the part most
 * capacity tools skip — it says when a fix is the wrong one, because "raise pm.max_children" is
 * advice that has taken down more sites than it has saved.
 *
 * Pure functions over the model's own inputs, so the advice can be tested against a described
 * machine rather than reviewed by eye.
 */
final class Remediation
{
    /**
     * @return array{title: string, summary: string, steps: list<string>}
     */
    public static function for(ServiceCenter $center, Resources $resources, Workload $workload, ?ServiceCenter $next = null): array
    {
        return match ($center->key) {
            CapacityModel::CENTER_WORKERS => self::workers($center, $resources, $workload, $next),
            CapacityModel::CENTER_CPU => self::cpu($center, $resources, $workload),
            CapacityModel::CENTER_DATABASE => self::database($center, $resources, $workload),
            CapacityModel::CENTER_DB_CONNECTIONS => self::dbConnections($center, $resources, $workload),
            default => [
                'title' => $center->label,
                'summary' => sprintf(
                    '%s runs out first, at %s requests per second.',
                    $center->label,
                    self::rps($center->ceiling()),
                ),
                'steps' => [],
            ],
        };
    }

    /**
     * @return array{title: string, summary: string, steps: list<string>}
     */
    private static function workers(ServiceCenter $center, Resources $resources, Workload $workload, ?ServiceCenter $next): array
    {
        $workers = (int) $center->servers;
        $workerMs = $workload->workerSeconds() * 1000;
        $memoryPerWorker = max($workload->workerMemoryMb(), 1.0);
        $ramSupports = $resources->memoryLimitedWorkers($memoryPerWorker);

        $steps = [];

        // The outbound-call trap, first, because it is the one nobody expects and the cheapest to
        // fix: a worker blocked on somebody else's server is consuming your entire concurrency
        // budget while consuming none of your CPU, so the box looks idle while the site is down.
        $externalShare = $workload->workerSeconds() > 0
            ? $workload->externalSeconds() / $workload->workerSeconds()
            : 0.0;

        if ($externalShare >= 0.15) {
            $steps[] = sprintf(
                'Roughly %d%% of every request’s worker time (%s of %s) is spent blocked on an outbound HTTP call, not doing any work of your own. That time counts fully against this ceiling while using no CPU at all — which is why the server can look idle at the exact moment the site stops responding. Move the call into a queue job, cache its response, or at minimum give it a timeout short enough that a slow third party cannot hold your whole pool.',
                (int) round($externalShare * 100),
                self::ms($workload->externalSeconds() * 1000),
                self::ms($workerMs),
            );
        }

        // Caching that keeps requests off PHP entirely is the only lever here that multiplies
        // rather than adds, so it is stated in those terms.
        $hitRate = $workload->proxyHitRate();

        if ($hitRate < 0.6) {
            $steps[] = sprintf(
                'Only %d%% of the modelled traffic is served without touching PHP. Requests answered by a reverse proxy, a static cache or a CDN edge never take a worker, so they do not count against this ceiling at all — pushing the hit rate to 80%% would put this ceiling at roughly %s requests per second without changing a line of the site. This is the only fix on the list that multiplies capacity; everything else adds to it.',
                (int) round($hitRate * 100),
                self::rps($center->ceiling() * self::hitRateMultiplier($hitRate, 0.8)),
            );
        }

        if ($resources->isOverProvisioned($memoryPerWorker)) {
            $steps[] = sprintf(
                'Do not raise the pool. It is already configured for %d workers, and at %s of peak memory each, the %s of RAM available supports %d. Under real load the pool will fork past what the box has and the OOM killer will pick something to kill — frequently the database, which turns a slow site into a broken one. Either lower pm.max_children to %d or add memory.',
                $resources->phpWorkers,
                self::mb($memoryPerWorker),
                self::mb($resources->availableMemoryMb),
                $ramSupports,
                $ramSupports,
            );
        } elseif ($ramSupports > $workers && $ramSupports !== PHP_INT_MAX) {
            $headroom = sprintf(
                'There is RAM for %d workers and only %d are configured. Raising pm.max_children to %d moves this ceiling to about %s requests per second',
                $ramSupports,
                $workers,
                $ramSupports,
                self::rps($ramSupports / max($workload->workerSeconds(), 1e-9)),
            );

            $steps[] = $next !== null
                ? $headroom.sprintf(
                    ' — but check the next wall before you do: %s gives out at %s requests per second, so the real gain stops there.',
                    $next->phrase(),
                    self::rps($next->ceiling()),
                )
                : $headroom.'.';
        }

        $steps[] = sprintf(
            'Cut the time a worker is held. A request currently occupies one for %s; halving that doubles this ceiling, and the split says where to look — %s in the database, %s on CPU%s.',
            self::ms($workerMs),
            self::ms($workload->databaseSeconds() * 1000),
            self::ms($workload->cpuSeconds() * 1000),
            $workload->externalSeconds() > 0 ? sprintf(', %s waiting on external calls', self::ms($workload->externalSeconds() * 1000)) : '',
        );

        $steps[] = sprintf(
            'Watch the backlog, not just the average. Past this ceiling requests queue on the listen socket, and once more than %d are waiting the socket refuses them and visitors get a 502 rather than a slow page. Long before that, any request still queued at %s hits the request timeout and becomes a 504.',
            $resources->listenBacklog,
            self::seconds($resources->requestTimeoutSeconds),
        );

        return [
            'title' => 'The PHP worker pool runs out first',
            'summary' => sprintf(
                '%d workers, each held for %s per request, is %s requests per second — and a worker is held for the whole request, including every millisecond it spends waiting on something else.',
                $workers,
                self::ms($workerMs),
                self::rps($center->ceiling()),
            ),
            'steps' => $steps,
        ];
    }

    /**
     * @return array{title: string, summary: string, steps: list<string>}
     */
    private static function cpu(ServiceCenter $center, Resources $resources, Workload $workload): array
    {
        $steps = [];

        $steps[] = sprintf(
            'Confirm OPcache is on and big enough to hold the whole codebase. Craft plus its dependencies is tens of thousands of files; recompiling any of them per request shows up here and nowhere else, and it is the single largest CPU line item on a misconfigured box.',
        );

        if ($resources->databaseSharesHost) {
            $steps[] = sprintf(
                'The database is on this machine, so its CPU comes out of the same %s cores. Heat charges %d%% of database busy time to CPU on that basis (%s of the %s per request). Moving the database to its own host does not make queries faster, but it stops them competing with template rendering for the same cores.',
                self::cores($resources->cpuCores),
                (int) round(Workload::DB_CPU_FRACTION * 100),
                self::ms($workload->databaseSeconds() * Workload::DB_CPU_FRACTION * 1000),
                self::ms($workload->cpuSeconds() * 1000),
            );
        }

        $steps[] = 'Cache the expensive fragments. A `{% cache %}` around a nav, a listing or anything that loops over elements removes both the template work and the queries behind it from every request that hits the cache.';

        $steps[] = 'Keep image transforms out of the request. A transform generated on demand is CPU spent while a visitor waits and a worker is held; generate them in a queue job, or on upload.';

        $steps[] = sprintf(
            'More cores raise this ceiling proportionally: %s per request over %s cores is %s requests per second, so doubling cores doubles it — which makes this the one bottleneck you can genuinely buy your way out of.',
            self::ms($workload->cpuSeconds() * 1000),
            self::cores($resources->cpuCores),
            self::rps($center->ceiling()),
        );

        return [
            'title' => 'CPU saturates first',
            'summary' => sprintf(
                '%s of CPU per request across %s cores is %s requests per second. The worker pool is configured larger than the CPU can feed, so raising it further only makes every request slower at the same total throughput.',
                self::ms($workload->cpuSeconds() * 1000),
                self::cores($resources->cpuCores),
                self::rps($center->ceiling()),
            ),
            'steps' => $steps,
        ];
    }

    /**
     * @return array{title: string, summary: string, steps: list<string>}
     */
    private static function database(ServiceCenter $center, Resources $resources, Workload $workload): array
    {
        $queries = $workload->meanQueries();

        $steps = [];

        if ($queries >= 60) {
            $steps[] = sprintf(
                'An average request runs %d queries. That is the number to attack first, and in Craft it is almost always eager-loading: an element query in a template that then reads a relation, an asset or a Matrix field per result turns one query into one per row. `.with([...])` on the query, and `craft.app.elements` eager-loading in the plugin code paths, collapse those back into one.',
                (int) round($queries),
            );
        }

        $steps[] = sprintf(
            'The limit is parallelism, not connections. This database can genuinely run about %s queries at once; the connection limit of %d is a different number entirely, and raising it does not add a single unit of the capacity that is actually short here.',
            self::cores($resources->dbCores),
            $resources->dbMaxConnections,
        );

        $steps[] = 'Size the InnoDB buffer pool to hold the working set. A query served from memory is CPU; the same query served from disk is an order of magnitude of wait, and it is charged to exactly this ceiling.';

        $steps[] = 'Check the slow query log under load rather than at rest. The queries that matter here are the ones that are merely mediocre and run on every request, not the one nightly report that takes four seconds.';

        // Not built with sprintf: a Twig tag in the text means a literal `%` immediately before a
        // letter, which sprintf reads as a conversion specifier and then throws about.
        $steps[] = 'Cache at the layer above. Every request served from a `{% cache %}` block or a '
            .'full-page cache removes its whole '.self::ms($workload->databaseSeconds() * 1000)
            .' of database time, which is worth more than making the queries faster.';

        return [
            'title' => 'The database runs out of parallelism first',
            'summary' => sprintf(
                '%s of database time per request (%d queries) against roughly %s of real query parallelism is %s requests per second.',
                self::ms($workload->databaseSeconds() * 1000),
                (int) round($queries),
                self::cores($resources->dbCores),
                self::rps($center->ceiling()),
            ),
            'steps' => $steps,
        ];
    }

    /**
     * @return array{title: string, summary: string, steps: list<string>}
     */
    private static function dbConnections(ServiceCenter $center, Resources $resources, Workload $workload): array
    {
        return [
            'title' => 'The database connection limit runs out first',
            'summary' => sprintf(
                'A Craft request holds its database connection for the whole %s it runs, so %d usable connections is %s requests per second — and the worker pool is sized to demand more than that.',
                self::ms($workload->workerSeconds() * 1000),
                $resources->usableDbConnections(),
                self::rps($center->ceiling()),
            ),
            'steps' => [
                sprintf(
                    'The pool and the connection limit disagree. PHP is configured for %d concurrent requests and the database will accept %d (%d, less %d reserved). At full load the last %d requests get "Too many connections", which surfaces as a 500 rather than a slow page.',
                    $resources->phpWorkers,
                    $resources->usableDbConnections(),
                    $resources->dbMaxConnections,
                    $resources->dbReservedConnections,
                    max(0, $resources->phpWorkers - $resources->usableDbConnections()),
                ),
                'Raise max_connections to comfortably exceed the worker count, and account for the RAM: each connection reserves per-thread buffers, so a large jump costs real memory on the database host.',
                'Or put a connection pooler in front (ProxySQL for MySQL, PgBouncer for Postgres) so many short-lived PHP requests share a small number of long-lived database connections.',
                'Either way, check what the actual query parallelism is afterwards. Connections are a permission to queue, not a promise of throughput — a pooler that lets 400 requests in will not make the database run 400 queries at once.',
            ],
        ];
    }

    /**
     * What the worker ceiling multiplies by when the proxy hit rate improves from one level to
     * another: the share of traffic still reaching PHP shrinks, and the ceiling is inversely
     * proportional to it.
     */
    private static function hitRateMultiplier(float $from, float $to): float
    {
        $remaining = max(1e-6, 1.0 - $to);

        return (1.0 - $from) / $remaining;
    }

    private static function rps(float $value): string
    {
        if (! is_finite($value)) {
            return 'unlimited';
        }

        return $value >= 100 ? number_format($value) : number_format($value, 1);
    }

    private static function ms(float $value): string
    {
        return $value >= 1000
            ? number_format($value / 1000, 2).'s'
            : number_format($value, $value < 10 ? 1 : 0).'ms';
    }

    private static function seconds(float $value): string
    {
        return number_format($value, $value < 10 ? 1 : 0).'s';
    }

    private static function mb(float $value): string
    {
        return $value >= 1024
            ? number_format($value / 1024, 1).' GB'
            : number_format($value, 0).' MB';
    }

    private static function cores(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }
}
