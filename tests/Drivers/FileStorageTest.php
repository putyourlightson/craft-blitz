<?php

/**
 * Tests functionality specific to the file storage driver.
 */

use craft\helpers\FileHelper;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\drivers\storage\FileStorage;
use putyourlightson\blitz\models\SettingsModel;
use putyourlightson\blitz\models\SiteUriModel;

test('Getting a site path works for a disabled or non-existent site', function() {
    $cacheStorage = new FileStorage();

    expect($cacheStorage->getSitePath(1234))
        ->toBeNull();
});

test('Cached includes use only the file path for the current query string mode', function() {
    $folder = sys_get_temp_dir() . '/blitz-cache-' . bin2hex(random_bytes(8));
    $storage = new FileStorage(['folderPath' => $folder, 'compressCachedValues' => true]);
    $settings = Blitz::$plugin->settings;
    $originalMode = $settings->queryStringCaching;
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $siteUri = new SiteUriModel(['siteId' => $siteId, 'uri' => '_cached_include_123?includePath=_cached_include_123']);
    $sitePath = $storage->getSitePath($siteId);
    $filePath = $sitePath . '/_cached_include_123/includePath=_cached_include_123/index.html';
    $rewritePath = $sitePath . '/_cached_include_123/index.html';

    try {
        $settings->queryStringCaching = SettingsModel::QUERY_STRINGS_CACHE_URLS_AS_UNIQUE_PAGES;
        $storage->save('Previous include', $siteUri);
        expect($filePath)->toBeFile()
            ->and($rewritePath)->not->toBeFile();

        $settings->queryStringCaching = SettingsModel::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE;
        expect($storage->get($siteUri))->toBeNull()
            ->and($storage->getCompressed($siteUri))->toBeNull();

        $storage->save('Updated include', $siteUri, allowEncoding: false);
        expect($storage->get($siteUri))->toBe('Updated include')
            ->and($storage->getCompressed($siteUri))->toBeNull();

        $storage->save('Updated include', $siteUri);

        expect($storage->getFilePaths($siteUri))->toBe([$rewritePath])
            ->and($rewritePath)->toBeFile()
            ->and(file_get_contents($rewritePath))->toBe('Updated include')
            ->and(file_get_contents($filePath))->toBe('Previous include')
            ->and(gzdecode($storage->getCompressed($siteUri)))->toBe('Updated include')
            ->and($storage->getCachedIncludeCount($sitePath))->toBe(1)
            ->and($storage->getCachedPageCount($sitePath))->toBe(0);

        $storage->deleteUris([$siteUri]);
        expect($rewritePath)->not->toBeFile()
            ->and($rewritePath . '.gz')->not->toBeFile()
            ->and($filePath)->toBeFile()
            ->and($filePath . '.gz')->toBeFile();

        $storage->save('Updated include', $siteUri);
        $settings->queryStringCaching = SettingsModel::QUERY_STRINGS_CACHE_URLS_AS_UNIQUE_PAGES;
        $storage->deleteUris([$siteUri]);
        expect($filePath)->not->toBeFile()
            ->and($filePath . '.gz')->not->toBeFile()
            ->and($rewritePath)->toBeFile()
            ->and($rewritePath . '.gz')->toBeFile();

        $storage->deleteAll();
        expect($folder)->not->toBeDirectory();
    } finally {
        $settings->queryStringCaching = $originalMode;
        FileHelper::removeDirectory($folder);
    }
});

test('File paths remain within the site cache directory', function(string $uri, array $expectedPaths) {
    $cacheStorage = new class() extends FileStorage {
        public function getSitePath(int $siteId): ?string
        {
            return '/tmp/blitz-cache/example.com';
        }
    };

    $siteUri = new SiteUriModel(['siteId' => 1, 'uri' => $uri]);

    expect($cacheStorage->getFilePaths($siteUri))
        ->toBe($expectedPaths);
})->with([
    'normal URI' => ['pages/news', ['/tmp/blitz-cache/example.com/pages/news/index.html']],
    'encoded filename' => ['pages/caf%C3%A9', [
        '/tmp/blitz-cache/example.com/pages/caf%C3%A9/index.html',
        '/tmp/blitz-cache/example.com/pages/café/index.html',
    ]],
    'encoded traversal' => ['pages/%2e%2e%2f%2e%2e%2fsecret', [
        '/tmp/blitz-cache/example.com/pages/%2e%2e%2f%2e%2e%2fsecret/index.html',
    ]],
    'encoded sibling prefix' => ['pages/%2e%2e%2f%2e%2e%2fexample.com-sibling', [
        '/tmp/blitz-cache/example.com/pages/%2e%2e%2f%2e%2e%2fexample.com-sibling/index.html',
    ]],
    'sibling prefix' => ['../../example.com-sibling', []],
    'overlong segment' => [str_repeat('é', 128), []],
    'overlong path' => [str_repeat(str_repeat('a', 200) . '/', intdiv(PHP_MAXPATHLEN, 200) + 1), []],
    'only the decoded filename fits' => [str_repeat('%C3%A9', 100), [
        '/tmp/blitz-cache/example.com/' . str_repeat('é', 100) . '/index.html',
    ]],
]);
