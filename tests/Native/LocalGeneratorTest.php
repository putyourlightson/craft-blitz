<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Sites;
use Illuminate\Queue\Connectors\DatabaseConnector;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Generate\LocalGenerator;
use PutYourLightsOn\Blitz\Queue\DriverQueue;
use PutYourLightsOn\Blitz\Queue\GeneratePages;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\FileStorage;
use PutYourLightsOn\Blitz\Storage\Includes;

require_once __DIR__ . '/CraftTestCase.php';

class LocalGeneratorTest extends CraftTestCase
{
    public function testSubprocessWritesAndRegeneratesACachedInclude(): void
    {
        $suffix = bin2hex(random_bytes(8));
        $template = "_blitz-local-$suffix";
        $templatePath = resource_path("views/$template.twig");
        $folder = sys_get_temp_dir() . "/blitz-local-$suffix";
        $site = app(Sites::class)->getPrimarySite();
        $settings = app(Settings::class);
        $storage = new FileStorage(app(Sites::class), $settings, $folder);
        $pluginSettingsPath = 'plugins.blitz.settings';
        $projectConfig = app(ProjectConfig::class);
        $originalSettings = $projectConfig->get($pluginSettingsPath);
        $plugins = app(Plugins::class);

        try {
            file_put_contents($templatePath, '{{ marker }}');
            self::assertTrue($plugins->savePluginSettings($plugins->getPlugin('blitz'), [
                'cachingEnabled' => true,
                'refreshCacheEnabled' => false,
                'cacheStorageType' => FileStorage::class,
                'cacheStorageSettings' => ['folderPath' => $folder],
                'cacheGeneratorType' => LocalGenerator::class,
            ]));
            $projectConfig->flush();

            $index = app(Includes::class)->remember($site->id, $template, ['marker' => 'Initial cached include']);
            $path = Includes::CACHED_PREFIX . $index;
            $uri = new SiteUri(['siteId' => $site->id, 'uri' => "$path?{$settings->cachedIncludePathParam}=$path"]);
            $generate = new LocalGenerator();
            $progress = [];
            $recordProgress = function(int $completed, int $total) use (&$progress): void {
                $progress[] = [$completed, $total];
            };

            $generate->generate([$uri->getUrl()], $recordProgress);
            self::assertSame('Initial cached include', trim($storage->get($uri) ?? ''));
            self::assertTrue(DB::table('blitz_caches')->where('uri', $uri->uri)->exists());

            DB::table('blitz_includes')->where('index', $index)->update([
                'params' => json_encode(['marker' => 'Regenerated cached include'], JSON_THROW_ON_ERROR),
            ]);

            app(DriverQueue::class)->add('cacheGenerator', 'generateUrisWithProgress', [$uri]);
            $job = new GeneratePages($settings);
            $queues = new QueueManager($this->app);
            $queues->addConnector('database', fn() => app(DatabaseConnector::class));
            $queues->connection('database')->pushOn($job->queue, $job);
            $worker = Process::env(['CACHE_STORE' => 'database'])->run([
                PHP_BINARY, 'artisan', 'queue:work', 'database', '--queue=' . $job->queue, '--once', '--no-ansi',
            ])->throw();
            self::assertStringContainsString('DONE', $worker->output());
            self::assertSame('Regenerated cached include', trim($storage->get($uri) ?? ''));
            self::assertSame([[1, 1]], $progress);
        } finally {
            $storage->deleteAll();
            if (is_file($templatePath)) {
                unlink($templatePath);
            }
            if ($originalSettings === null) {
                $projectConfig->remove($pluginSettingsPath);
            } else {
                $projectConfig->set($pluginSettingsPath, $originalSettings);
            }
            $projectConfig->flush();
        }
    }
}
