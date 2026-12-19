<?php

namespace justinholtweb\heat\probes;

use Craft;
use craft\db\Query;
use craft\db\Table;
use Throwable;

/**
 * The Craft-side configuration that decides what a request costs before a single template runs.
 *
 * Two of these findings routinely move a site's capacity by more than the hardware does.
 *
 * `devMode` is the obvious one, and it is left on in production more often than anybody admits. It
 * turns on the debug toolbar, disables template caching in places, logs every query and recompiles
 * Twig on every request — a site can be several times slower for a reason that takes one line to
 * fix, and no amount of capacity planning is worth doing until it is off.
 *
 * `runQueueAutomatically` is the subtle one. With it on — the default — Craft does not run the
 * queue in the background at all: it fires an HTTP request back at the site, which takes a worker
 * out of the same pool the visitors are queueing for. A resave of fifty thousand entries then
 * competes directly with traffic, and the site becomes unreachable on a box whose CPU graph looks
 * bored. It is why Heat models queue work as traffic rather than as something happening elsewhere.
 */
final class CraftProbe
{
    /** Plugins that answer requests before PHP has to render anything. */
    private const STATIC_CACHE_PLUGINS = ['blitz', 'upper', 'cache-flag', 'static-cache'];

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

        $general = Craft::$app->getConfig()->getGeneral();

        $cacheClass = $this->componentClass('cache');
        $sessionClass = $this->componentClass('session');
        $queueClass = $this->componentClass('queue');

        return $this->data = [
            'craftVersion' => Craft::$app->getVersion(),
            'edition' => Craft::$app->edition->name,
            'devMode' => (bool)$general->devMode,
            'templateCaching' => (bool)$general->enableTemplateCaching,
            'allowAdminChanges' => (bool)$general->allowAdminChanges,
            'runQueueAutomatically' => (bool)$general->runQueueAutomatically,
            'generateTransformsBeforePageLoad' => $general->generateTransformsBeforePageLoad,
            'maxRevisions' => $general->maxRevisions,
            'cacheClass' => $cacheClass,
            'cacheIsShared' => $this->isSharedCache($cacheClass),
            'sessionClass' => $sessionClass,
            'queueClass' => $queueClass,
            'staticCachePlugin' => $this->staticCachePlugin(),
            'siteCount' => count(Craft::$app->getSites()->getAllSites()),
            'entryCount' => $this->entryCount(),
            'userCount' => $this->userCount(),
            'pluginCount' => count(Craft::$app->getPlugins()->getAllPlugins()),
        ];
    }

    /**
     * The findings worth reading, as plain sentences.
     *
     * Each carries the `key` of the setting it is about, so a consumer listing the settings can say
     * which of them raised a concern without matching on prose.
     *
     * @return list<array{key: string, level: string, message: string}>
     */
    public function findings(): array
    {
        $data = $this->probe();
        $findings = [];

        if ($data['devMode'] === true) {
            $findings[] = [
                'key' => 'devMode',
                'level' => 'critical',
                'message' => 'devMode is on. Every measurement taken here describes a site that is logging every query, recompiling templates and rendering a debug toolbar — several times slower than the same site in production, and not worth planning capacity against. Turn it off, then measure.',
            ];
        }

        if ($data['templateCaching'] === false) {
            $findings[] = [
                'key' => 'templateCaching',
                'level' => 'warning',
                'message' => 'enableTemplateCaching is off, so every `{% cache %}` tag in the site is doing nothing. Any capacity those tags were buying you has already been given back.',
            ];
        }

        if ($data['runQueueAutomatically'] === true) {
            $findings[] = [
                'key' => 'runQueueAutomatically',
                'level' => 'warning',
                'message' => 'The queue runs over HTTP (runQueueAutomatically is on), so every job takes a PHP worker from the same pool as your visitors. Under load this is a queue and a traffic spike competing for one resource. A real queue runner — a daemon, systemd or supervisor — takes the work off the web tier entirely.',
            ];
        }

        if ($data['cacheIsShared'] === false) {
            $findings[] = [
                'key' => 'cacheIsShared',
                'level' => 'notice',
                'message' => sprintf(
                    'Craft is caching to %s, which is per-machine. It works, and it stops working the moment there is a second web server — each one then keeps its own copy, and the horizontal scaling that was going to solve the capacity problem quietly introduces a consistency one. Redis or Memcached first, then scale.',
                    $data['cacheClass'],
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

        if ($data['generateTransformsBeforePageLoad'] === false) {
            $findings[] = [
                'key' => 'generateTransformsBeforePageLoad',
                'level' => 'notice',
                'message' => 'Image transforms are generated on demand, so the first visitor to an untransformed image pays for it while holding a worker. On a launch — exactly when the cache is cold and the traffic is highest — that cost lands on every image at once.',
            ];
        }

        return $findings;
    }

    private function componentClass(string $id): string
    {
        try {
            return get_class(Craft::$app->get($id));
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /**
     * Whether the cache is visible to every web server, or only to the one that wrote it.
     */
    private function isSharedCache(string $class): bool
    {
        return (bool)preg_match('/Redis|Memcach|Dummy|DbCache/i', $class);
    }

    private function staticCachePlugin(): ?string
    {
        $plugins = Craft::$app->getPlugins();

        foreach (self::STATIC_CACHE_PLUGINS as $handle) {
            if ($plugins->isPluginEnabled($handle)) {
                return $handle;
            }
        }

        return null;
    }

    private function entryCount(): ?int
    {
        try {
            return (int)(new Query())->from(Table::ENTRIES)->count();
        } catch (Throwable) {
            return null;
        }
    }

    private function userCount(): ?int
    {
        try {
            return (int)(new Query())->from(Table::USERS)->count();
        } catch (Throwable) {
            return null;
        }
    }
}
