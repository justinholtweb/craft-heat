<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Probes;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Support\Facades\Plugins;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The Craft-side configuration that decides what a request costs before a single template runs —
 * read, in Craft 6, from the Laravel application Craft now is.
 *
 * Two of these findings routinely move a site's capacity by more than the hardware does.
 *
 * Debug mode is the obvious one, and it is left on in production more often than anybody admits.
 * Craft 6 deprecates `devMode` in favour of Laravel's `app.debug` (`APP_DEBUG`); either being on
 * counts, because either turns on the debug bar, query logging and template recompilation — a site
 * can be several times slower for a reason that takes one line to fix.
 *
 * `runQueueAutomatically` is the subtle one. With it on — the default — the queue does not run in
 * the background at all: Craft has the browser call back to the site to work through it, which takes
 * a worker out of the same pool the visitors are queueing for. Laravel adds a worse case: a `sync`
 * queue connection runs every job inside the request that dispatched it. Either way a resave of fifty
 * thousand entries competes directly with traffic, and it is why Heat models queue work as traffic
 * rather than as something happening elsewhere.
 */
final class CraftProbe
{
    /** Plugins that answer requests before PHP has to render anything. */
    private const array STATIC_CACHE_PLUGINS = ['blitz', 'upper', 'cache-flag', 'static-cache'];

    /**
     * Cache drivers every web server sees the same copy of. `array` and `null` keep nothing between
     * requests, so there is nothing to diverge.
     */
    private const array SHARED_CACHE_DRIVERS = ['redis', 'memcached', 'database', 'dynamodb', 'array', 'null'];

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    /**
     * @return array<string, mixed>
     */
    public function probe(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        $general = Cms::config();
        $cacheStore = (string) config('cache.default', 'unknown');
        $cacheDriver = (string) config('cache.stores.'.$cacheStore.'.driver', 'unknown');
        $queueConnection = (string) config('queue.default', 'sync');

        return $this->data = [
            'craftVersion' => Cms::version(),
            'edition' => $this->edition(),
            'environment' => (string) app()->environment(),
            'appDebug' => (bool) config('app.debug'),
            'devMode' => (bool) $general->devMode,
            'templateCaching' => (bool) $general->enableTemplateCaching,
            'allowAdminChanges' => (bool) $general->allowAdminChanges,
            'runQueueAutomatically' => (bool) $general->runQueueAutomatically,
            'maxRevisions' => $general->maxRevisions,
            'cacheStore' => $cacheStore,
            'cacheDriver' => $cacheDriver,
            'cacheIsShared' => in_array($cacheDriver, self::SHARED_CACHE_DRIVERS, true),
            'sessionDriver' => (string) config('session.driver', 'file'),
            'queueConnection' => $queueConnection,
            'queueDriver' => (string) config('queue.connections.'.$queueConnection.'.driver', $queueConnection),
            'configCached' => app()->configurationIsCached(),
            'routesCached' => app()->routesAreCached(),
            'staticCachePlugin' => $this->staticCachePlugin(),
            'siteCount' => $this->siteCount(),
            'entryCount' => $this->count(Table::ENTRIES),
            'userCount' => $this->count(Table::USERS),
            'pluginCount' => $this->pluginCount(),
        ];
    }

    /**
     * The findings worth reading, as plain sentences.
     *
     * @return list<array{level: string, message: string, key: string}>
     */
    public function findings(): array
    {
        $data = $this->probe();
        $findings = [];

        if ($data['appDebug'] === true || $data['devMode'] === true) {
            $findings[] = [
                'key' => $data['appDebug'] === true ? 'appDebug' : 'devMode',
                'level' => 'critical',
                'message' => sprintf(
                    '%s is on. Every measurement taken here describes a site that is logging every query, recompiling templates and rendering a debug bar — several times slower than the same site in production, and not worth planning capacity against. Turn it off, then measure.',
                    $data['appDebug'] === true ? 'Debug mode (APP_DEBUG)' : 'devMode',
                ),
            ];
        }

        if ($data['templateCaching'] === false) {
            $findings[] = [
                'key' => 'templateCaching',
                'level' => 'warning',
                'message' => 'enableTemplateCaching is off, so every `{% cache %}` tag in the site is doing nothing. Any capacity those tags were buying you has already been given back.',
            ];
        }

        if ($data['queueDriver'] === 'sync') {
            $findings[] = [
                'key' => 'queueDriver',
                'level' => 'warning',
                'message' => 'The queue connection is `sync`, so every job runs inside the request that dispatched it — an editor’s save waits for its own search-index and cache work, holding a PHP worker the whole time. A database or Redis queue with a worker running (`php artisan queue:work`) takes that work off the web tier.',
            ];
        } elseif ($data['runQueueAutomatically'] === true) {
            $findings[] = [
                'key' => 'runQueueAutomatically',
                'level' => 'warning',
                'message' => 'The queue runs over HTTP (runQueueAutomatically is on), so every job takes a PHP worker from the same pool as your visitors. Under load this is a queue and a traffic spike competing for one resource. A real queue worker — `php artisan queue:work` under systemd or Supervisor — takes the work off the web tier entirely.',
            ];
        }

        if ($data['cacheIsShared'] === false) {
            $findings[] = [
                'key' => 'cacheDriver',
                'level' => 'notice',
                'message' => sprintf(
                    'Craft is caching with the `%s` driver, which is per-machine. It works, and it stops working the moment there is a second web server — each one then keeps its own copy, and the horizontal scaling that was going to solve the capacity problem quietly introduces a consistency one. Redis or Memcached first, then scale.',
                    $data['cacheDriver'],
                ),
            ];
        }

        if ($data['staticCachePlugin'] === null) {
            $findings[] = [
                'key' => 'staticCachePlugin',
                'level' => 'notice',
                'message' => 'Nothing is serving pages ahead of PHP. A static or reverse-proxy cache is the only change that multiplies capacity rather than adding to it, because a cached hit costs no worker, no connection and no query.',
            ];
        }

        return $findings;
    }

    private function edition(): string
    {
        try {
            return Edition::get()->name;
        } catch (Throwable) {
            return 'unknown';
        }
    }

    private function staticCachePlugin(): ?string
    {
        try {
            foreach (self::STATIC_CACHE_PLUGINS as $handle) {
                if (Plugins::isPluginEnabled($handle)) {
                    return $handle;
                }
            }
        } catch (Throwable) {
            // Mid-install: nothing to report.
        }

        return null;
    }

    private function siteCount(): ?int
    {
        try {
            return Sites::getAllSites()->count();
        } catch (Throwable) {
            return null;
        }
    }

    private function pluginCount(): ?int
    {
        try {
            return count(Plugins::getAllPlugins());
        } catch (Throwable) {
            return null;
        }
    }

    private function count(string $table): ?int
    {
        try {
            return DB::table($table)->count();
        } catch (Throwable) {
            return null;
        }
    }
}
