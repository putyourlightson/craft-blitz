<?php

use craft\events\CancelableEvent;
use craft\helpers\FileHelper;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\console\controllers\CacheController;
use putyourlightson\blitz\drivers\deployers\GitDeployer;
use putyourlightson\blitz\drivers\generators\BaseCacheGenerator;
use putyourlightson\blitz\drivers\purgers\DummyPurger;
use putyourlightson\blitz\drivers\storage\FileStorage;
use putyourlightson\blitz\helpers\SiteUriHelper;
use putyourlightson\blitz\models\SettingsModel;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\records\CacheRecord;

test('Git deployment cannot delete files outside the repository', function(string $uri) {
    $root = sys_get_temp_dir() . '/blitz-deployer-' . bin2hex(random_bytes(8));
    $repositoryPath = $root . '/repository';
    FileHelper::createDirectory($repositoryPath);
    FileHelper::writeToFile($root . '/outside.txt', 'Outside repository');
    FileHelper::writeToFile($repositoryPath . '/inside.txt', 'Inside repository');

    $site = Craft::$app->getSites()->getPrimarySite();
    $cacheStorage = Blitz::$plugin->cacheStorage;
    Blitz::$plugin->set('cacheStorage', new class() extends FileStorage {
        public function get(SiteUriModel $siteUri): ?string
        {
            return null;
        }
    });

    try {
        $deployer = new GitDeployer([
            'gitRepositories' => [
                $site->uid => ['repositoryPath' => $repositoryPath, 'branch' => '', 'remote' => ''],
            ],
        ]);
        $deployer->on(GitDeployer::EVENT_BEFORE_COMMIT, function(CancelableEvent $event) {
            $event->isValid = false;
        });
        $deployer->deleteUrisWithProgress([
            new SiteUriModel(['siteId' => $site->id, 'uri' => $uri]),
            new SiteUriModel(['siteId' => $site->id, 'uri' => 'inside.txt']),
        ]);

        expect(file_get_contents($root . '/outside.txt'))->toBe('Outside repository')
            ->and(file_exists($repositoryPath . '/inside.txt'))->toBeFalse();
    } finally {
        Blitz::$plugin->set('cacheStorage', $cacheStorage);
        FileHelper::removeDirectory($root);
    }
})->with([
    '../outside.txt',
    'pages/..\\..\\outside.txt',
]);

test('Git deployment skips overlong paths and writes the other files in the batch', function() {
    $repositoryPath = sys_get_temp_dir() . '/blitz-deployer-' . bin2hex(random_bytes(8));
    FileHelper::createDirectory($repositoryPath);
    $site = Craft::$app->getSites()->getPrimarySite();
    $originalStorage = Blitz::$plugin->cacheStorage;
    $storage = new class() extends FileStorage {
        public array $requestedUris = [];

        public function get(SiteUriModel $siteUri): ?string
        {
            $this->requestedUris[] = $siteUri->uri;

            return 'Content';
        }
    };
    Blitz::$plugin->set('cacheStorage', $storage);

    try {
        $deployer = new GitDeployer([
            'gitRepositories' => [
                $site->uid => ['repositoryPath' => $repositoryPath, 'branch' => '', 'remote' => ''],
            ],
        ]);
        $deployer->on(GitDeployer::EVENT_BEFORE_COMMIT, function(CancelableEvent $event) {
            $event->isValid = false;
        });
        $deployer->deployUrisWithProgress([
            new SiteUriModel(['siteId' => $site->id, 'uri' => str_repeat('é', 128) . '.txt']),
            new SiteUriModel(['siteId' => $site->id, 'uri' => 'inside.txt']),
        ]);

        expect($storage->requestedUris)->toBe(['inside.txt'])
            ->and(file_get_contents($repositoryPath . '/inside.txt'))->toBe('Content');
    } finally {
        Blitz::$plugin->set('cacheStorage', $originalStorage);
        FileHelper::removeDirectory($repositoryPath);
    }
});

