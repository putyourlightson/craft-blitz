<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\CacheStorage;
use PutYourLightsOn\Blitz\Storage\DatabaseStorage;
use PutYourLightsOn\Blitz\Storage\FileStorage;
use PutYourLightsOn\Blitz\Storage\RedisStorage;

require_once __DIR__ . '/CraftTestCase.php';

class CacheStorageTest extends CraftTestCase
{
    public static function stores(): array
    {
        return ['file' => [true], 'database' => [false]];
    }

    #[DataProvider('stores')]
    public function testStoresPlainAndGzipValuesAndDeletesBoth(bool $file): void
    {
        $storage = $file
            ? new FileStorage(app(Sites::class), app(Settings::class), sys_get_temp_dir() . '/blitz-' . bin2hex(random_bytes(8)), true)
            : new DatabaseStorage(true);

        try {
            foreach ([str_repeat('a', 255), 'möbelträgerfüße'] as $path) {
                $uri = $this->uri($path);
                $storage->save('page', $uri);
                self::assertSame('page', $storage->get($uri));
                self::assertSame('page', gzdecode($storage->getCompressed($uri)));
                $storage->deleteUris([$uri]);
                self::assertNull($storage->get($uri));
                self::assertNull($storage->getCompressed($uri));
            }

            $long = $this->uri(str_repeat('x', 1_000));
            $storage->save('page', $long);
            self::assertSame($file ? null : 'page', $storage->get($long));

            $uri = $this->uri('clear-all');
            $storage->save('page', $uri);
            $storage->deleteAll();
            self::assertNull($storage->get($uri));
        } finally {
            $storage->deleteAll();
        }
    }

    public function testDatabaseStorageExpiresPagesAndClearsOnlyBlitzsTable(): void
    {
        $settings = app(Settings::class);
        $settings->cacheStorageType = DatabaseStorage::class;
        $this->app->forgetInstance(CacheStorage::class);
        $storage = app(CacheStorage::class);
        self::assertInstanceOf(DatabaseStorage::class, $storage);
        $uri = $this->uri('expiring-page');
        $other = Cache::store('database');
        $other->put('blitz-fixture-another-plugin', 'keep');
        $storage->save('expires', $uri, 10);
        self::assertSame('expires', $storage->get($uri));
        $persistent = $this->uri('binary-value');
        $storage->save("binary\x00\xff", $persistent);
        self::assertSame("binary\x00\xff", $storage->get($persistent));

        Date::setTestNow(now()->addSeconds(11));
        try {
            self::assertNull($storage->get($uri));
            $storage->deleteAll();
            self::assertNull($storage->get($persistent));
            self::assertSame('keep', $other->get('blitz-fixture-another-plugin'));
        } finally {
            Date::setTestNow();
            $other->forget('blitz-fixture-another-plugin');
        }
    }

    public function testRedisStorageClearsOnlyItsTaggedPages(): void
    {
        $host = getenv('BLITZ_TEST_REDIS_HOST');
        if (!$host) {
            self::markTestSkipped('Provide BLITZ_TEST_REDIS_HOST to run the Redis integration test.');
        }

        config(['database.redis.blitz_test' => ['host' => $host, 'port' => 6379, 'database' => 0]]);
        $other = Cache::build(['driver' => 'redis', 'connection' => 'blitz_test']);
        $otherKey = 'blitz-fixture-' . bin2hex(random_bytes(8));
        $other->put($otherKey, 'keep', 60);
        $settings = app(Settings::class);
        $settings->cacheStorageType = RedisStorage::class;
        $settings->cacheStorageSettings = ['connection' => 'blitz_test', 'compressCachedValues' => true];
        $this->app->forgetInstance(CacheStorage::class);
        $storage = app(CacheStorage::class);
        self::assertInstanceOf(RedisStorage::class, $storage);
        $one = $this->uri('redis-cached-page');
        $two = $this->uri('redis-page-to-clear');

        try {
            $storage->save('gzip', $one, 60);
            self::assertSame('gzip', $storage->get($one));
            self::assertSame('gzip', gzdecode($storage->getCompressed($one)));
            $storage->save('plain', $two, allowEncoding: false);
            self::assertSame('plain', $storage->get($two));
            self::assertNull($storage->getCompressed($two));
            $storage->deleteUris([$one]);
            self::assertNull($storage->get($one));
            self::assertSame('plain', $storage->get($two));

            $storage->deleteAll();
            self::assertNull($storage->get($two));
            self::assertSame('keep', $other->get($otherKey));
        } finally {
            $other->forget($otherKey);
            $storage->deleteAll();
        }
    }

    private function uri(string $path): SiteUri
    {
        return new SiteUri(['siteId' => app(Sites::class)->getPrimarySite()->id, 'uri' => $path]);
    }
}
