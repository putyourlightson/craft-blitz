<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Events\PagesFlushed;
use PutYourLightsOn\Blitz\Events\PagesFlushing;
use PutYourLightsOn\Blitz\Mcp\Capabilities\CacheTools;
use PutYourLightsOn\Blitz\Queue\DriverQueue;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Storage\Includes;
use PutYourLightsOn\Blitz\Storage\PageCache;

require_once __DIR__ . '/CraftTestCase.php';

class FlushCacheTest extends CraftTestCase
{
    public static function scopes(): array
    {
        return [
            'console URLs' => [true, false, true],
            'console tags' => [true, true, true],
            'console unmatched URLs' => [true, false, false],
            'console unmatched tags' => [true, true, false],
            'MCP URLs' => [false, false, true],
            'MCP tags' => [false, true, true],
            'MCP unmatched URLs' => [false, false, false],
            'MCP unmatched tags' => [false, true, false],
        ];
    }

    #[DataProvider('scopes')]
    public function testScopedFlushPreservesPageBodies(bool $console, bool $tagged, bool $matched): void
    {
        $site = app(Sites::class)->getPrimarySite();
        $prefix = 'flush-' . bin2hex(random_bytes(5));
        $cache = app(PageCache::class);
        $pages = [
            new SiteUri(['siteId' => $site->id, 'uri' => "$prefix/selected/one"]),
            new SiteUri(['siteId' => $site->id, 'uri' => "$prefix/selected/two"]),
            new SiteUri(['siteId' => $site->id, 'uri' => "$prefix/retained"]),
        ];
        foreach ($pages as $i => $page) {
            $cache->save($page, 'Cached body', [$i < 2 ? $prefix : "$prefix-retained"], null, null);
        }

        $scope = $matched ? 'selected' : 'missing';
        $urls = [rtrim($site->getBaseUrl(), '/') . "/$prefix/$scope/*"];
        $tags = [$matched ? $prefix : "$prefix-missing"];
        if ($console) {
            self::assertSame(0, Artisan::call('blitz:cache', [
                'operation' => 'flush',
                ...($tagged ? ['--tag' => $tags] : ['--url' => $urls]),
            ]));
        } else {
            $tools = app(CacheTools::class);
            self::assertTrue(($tagged ? $tools->flushTagged($tags) : $tools->flushUrls($urls))['success']);
        }

        foreach ($pages as $i => $page) {
            self::assertSame('Cached body', $cache->get($page, false));
            self::assertSame(!$matched || $i === 2, DB::table('blitz_caches')->where('uri', $page->uri)->exists());
        }
    }

    public function testInvalidScopeCannotFallBackToFlushingEverything(): void
    {
        $id = app(Sites::class)->getPrimarySite()->id;
        $uri = new SiteUri(['siteId' => $id, 'uri' => 'invalid-scope']);
        app(PageCache::class)->save($uri, 'Cached body', [], null, null);

        foreach ([['--site' => '-1'], ['--url' => ['']], ['--tag' => [' ']], ['--site' => (string)$id, '--tag' => ['test']]] as $options) {
            self::assertSame(1, Artisan::call('blitz:cache', ['operation' => 'flush', ...$options]));
            self::assertTrue(DB::table('blitz_caches')->where('uri', $uri->uri)->exists());
        }
    }