test('Refreshing an excluded URI removes its deployed file without regenerating it', function(string $path) {
    $plugin = Blitz::$plugin;
    $settings = $plugin->settings;
    $originalSettings = $settings->getAttributes();
    $originalGenerator = $plugin->cacheGenerator;
    $originalDeployer = $plugin->deployer;
    $originalPurger = $plugin->cachePurger;
    $site = Craft::$app->getSites()->getPrimarySite();
    $siteUri = createSiteUri($site->id, 'excluded-' . bin2hex(random_bytes(8)) . '.txt');
    $repositoryPath = sys_get_temp_dir() . '/blitz-deployer-' . bin2hex(random_bytes(8));
    $deployedFile = $repositoryPath . '/' . $siteUri->uri;
    $transaction = Craft::$app->getDb()->beginTransaction();

    try {
        $settings->cachingEnabled = true;
        $settings->refreshMode = SettingsModel::REFRESH_MODE_EXPIRE_AND_GENERATE;
        $settings->excludedUriPatterns = [['siteId' => $site->id, 'uriPattern' => '^' . preg_quote($siteUri->uri) . '$']];
        Craft::$app->getDb()->createCommand()->insert(CacheRecord::tableName(), array_merge($siteUri->toArray(), [
            'uriHash' => SiteUriHelper::getSiteUriHash($siteUri->siteId, $siteUri->uri),
        ]))->execute();
        $plugin->cacheStorage->save('Previously cached content', $siteUri);
        FileHelper::writeToFile($deployedFile, 'Previously deployed content');

        $generator = Mockery::mock(BaseCacheGenerator::class)->makePartial();
        if ($path === 'URL') {
            $generator->shouldReceive('generateUris')->never();
        } else {
            $generator->shouldReceive('generateUris')->once()->withArgs(function(array $siteUris) use ($siteUri) {
                foreach ($siteUris as $generatedSiteUri) {
                    if ($generatedSiteUri->toArray() === $siteUri->toArray()) {
                        return false;
                    }
                }

                return true;
            });
        }
        $deployerConfig = [
            'gitRepositories' => [
                $site->uid => ['repositoryPath' => $repositoryPath, 'branch' => '', 'remote' => ''],
            ],
        ];
        $deployer = new class($deployerConfig) extends GitDeployer {
            public function deleteUris(array $siteUris, ?callable $setProgressHandler = null, bool $queue = true): void
            {
                parent::deleteUris($siteUris, queue: false);
            }
        };
        $deployer->on(GitDeployer::EVENT_BEFORE_COMMIT, function(CancelableEvent $event) {
            $event->isValid = false;
        });
        $plugin->set('cacheGenerator', $generator);
        $plugin->set('deployer', $deployer);
        $plugin->set('cachePurger', new DummyPurger());

        $controller = Mockery::mock(CacheController::class . '[stdout,stderr]', ['cache', $plugin]);
        $controller->shouldReceive('stdout')->andReturn(0);
        $controller->shouldReceive('stderr')->andReturn(0);
        $controller->queue = true;

        match ($path) {
            'URL' => $plugin->refreshCache->refreshCachedUrls([$siteUri->getUrl()]),
            'all' => $plugin->refreshCache->refreshAll(),
            'console site' => $controller->actionRefreshSite($site->id),
            'console all' => $controller->actionRefresh(),
        };

        expect(is_file($deployedFile))->toBeFalse()
            ->and(SiteUriHelper::getCacheIdsFromSiteUris([$siteUri]))->toBeEmpty();
    } finally {
        $plugin->cacheStorage->deleteUris([$siteUri]);
        FileHelper::removeDirectory($repositoryPath);
        $transaction->rollBack();
        $settings->setAttributes($originalSettings, safeOnly: false);
        $plugin->set('cacheGenerator', $originalGenerator);
        $plugin->set('deployer', $originalDeployer);
        $plugin->set('cachePurger', $originalPurger);
    }
})->with(['URL', 'all', 'console site', 'console all']);
