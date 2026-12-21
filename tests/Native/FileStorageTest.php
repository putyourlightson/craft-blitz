<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Site\Sites;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\FileStorage;

require_once __DIR__ . '/CraftTestCase.php';

class FileStorageTest extends CraftTestCase
{
    public function testCachedIncludesOnlyUseThePathForTheCurrentQueryStringMode(): void
    {
        $settings = app(Settings::class);
        $sites = app(Sites::class);
        $storage = new FileStorage($sites, $settings, sys_get_temp_dir() . '/blitz-file-' . bin2hex(random_bytes(8)), true);
        $siteId = $sites->getPrimarySite()->id;
        $uri = new SiteUri(['siteId' => $siteId, 'uri' => '_cached_include_123?includePath=_cached_include_123']);
        $sitePath = $storage->getSitePath($siteId);
        $uniquePath = $sitePath . '/_cached_include_123/includePath=_cached_include_123/index.html';
        $samePath = $sitePath . '/_cached_include_123/index.html';

        try {
            self::assertNull($storage->getSitePath(999999));
            $settings->queryStringCaching = Settings::QUERY_STRINGS_CACHE_URLS_AS_UNIQUE_PAGES;
            $storage->save('Previous include', $uri);
            self::assertFileExists($uniquePath);
            self::assertFileDoesNotExist($samePath);

            $settings->queryStringCaching = Settings::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE;
            self::assertNull($storage->get($uri));
            $storage->save('Updated include', $uri, allowEncoding: false);
            self::assertSame('Updated include', $storage->get($uri));
            self::assertNull($storage->getCompressed($uri));
            $storage->save('Updated include', $uri);
            self::assertSame([$samePath], $storage->getFilePaths($uri));
            self::assertSame('Updated include', gzdecode($storage->getCompressed($uri)));
            self::assertSame('Previous include', file_get_contents($uniquePath));
            $counts = $storage->getSitePageCount()[$siteId];
            self::assertSame(1, $counts['includeCount']);
            self::assertSame(0, $counts['pageCount']);

            $storage->deleteUris([$uri]);
            self::assertFileDoesNotExist($samePath);
            self::assertFileDoesNotExist($samePath . '.gz');
            self::assertFileExists($uniquePath);
            self::assertFileExists($uniquePath . '.gz');
        } finally {
            $storage->deleteAll();
        }
        self::assertDirectoryDoesNotExist($sitePath);
    }

    public static function paths(): array
    {
        return [
            'plain' => ['pages/news', ['pages/news/index.html']],
            'encoded filename' => ['pages/caf%C3%A9', ['pages/caf%C3%A9/index.html', 'pages/café/index.html']],
            'encoded path stays in site' => [
                'pages/%2e%2e%2f%2e%2e%2fother',
                ['pages/%2e%2e%2f%2e%2e%2fother/index.html'],
            ],
            'sibling path is excluded' => ['../../other', []],
            'overlong segment' => [str_repeat('é', 128), []],
            'overlong path' => [str_repeat(str_repeat('a', 200) . '/', intdiv(PHP_MAXPATHLEN, 200) + 1), []],
            'only decoded filename fits' => [str_repeat('%C3%A9', 100), [str_repeat('é', 100) . '/index.html']],
        ];
    }

    #[DataProvider('paths')]
    public function testFilePathsStayInsideTheSiteCacheDirectory(string $path, array $expected): void
    {
        $sites = app(Sites::class);
        $storage = new FileStorage($sites, app(Settings::class), sys_get_temp_dir() . '/blitz-file-' . bin2hex(random_bytes(8)));
        $id = $sites->getPrimarySite()->id;
        $uri = new SiteUri(['siteId' => $id, 'uri' => $path]);
        self::assertSame(array_map(fn(string $relative) => $storage->getSitePath($id) . '/' . $relative, $expected), $storage->getFilePaths($uri));
    }
}