    public function testFullFlushResetsEmptyCacheTablesAndPreservesIncludesAndQueueWork(): void
    {
        $cache = app(PageCache::class);
        $cache->flush(afterFullClear: true);
        $siteId = app(Sites::class)->getPrimarySite()->id;
        $uri = new SiteUri(['siteId' => $siteId, 'uri' => 'flush-sequence']);
        $cache->save($uri, 'Page', [], null, null);
        $this->addQueryAndInclude($siteId);
        [$queryId, $includeId] = $this->addQueryAndInclude($siteId);
        self::assertGreaterThan(1, $queryId);
        self::assertGreaterThan(1, $includeId);
        DB::table('blitz_caches')->insert(array_map(fn(int $index) => [
            'siteId' => $siteId,
            'uri' => 'flush-batch-' . $index,
            'uriHash' => md5($siteId . ':flush-batch-' . $index),
        ], range(1, 1000)));
        DB::table('blitz_elementqueries')->insert(array_map(fn(int $index) => [
            'index' => -$index,
            'type' => 'flush-query-fixture',
        ], range(1, 1000)));

        $queue = app(DriverQueue::class);
        $queue->add('flush-test', 'process', [$uri]);
        $work = DB::table('blitz_driverqueue')->where('driverId', 'flush-test')->first();
        self::assertNotNull($work);
        try {
            self::assertSame(0, Artisan::call('blitz:cache', ['operation' => 'flush']));
            self::assertSame('Page', $cache->get($uri, false));
            self::assertFalse(DB::table('blitz_caches')->exists());
            self::assertFalse(DB::table('blitz_elementqueries')->exists());
            self::assertTrue(DB::table('blitz_includes')->where('id', $includeId)->exists());
            self::assertTrue(DB::table('blitz_driverqueue')->where('id', $work->id)->exists());
            self::assertTrue(DB::table('blitz_queuesiteuris')->where('id', $work->siteUriId)->exists());

            $cache->save($uri, 'Page', [], null, null);
            self::assertSame(1, (int)DB::table('blitz_caches')->where('uri', $uri->uri)->value('id'));
            [$query, $include] = $this->addQueryAndInclude($siteId);
            self::assertSame(1, $query);
            self::assertGreaterThan($includeId, $include);
        } finally {
            $queue->clear('flush-test');
            $cache->flush(afterFullClear: true);
        }
    }

    public function testFullRefreshClearsIncludesAndResetsTheirCounter(): void
    {
        $cache = app(PageCache::class);
        $cache->flush(afterFullClear: true);
        $siteId = app(Sites::class)->getPrimarySite()->id;
        $this->addQueryAndInclude($siteId);
        self::assertGreaterThan(1, $this->addQueryAndInclude($siteId)[1]);

        app(RefreshPages::class)->refreshAll();

        self::assertFalse(DB::table('blitz_includes')->exists());
        self::assertSame(1, $this->addQueryAndInclude($siteId)[1]);
        $cache->flush(afterFullClear: true);
    }

    public function testFlushListenersCanScopeAndVetoTheOperation(): void
    {
        $cache = app(PageCache::class);
        $siteId = app(Sites::class)->getPrimarySite()->id;
        $first = new SiteUri(['siteId' => $siteId, 'uri' => 'flush-listener-first']);
        $second = new SiteUri(['siteId' => $siteId, 'uri' => 'flush-listener-second']);
        foreach ([$first, $second] as $uri) {
            $cache->save($uri, 'Page', [], null, null);
        }
        $complete = [];
        app('events')->listen(PagesFlushing::class, function(PagesFlushing $event) use ($first): void {
            if ($event->all) {
                $event->isValid = false;
            } else {
                $event->siteUris = [$first];
            }
        });
        app('events')->listen(PagesFlushed::class, function(PagesFlushed $event) use (&$complete): void {
            $complete[] = $event->siteUris;
        });

        $cache->flush();
        $cache->flush([$first, $second]);

        self::assertSame([[$first]], $complete);
        self::assertFalse(DB::table('blitz_caches')->where('uri', $first->uri)->exists());
        self::assertTrue(DB::table('blitz_caches')->where('uri', $second->uri)->exists());
    }

    /** @return array{int, int} */
    private function addQueryAndInclude(int $siteId): array
    {
        $index = bin2hex(random_bytes(5));
        $query = DB::table('blitz_elementqueries')->insertGetId([
            'index' => hexdec($index),
            'type' => 'flush-query-fixture',
        ]);
        $include = app(Includes::class)->remember($siteId, 'flush-include-fixture', ['index' => $index]);
        return [(int)$query, (int)DB::table('blitz_includes')->where('index', $include)->value('id')];
    }
}
