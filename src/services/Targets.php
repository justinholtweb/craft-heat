<?php

namespace justinholtweb\heat\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\helpers\UrlHelper;

/**
 * Choosing which pages to measure.
 *
 * Two rules, and the first one is a hard boundary rather than a preference.
 *
 * **Heat only ever requests its own site.** Every target is built from Craft's own site URL and
 * checked against it before it is used. A plugin that will fetch a URL an operator types is a plugin
 * that can be pointed at somebody else's server from inside a control panel, and no amount of
 * usefulness makes that a reasonable thing to ship.
 *
 * **Spread the sample across sections.** The homepage is almost never representative — it is usually
 * the most cached and the most hand-optimised page on the site. Taking a couple of entries from each
 * section instead catches the listing that forgot to eager-load, which is the page that actually
 * decides how the site behaves at four hundred visitors.
 */
class Targets extends Component
{
    /** How many entries to sample from any one section, so a large section cannot dominate. */
    public const PER_SECTION = 2;

    /**
     * Absolute URLs to measure, from this site only.
     *
     * @return list<string>
     */
    public function pages(int $limit = 8): array
    {
        $urls = [];

        $home = $this->baseUrl();

        if ($home !== null) {
            $urls[] = $home;
        }

        foreach ($this->sectionHandles() as $handle) {
            $entries = Entry::find()
                ->section($handle)
                ->uri(':notempty:')
                ->status(Entry::STATUS_LIVE)
                ->limit(self::PER_SECTION)
                ->all();

            foreach ($entries as $entry) {
                $url = $entry->getUrl();

                if ($url !== null && $this->isOwnUrl($url)) {
                    $urls[] = $url;
                }
            }
        }

        $urls = array_values(array_unique($urls));

        return array_slice($urls, 0, max(1, $limit));
    }

    /**
     * The same pages with a parameter that no cache will have seen.
     *
     * A proxy cache, a CDN and Blitz all key on the full URL, so an unseen query string is a
     * guaranteed miss — which is the only way to measure what a page costs to *render* rather than
     * what it costs to hand back. Sites that strip unknown query parameters at the edge are the
     * exception, and the run reports a scenario that came back proxy-served rather than pretending
     * it measured anything.
     *
     * @param list<string> $urls
     * @return list<string>
     */
    public function cacheBusted(array $urls, string $nonce): array
    {
        return array_map(
            static fn(string $url): string => UrlHelper::urlWithParams($url, ['heat-probe' => $nonce]),
            $urls,
        );
    }

    /** The primary site's base URL, or null if it has none. */
    public function baseUrl(): ?string
    {
        $url = Craft::$app->getSites()->getPrimarySite()->getBaseUrl();

        return $url !== null ? rtrim($url, '/') . '/' : null;
    }

    /**
     * Whether a URL belongs to one of this installation's own sites.
     *
     * Compared on scheme and host rather than on a prefix match: a prefix test would accept
     * `https://example.com.attacker.test/` for a site at `https://example.com`.
     */
    public function isOwnUrl(string $url): bool
    {
        $target = parse_url($url);

        if (!is_array($target) || !isset($target['host'])) {
            return false;
        }

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $base = $site->getBaseUrl();

            if ($base === null) {
                continue;
            }

            $own = parse_url($base);

            if (!is_array($own) || !isset($own['host'])) {
                continue;
            }

            $sameHost = strcasecmp($own['host'], $target['host']) === 0;
            $samePort = ($own['port'] ?? null) === ($target['port'] ?? null);

            if ($sameHost && $samePort) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function sectionHandles(): array
    {
        $handles = [];

        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            // Singles are usually the homepage and a couple of one-off pages; they are already
            // covered and they are not where the expensive templates live.
            if ($section->type === 'single') {
                continue;
            }

            $handles[] = $section->handle;
        }

        return $handles;
    }
}
