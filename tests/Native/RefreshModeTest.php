<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PutYourLightsOn\Blitz\Settings;

class RefreshModeTest extends TestCase
{
    public static function modes(): array
    {
        return [
            'expire' => [Settings::REFRESH_MODE_EXPIRE, false, false],
            'clear' => [Settings::REFRESH_MODE_CLEAR, true, false],
            'expire and generate' => [Settings::REFRESH_MODE_EXPIRE_AND_GENERATE, false, true],
            'clear and generate' => [Settings::REFRESH_MODE_CLEAR_AND_GENERATE, true, true],
        ];
    }

    #[DataProvider('modes')]
    public function testRefreshModes(int $mode, bool $clear, bool $generate): void
    {
        $settings = new Settings();
        $settings->cachingEnabled = true;
        $settings->refreshMode = $mode;

        self::assertSame($clear, $settings->shouldClearOnRefresh());
        self::assertSame($generate, $settings->shouldGenerateOnRefresh());
        self::assertSame(!$clear, $settings->shouldExpireOnRefresh());
        self::assertSame(!$clear, $settings->shouldPurgeAfterRefresh(true));
        self::assertFalse($settings->shouldPurgeAfterRefresh(false));
        self::assertTrue($settings->shouldClearOnRefresh(force: true));
        self::assertTrue($settings->shouldGenerateOnRefresh(force: true));
        self::assertFalse($settings->shouldExpireOnRefresh(forceGenerate: true));
        self::assertFalse($settings->shouldPurgeAfterRefresh(true, forceClear: true));
    }
}
