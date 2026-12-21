<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Plugin\Plugins;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LogicException;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\CacheStorage;
use PutYourLightsOn\Blitz\Storage\DatabaseStorage;

abstract class CraftTestCase extends TestCase
{
    public function createApplication()
    {
        $database = getenv('DB_DATABASE');
        if (!is_string($database) || !preg_match('/^blitz_test_[0-9a-f]{12}$/D', $database)) {
            throw new LogicException('Run the Craft integration tests using tests/run-ddev.sh.');
        }

        $app = require getcwd() . '/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        if (DB::connection()->getDatabaseName() !== $database) {
            throw new LogicException('Craft is using a different database from the disposable test database.');
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(ProjectConfig::class)->writeYamlAutomatically = false;
        Queue::fake();
        $this->app->make(Plugins::class)->loadPlugins();

        $plugin = $this->app->make(Plugins::class)->getPlugin('blitz');
        self::assertNotNull($plugin);
        $settings = $plugin->getSettings();
        self::assertInstanceOf(Settings::class, $settings);
        $settings->refreshCacheEnabled = false;
        $settings->refreshMode = Settings::REFRESH_MODE_CLEAR;
        $settings->includedUriPatterns = [['uriPattern' => '*']];
        $storage = new DatabaseStorage();
        $storage->deleteAll();
        $this->app->instance(CacheStorage::class, $storage);
    }
}
