<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Storage;

use Illuminate\Support\Facades\DB;
use PutYourLightsOn\Blitz\Data\SiteUri;

class Includes
{
    public const string CACHED_PREFIX = '_cached_include_';
    public const string DYNAMIC_PREFIX = '_dynamic_include_';
    public const string TAG_PREFIX = 'blitz:include:';

    public function remember(int $siteId, string $template, array $params): string
    {
        $params = json_encode($params, JSON_THROW_ON_ERROR);
        $index = (string)hexdec(substr(hash('sha256', $siteId . ':' . $template . ':' . $params), 0, 15));
        DB::table('blitz_includes')->insertOrIgnore(compact('index', 'siteId', 'template', 'params'));

        return $index;
    }

    public function find(string $index, int $siteId): ?object
    {
        return DB::table('blitz_includes')->where(['index' => $index, 'siteId' => $siteId])->first();
    }

    /** @param list<SiteUri> $siteUris @return list<SiteUri> */
    public function parentsOf(array $siteUris): array
    {
        $tags = [];
        foreach ($siteUris as $siteUri) {
            $path = explode('?', $siteUri->uri, 2)[0];
            if (str_starts_with($path, self::CACHED_PREFIX)) {
                $tags[$siteUri->siteId][] = self::TAG_PREFIX . substr($path, strlen(self::CACHED_PREFIX));
            }
        }

        $parents = [];
        foreach ($tags as $id => $siteTags) {
            foreach (array_chunk(array_unique($siteTags), 500) as $batch) {
                $rows = DB::table('blitz_caches')->where('siteId', $id)
                    ->whereExists(DB::table('blitz_cachetags')
                        ->whereColumn('cacheId', 'blitz_caches.id')->whereIn('tag', $batch))
                    ->get(['siteId', 'uri']);
                foreach ($rows as $row) {
                    $parents[] = new SiteUri($row);
                }
            }
        }

        return $parents;
    }
}
