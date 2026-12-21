<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Storage\PageCache;

require_once __DIR__ . '/CraftTestCase.php';

class UriCollationTest extends CraftTestCase
{
    public static function variants(): array
    {
        return [
            'accents' => ['uri-test', 'uri-tëst'],
            'case' => ['uri-test', 'uri-Test'],
            'query string case' => ['uri-test?value=a', 'uri-test?value=A'],
            'long suffix' => [str_repeat('segment/', 100) . 'b', str_repeat('segment/', 100) . 'B'],
        ];
    }

    #[DataProvider('variants')]
    public function testDistinctUrisRetainTheirOwnContentAndShareInvalidation(string $first, string $second): void
    {
        $id = app(Sites::class)->getPrimarySite()->id;
        $cache = app(PageCache::class);
        $tag = 'blitz-fixture-' . bin2hex(random_bytes(6));
        $one = new SiteUri(['siteId' => $id, 'uri' => $first]);
        $two = new SiteUri(['siteId' => $id, 'uri' => $second]);

        $cache->save($one, 'first', [$tag], null, null);
        $cache->save($two, 'second', [$tag], null, null);
        $cache->save($one, 'updated first', [$tag], null, null);

        self::assertSame('updated first', $cache->get($one, false));
        self::assertSame('second', $cache->get($two, false));
        self::assertSame(2, DB::table('blitz_cachetags')->where('tag', $tag)->count());

        app(RefreshPages::class)->tags([$tag]);

        self::assertNull($cache->get($one, false));
        self::assertNull($cache->get($two, false));
    }
}
