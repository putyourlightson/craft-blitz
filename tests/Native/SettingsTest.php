<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use PHPUnit\Framework\TestCase;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\FileStorage;

class SettingsTest extends TestCase
{
    public function testDefaultCacheControlHeaders(): void
    {
        $settings = new Settings();

        self::assertStringContainsString('no-store', $settings->defaultCacheControlHeader);
        self::assertStringContainsString('max-age=0', $settings->cacheControlHeader);
        self::assertStringContainsString('max-age=0', $settings->cacheControlHeaderExpired);
    }

    public function testFileStorageIsTheDefault(): void
    {
        self::assertSame(FileStorage::class, new Settings()->cacheStorageType);
    }
}
