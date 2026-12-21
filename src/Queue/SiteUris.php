<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Queue;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\DB;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Settings;

readonly class SiteUris
{
    public function __construct(private Sites $sites, private Settings $settings)
    {
    }

    /** @return list<SiteUri> */
    public function all(?int $siteId = null): array
    {
        $known = DB::table('blitz_caches')->select(['siteId', 'uri']);
        $elements = DB::table(Table::ELEMENTS_SITES . ' as es')
            ->join(Table::ELEMENTS . ' as e', 'e.id', '=', 'es.elementId')
            ->whereNull('e.draftId')
            ->whereNull('e.revisionId')
            ->whereNull('e.dateDeleted')
            ->whereNotNull('es.uri')
            ->where(['e.enabled' => true, 'e.archived' => false, 'es.enabled' => true])
            ->select(['es.siteId', 'es.uri']);

        if ($siteId !== null) {
            $known->where('siteId', $siteId);
            $elements->where('es.siteId', $siteId);
        }

        return [
            ...$known->union($elements)->get()->map(fn(object $row) => new SiteUri($row))->all(),
            ...$this->settings->getCustomSiteUris($siteId),
            ...$this->paginated($siteId),
        ];
    }

    /** @return list<SiteUri> */
    public function expired(): array
    {
        return DB::table('blitz_caches')->where('expiryDate', '<=', now())
            ->get(['siteId', 'uri'])->map(fn(object $row) => new SiteUri($row))->all();
    }

    /** @return list<SiteUri> */
    public function retired(SiteUri $previous): array
    {
        $uri = $previous->uri === '' ? Element::HOMEPAGE_URI : $previous->uri;
        if (DB::table(Table::ELEMENTS_SITES . ' as es')
            ->join(Table::ELEMENTS . ' as e', 'e.id', '=', 'es.elementId')
            ->where(['es.siteId' => $previous->siteId, 'es.uri' => $uri, 'es.enabled' => true, 'e.enabled' => true])
            ->whereNull(['e.dateDeleted', 'e.draftId', 'e.revisionId'])->exists()
        ) {
            return [];
        }

        $prefix = addcslashes($previous->uri, '\\%_') . '?%';

        $paths = DB::table('blitz_caches')->where('siteId', $previous->siteId)
            ->where(fn($query) => $query->where('uri', $previous->uri)->orWhereLike('uri', $prefix, caseSensitive: true))
            ->pluck('uri')->all();

        return array_map(
            fn(string $uri) => new SiteUri(['siteId' => $previous->siteId, 'uri' => $uri]),
            $paths,
        );
    }

    /** @param list<string> $tags @return list<SiteUri> */
    public function tagged(array $tags): array
    {
        return DB::table('blitz_caches as cache')
            ->whereExists(DB::table('blitz_cachetags as tags')
                ->whereColumn('tags.cacheId', 'cache.id')->whereIn('tags.tag', $tags))
            ->get(['cache.siteId', 'cache.uri'])->map(fn(object $row) => new SiteUri($row))->all();
    }

    /** @param list<string> $urls @return list<SiteUri> */
    public function fromUrls(array $urls): array
    {
        $sites = $this->sites->getAllSites()->filter(fn($site) => (bool)$site->getBaseUrl())
            ->sortByDesc(fn($site) => strlen($site->getBaseUrl()));
        $siteUris = [];
        foreach ($urls as $url) {
            $site = $sites->first(fn($site) => $this->matchesBaseUrl($url, $site->getBaseUrl()));
            if ($site !== null) {
                $base = rtrim($site->getBaseUrl(), '/');
                $uri = ltrim(substr($url, strlen($base)), '/');
                if (str_contains($url, '*')) {
                    $matches = DB::table('blitz_caches')->where('siteId', $site->id)
                        ->whereLike('uri', str_replace('*', '%', $uri), caseSensitive: true)
                        ->orderBy('uri')->pluck('uri');
                    foreach ($matches as $match) {
                        $siteUris[] = new SiteUri(['siteId' => $site->id, 'uri' => $match]);
                    }
                } else {
                    $siteUris[] = new SiteUri(['siteId' => $site->id, 'uri' => $uri]);
                }
            }
        }

        return $siteUris;
    }

    /** @return list<SiteUri> */
    private function paginated(?int $siteId): array
    {
        $rows = DB::table('blitz_caches')->where('paginate', '>', 1)
            ->when($siteId !== null, fn($query) => $query->where('siteId', $siteId))
            ->get(['siteId', 'uri', 'paginate']);
        $param = Cms::config()->routing->getPageTriggerParam();
        $uris = [];
        foreach ($rows as $row) {
            [$path, $query] = array_pad(explode('?', $row->uri, 2), 2, '');
            parse_str($query, $params);
            if (array_key_exists($param, $params)) {
                continue;
            }

            for ($page = 2; $page <= $row->paginate; $page++) {
                $uri = $path . '?' . http_build_query([$param => $page] + $params);
                $uris[] = new SiteUri(['siteId' => $row->siteId, 'uri' => $uri]);
            }
        }

        return $uris;
    }

    private function matchesBaseUrl(string $url, string $baseUrl): bool
    {
        $base = rtrim($baseUrl, '/');

        return strncasecmp($url, $base, strlen($base)) === 0
            && in_array($url[strlen($base)] ?? '', ['', '/', '?', '#'], true);
    }
}
