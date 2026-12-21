<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Site\Sites;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Queue\SiteUris;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\PageCache;

require_once __DIR__ . '/CraftTestCase.php';

class ExpireCacheTest extends CraftTestCase
{
    public function testExpiresSelectedPagesWithoutDeletingTheirContent(): void
    {
        $siteId = app(Sites::class)->getPrimarySite()->id;
        $first = new SiteUri(['siteId' => $siteId, 'uri' => 'expiry-one']);
        $second = new SiteUri(['siteId' => $siteId, 'uri' => 'expiry-two']);
        $pageCache = app(PageCache::class);
        $pageCache->save($first, 'first', [], null, null);
        $pageCache->save($second, 'second', [], null, null);
        $settings = app(Settings::class);
        $settings->cachingEnabled = true;
        $settings->refreshMode = Settings::REFRESH_MODE_EXPIRE;
        $refresh = app(RefreshPages::class);

        $refresh->refresh([$first]);
        self::assertTrue($pageCache->isExpired($first));
        self::assertFalse($pageCache->isExpired($second));
        self::assertSame('first', $pageCache->get($first, false));

        $refresh->refresh(app(SiteUris::class)->all($siteId));
        self::assertTrue($pageCache->isExpired($second));
        self::assertSame('second', $pageCache->get($second, false));
    }
}
