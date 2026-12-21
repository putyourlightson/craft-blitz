<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Deploy\GitDeployer;
use PutYourLightsOn\Blitz\Queue\DriverQueue;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\CacheStorage;
use PutYourLightsOn\Blitz\Storage\PageCache;

require_once __DIR__ . '/CraftTestCase.php';

class GitDeployerTest extends CraftTestCase
{
    private string $root;
    private string $repository;

    protected function setUp(): void
    {
        parent::setUp();
        Process::fake();
        $this->root = sys_get_temp_dir() . '/blitz-git-' . bin2hex(random_bytes(8));
        $this->repository = $this->root . '/repository';
        File::makeDirectory($this->repository);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            File::deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    public static function pathsOutsideTheRepository(): array
    {
        return [['../outside.txt'], ['pages/..\\..\\outside.txt']];
    }

    #[DataProvider('pathsOutsideTheRepository')]
    public function testDeletionIsConfinedToTheRepository(string $uri): void
    {
        file_put_contents($this->root . '/outside.txt', 'Outside');
        file_put_contents($this->repository . '/inside.txt', 'Inside');

        $this->deployer()->deployUris([$this->uri($uri), $this->uri('inside.txt')], delete: true);

        self::assertSame('Outside', file_get_contents($this->root . '/outside.txt'));
        self::assertFileDoesNotExist($this->repository . '/inside.txt');
    }

    public function testOverlongPathsDoNotBlockOtherPagesInTheBatch(): void
    {
        $uris = [$this->uri(str_repeat('é', 128) . '.txt'), $this->uri('inside.txt')];
        foreach ($uris as $uri) {
            app(CacheStorage::class)->save('Cached page', $uri);
        }

        $this->deployer()->deployUris($uris);

        self::assertSame('Cached page', file_get_contents($this->repository . '/inside.txt'));
        self::assertCount(1, glob($this->repository . '/*'));
    }

    public function testRefreshingAnExcludedUriQueuesDeletionWithoutGeneration(): void
    {
        $uri = $this->uri('retired.txt');
        $settings = app(Settings::class);
        $settings->cachingEnabled = true;
        $settings->refreshMode = Settings::REFRESH_MODE_EXPIRE_AND_GENERATE;
        $settings->deployerType = GitDeployer::class;
        $settings->excludedUriPatterns = [['uriPattern' => '^retired[.]txt$']];
        app(PageCache::class)->save($uri, 'Cached page', [], null, null);
        file_put_contents($this->repository . '/retired.txt', 'Deployed page');

        app(RefreshPages::class)->refresh([$uri]);

        $queue = app(DriverQueue::class);
        self::assertSame(0, $queue->getPendingCount('cacheGenerator', 'generateUrisWithProgress'));
        self::assertSame(1, $queue->process('deployer', 'deleteUrisWithProgress', fn(array $pending) => $this->deployer()->deployUris($pending, delete: true)));
        self::assertFileDoesNotExist($this->repository . '/retired.txt');
        self::assertFalse(DB::table('blitz_caches')->where('uri', $uri->uri)->exists());
    }

    private function uri(string $path): SiteUri
    {
        return new SiteUri(['siteId' => app(Sites::class)->getPrimarySite()->id, 'uri' => $path]);
    }

    private function deployer(): GitDeployer
    {
        $sites = app(Sites::class);

        return new GitDeployer($sites, app(Settings::class), app(CacheStorage::class), [
            $sites->getPrimarySite()->uid => ['repositoryPath' => $this->repository],
        ]);
    }
}
