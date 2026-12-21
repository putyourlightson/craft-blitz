<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\AssetFileChange;
use CraftCms\Cms\Asset\Events\AssetFileChanged;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\Event;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Events\PagesRefreshed;
use PutYourLightsOn\Blitz\Events\PagesRefreshing;
use PutYourLightsOn\Blitz\Purge\CloudflarePurger;
use PutYourLightsOn\Blitz\Queue\DriverQueue;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\PageCache;

require_once __DIR__ . '/CraftTestCase.php';

class RefreshPagesTest extends CraftTestCase
{
    public function testFullClearRefreshClearsStoredPagesAfterTheirRecordsWereFlushed(): void
    {
        $cache = app(PageCache::class);
        $uri = $this->uri('untracked-refresh-page');
        $cache->save($uri, 'Page', [], null, null);
        $cache->flush([$uri]);
        self::assertSame('Page', $cache->get($uri, false));

        app(RefreshPages::class)->refreshAll();

        self::assertNull($cache->get($uri, false));
    }

    public function testListenerCanVetoOrScopeAFullRefreshBeforeStorageIsCleared(): void
    {
        $cache = app(PageCache::class);
        $first = $this->uri('full-refresh-first');
        $second = $this->uri('full-refresh-second');
        $cache->save($first, 'First', [], null, null);
        $cache->save($second, 'Second', [], null, null);
        $veto = true;
        Event::listen(PagesRefreshing::class, function(PagesRefreshing $event) use ($first, &$veto): void {
            self::assertTrue($event->all);
            if ($veto) {
                $event->isValid = false;
            } else {
                $event->siteUris = [$first];
            }
        });

        $completed = [];
        Event::listen(PagesRefreshed::class, function(PagesRefreshed $event) use (&$completed): void {
            $completed = $event->siteUris;
        });
        $refresh = app(RefreshPages::class);
        $refresh->refreshAll();
        self::assertSame([], $completed);
        self::assertSame('First', $cache->get($first, false));

        $veto = false;
        $refresh->refreshAll();
        self::assertSame([$first], $completed);
        self::assertNull($cache->get($first, false));
        self::assertSame('Second', $cache->get($second, false));
    }

    public static function assetPurgeModes(): array
    {
        return ['enabled' => [true], 'disabled' => [false]];
    }

    #[DataProvider('assetPurgeModes')]
    public function testAssetFileChangesQueueOldAndNewUrlsWhenEnabled(bool $enabled): void
    {
        $settings = app(Settings::class);
        $settings->refreshCacheEnabled = true;
        $settings->cachePurgerType = CloudflarePurger::class;
        $settings->purgeAssetImagesWhenChanged = $enabled;
        $old = $this->uri('assets/previous.jpg');
        $new = $this->uri('assets/replacement.jpg');
        $asset = Mockery::mock(Asset::class)->makePartial();
        $asset->shouldReceive('getUrl')->andReturn($new->getUrl());
        $volume = Mockery::mock(Volume::class)->makePartial();
        $volume->shouldReceive('sourceHasUrls')->andReturnFalse();

        event(new AssetFileChanged($asset, AssetFileChange::Moved, $volume, $old->uri, $old->getUrl()));

        $uris = [];
        $queue = app(DriverQueue::class);
        $queue->process('cachePurger', 'purgeUrisWithProgress', function(array $queued) use (&$uris): void {
            $uris = array_column($queued, 'uri');
        });
        self::assertEqualsCanonicalizing($enabled ? [$old->uri, $new->uri] : [], $uris);
    }

    private function uri(string $path): SiteUri
    {
        return new SiteUri(['siteId' => app(Sites::class)->getPrimarySite()->id, 'uri' => $path]);
    }
}
