<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Http\PageContentType;
use PutYourLightsOn\Blitz\Queue\SiteUris;

require_once __DIR__ . '/CraftTestCase.php';

class SiteUriTest extends CraftTestCase
{
    public function testHomepageNormalizationAndContentTypes(): void
    {
        $homepage = new SiteUri(['siteId' => 1, 'uri' => Element::HOMEPAGE_URI]);
        self::assertSame('', $homepage->uri);
        self::assertSame('text/html; charset=UTF-8', PageContentType::forUri($homepage->uri));
        self::assertSame('application/json', PageContentType::forUri('page.json?copy=1'));
    }

    public function testUrlMatchingUsesCompleteBasePathSegments(): void
    {
        $sites = app(Sites::class);
        $primary = $sites->getPrimarySite();
        $base = rtrim($primary->getBaseUrl(), '/');
        $secondary = new Site([
            'name' => 'Blitz Site URI Tests',
            'handle' => 'siteUris' . bin2hex(random_bytes(4)),
            'groupId' => $primary->groupId,
            'language' => 'en-US',
            'baseUrl' => "$base/de",
        ]);
        self::assertTrue($sites->saveSite($secondary));

        $matches = app(SiteUris::class)->fromUrls([
            "$base/de",
            "$base/de/",
            "$base/de?foo=bar",
            "$base/de/page",
            "$base/deutsch/page",
        ]);
        self::assertSame([$secondary->id, $secondary->id, $secondary->id, $secondary->id, $primary->id], array_column($matches, 'siteId'));
        self::assertSame(['', '', '?foo=bar', 'page', 'deutsch/page'], array_column($matches, 'uri'));
    }
}
