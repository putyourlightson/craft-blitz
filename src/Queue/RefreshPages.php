<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Queue;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Deploy\DummyDeployer;
use PutYourLightsOn\Blitz\Events\PagesRefreshed;
use PutYourLightsOn\Blitz\Events\PagesRefreshing;
use PutYourLightsOn\Blitz\Http\CacheRequest;
use PutYourLightsOn\Blitz\Purge\DummyPurger;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\CacheStorage;
use PutYourLightsOn\Blitz\Storage\Includes;
use PutYourLightsOn\Blitz\Storage\PageCache;

readonly class RefreshPages
{
    public function __construct(
        private CacheStorage $storage,
        private DriverQueue $queue,
        private Settings $settings,
        private CacheRequest $cacheRequest,
        private Includes $includes,
        private SiteUris $uris,
        private PageCache $cache,
    ) {
    }

    /** @param list<SiteUri> $siteUris */
    public function generate(array $siteUris): void
    {
        if (!$this->settings->cachingEnabled) {
            return;
        }
        $siteUris = array_values(array_filter($siteUris, fn(SiteUri $uri) => $this->cacheRequest->isCacheable($uri)
            && $this->settings->shouldGeneratePageBasedOnQueryString(
                $uri->uri,
                str_starts_with($uri->uri, Includes::CACHED_PREFIX),
            )));
        if ($this->queue->add('cacheGenerator', 'generateUrisWithProgress', $siteUris)) {
            GeneratePages::dispatch($this->settings)->afterCommit();
        }
    }

    /** @param list<SiteUri> $siteUris */
    public function deploy(array $siteUris, bool $delete = false): void
    {
        if ($this->settings->deployerType !== DummyDeployer::class) {
            $method = $delete ? 'deleteUrisWithProgress' : 'deployUrisWithProgress';
            if ($this->queue->add('deployer', $method, $siteUris)) {
                DeployPages::dispatch($this->settings, $delete)->afterCommit();
            }
        }
    }

    /** @param list<SiteUri>|null $siteUris */
    public function purge(?array $siteUris = null): void
    {
        if ($this->settings->cachePurgerType !== DummyPurger::class
            && ($siteUris === null || $this->queue->add('cachePurger', 'purgeUrisWithProgress', $siteUris))
        ) {
            PurgePages::dispatch($this->settings, all: $siteUris === null)->afterCommit();
        }
    }

    /** @param list<string> $tags */
    public function tags(array $tags): void
    {
        DB::table('blitz_caches')
            ->whereExists(DB::table('blitz_cachetags')
                ->whereColumn('blitz_cachetags.cacheId', 'blitz_caches.id')
                ->whereIn('tag', $tags))
            ->chunkById(100, function($rows) {
                $this->refresh($rows->map(fn(object $row) => new SiteUri([
                    'siteId' => $row->siteId,
                    'uri' => $row->uri,
                ]))->all());
            });
    }

    public function refreshAll(): void
    {
        $this->refresh($this->uris->all(), all: true);
    }

    /** @param list<SiteUri> $siteUris @param list<SiteUri> $retiredUris */
    public function refresh(
        array $siteUris,
        bool $forceClear = false,
        bool $forceGenerate = false,
        array $retiredUris = [],
        bool $all = false,
    ): void {
        if ($siteUris === [] && $retiredUris === [] && !$all) {
            return;
        }

        event($event = new PagesRefreshing($siteUris, $retiredUris, $all));
        if (!$event->isValid) {
            return;
        }

        $clear = $this->settings->shouldClearOnRefresh($forceClear);
        // A listener can scope a full refresh. Only clear storage if it approved the original list.
        $clearAll = $all && $clear && $this->uriHashes($event->siteUris) === $this->uriHashes($siteUris);
        $siteUris = $event->siteUris;
        $retiredUris = $event->retiredUris;
        $retiredKeys = array_fill_keys(array_map($this->uriHash(...), $retiredUris), true);
        $purge = [...$siteUris, ...$retiredUris];
        if ($this->settings->ssiEnabled && $this->settings->cachePurgerType !== DummyPurger::class) {
            array_push($purge, ...$this->includes->parentsOf($siteUris));
        }
        [$refreshable, $retired] = collect($siteUris)
            ->reject(fn(SiteUri $siteUri) => isset($retiredKeys[$this->uriHash($siteUri)]))
            ->partition(fn(SiteUri $siteUri) => $this->cacheRequest->isCacheable($siteUri));
        $refreshable = $refreshable->values()->all();
        $retired = [...$retired->values()->all(), ...$retiredUris];
        if ($clearAll) {
            $this->storage->deleteAll();
            $this->cache->flush(afterFullClear: true);
        } elseif ($retired !== []) {
            $this->storage->deleteUris($retired);
            $this->updateCacheRecords($retired)->delete();
        }

        if ($clear && !$clearAll) {
            $this->storage->deleteUris($refreshable);
        } elseif ($this->settings->shouldExpireOnRefresh($forceClear, $forceGenerate)) {
            $this->updateCacheRecords($refreshable)->update(['expiryDate' => now()]);
        }

        if ($this->settings->shouldGenerateOnRefresh($forceGenerate)) {
            $this->generate($refreshable);
            $this->deploy($refreshable);
            $this->deploy($retired, delete: true);
        }

        $this->purge($clearAll ? null : $purge);
        event(new PagesRefreshed($refreshable, $retired));
    }

    private function updateCacheRecords(array $siteUris): Builder
    {
        $hashes = array_map($this->uriHash(...), $siteUris);

        return DB::table('blitz_caches')->whereIn('uriHash', $hashes);
    }

    /** @param list<SiteUri> $siteUris @return list<string> */
    private function uriHashes(array $siteUris): array
    {
        $hashes = array_map($this->uriHash(...), $siteUris);
        sort($hashes);

        return $hashes;
    }

    private function uriHash(SiteUri $siteUri): string
    {
        return md5((int)$siteUri->siteId . ':' . $siteUri->uri);
    }
}
