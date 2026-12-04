<?php

/**
 * Tests scoped flushing through console commands and MCP without deleting cached files.
 */

use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\console\controllers\CacheController;
use putyourlightson\blitz\drivers\purgers\DummyPurger;
use putyourlightson\blitz\helpers\SiteUriHelper;
use putyourlightson\blitz\jobs\RefreshCacheJob;
use putyourlightson\blitz\mcp\CacheTools;
use putyourlightson\blitz\models\RefreshDataModel;
use putyourlightson\blitz\models\SettingsModel;
use putyourlightson\blitz\records\CacheRecord;
use yii\console\ExitCode;

beforeEach(function() {
    $this->controller = Mockery::mock(CacheController::class . '[stdout,stderr]', ['cache', Blitz::$plugin]);
    $this->controller->shouldReceive('stdout')->andReturn(0);
    $this->controller->shouldReceive('stderr')->andReturn(0);
});

test('Scoped flush deletes only selected database records and retains cached files', function(string $interface, string $scope) {
    if ($interface === 'mcp' && !class_exists(\craft\services\Mcp::class)) {
        $this->markTestSkipped('Craft MCP support is not available.');
    }

    $sites = Craft::$app->getSites()->getAllSites();
    if ($scope === 'site' && count($sites) < 2) {
        $this->markTestSkipped('Site isolation requires two sites.');
    }
    $site = reset($sites);
    $otherSite = $scope === 'site' ? next($sites) : $site;
    $prefix = 'flush-test-' . bin2hex(random_bytes(6));
    $siteUris = [
        createSiteUri($site->id, $prefix . '/selected/one'),
        createSiteUri($site->id, $prefix . '/selected/two'),
        createSiteUri($otherSite->id, $prefix . '/retained'),
    ];

    try {
        foreach ($siteUris as $index => $siteUri) {
            Craft::$app->getDb()->createCommand()->insert(CacheRecord::tableName(), array_merge($siteUri->toArray(), [
                'uriHash' => SiteUriHelper::getSiteUriHash($siteUri->siteId, $siteUri->uri),
            ]))->execute();
            Blitz::$plugin->cacheStorage->save('Retained cached content', $siteUri);
            $cacheId = SiteUriHelper::getCacheIdsFromSiteUris([$siteUri])[0];
            Blitz::$plugin->cacheTags->saveTags([$prefix . '-' . $index], $cacheId);
        }
        $arguments = $scope === 'site' ? [$site->id] : [[rtrim($site->getBaseUrl(), '/') . '/' . $prefix . '/selected/*']];
        if ($scope === 'unmatched') {
            $arguments = [[rtrim($site->getBaseUrl(), '/') . '/' . $prefix . '/missing/*']];
        }
        $method = $scope === 'site' ? 'flushSite' : 'flushUrls';
        if (in_array($scope, ['tagged', 'unmatched-tags'], true)) {
            $method = 'flushTagged';
            $arguments = [$scope === 'tagged' ? [$prefix . '-0', $prefix . '-1'] : [$prefix . '-missing']];
        }
        if ($interface === 'console') {
            $method = 'action' . ucfirst($method);
            expect($this->controller->$method(...$arguments))->toBe(ExitCode::OK);
        } else {
            expect((new CacheTools())->$method(...$arguments)['success'])->toBeTrue();
        }

        foreach ($siteUris as $index => $siteUri) {
            expect(SiteUriHelper::getCacheIdsFromSiteUris([$siteUri]))->toHaveCount(in_array($scope, ['unmatched', 'unmatched-tags'], true) || $index === 2 ? 1 : 0)
                ->and(Blitz::$plugin->cacheStorage->get($siteUri))->toBe('Retained cached content');
        }
    } finally {
        foreach ($siteUris as $siteUri) {
            CacheRecord::deleteAll($siteUri->toArray());
        }
        Blitz::$plugin->cacheStorage->deleteUris($siteUris);
    }
})->with(['console', 'mcp'])->with(['site', 'urls', 'unmatched', 'tagged', 'unmatched-tags']);

test('Console scoped flush rejects missing or invalid arguments without flushing all records', function(string $method, array $arguments) {
    expect($this->controller->$method(...$arguments))->toBe(ExitCode::USAGE);
})->with([
    ['actionFlushSite', []],
    ['actionFlushSite', [-1]],
    ['actionFlushUrls', []],
    ['actionFlushTagged', []],
]);

test('Expire refresh clears, purges and flushes excluded pages while expiring cacheable pages', function(string $path, bool $purgeAll = false) {
    $plugin = Blitz::$plugin;
    $settings = $plugin->settings;
    $originalSettings = $settings->getAttributes();
    $originalPurger = $plugin->cachePurger;
    $transaction = Craft::$app->getDb()->beginTransaction();
    $site = Craft::$app->getSites()->getPrimarySite();
    $prefix = 'excluded-refresh-' . bin2hex(random_bytes(6));
    $excluded = createSiteUri($site->id, $prefix . '/excluded');
    $cacheable = createSiteUri($site->id, $prefix . '/cacheable');
    $siteUris = [$excluded, $cacheable];

    try {
        $settings->cachingEnabled = true;
        $settings->refreshMode = SettingsModel::REFRESH_MODE_EXPIRE;
        $settings->excludedUriPatterns = [['siteId' => $site->id, 'uriPattern' => '^' . $excluded->uri . '$']];

        $purger = Mockery::mock(DummyPurger::class)->makePartial();
        $purger->isDummy = false;
        $purger->shouldReceive('shouldPurgeAfterRefresh')->andReturn($purgeAll);
        if ($purgeAll) {
            $purger->shouldReceive('purgeUris')->never();
            $purger->shouldReceive('purgeAll')->once()->andReturnUsing(function() use ($excluded, $plugin) {
                expect(SiteUriHelper::getCacheIdsFromSiteUris([$excluded]))->toHaveCount(1)
                    ->and($plugin->cacheStorage->get($excluded))->toBeNull();
            });
        } else {
            $purger->shouldReceive('purgeAll')->never();
            $purger->shouldReceive('purgeUris')->once()->withArgs(fn(array $uris) =>
                count($uris) === 1 && $uris[0]->toArray() === $excluded->toArray()
            );
        }
        $plugin->set('cachePurger', $purger);

        foreach ($siteUris as $siteUri) {
            Craft::$app->getDb()->createCommand()->insert(CacheRecord::tableName(), array_merge($siteUri->toArray(), [
                'uriHash' => SiteUriHelper::getSiteUriHash($siteUri->siteId, $siteUri->uri),
            ]))->execute();
            $plugin->cacheStorage->save('Cached content', $siteUri);
        }

        $refreshData = new RefreshDataModel();
        $refreshData->addCacheIds(SiteUriHelper::getCacheIdsFromSiteUris($siteUris));
        $this->controller->queue = true;
        match ($path) {
            'URLs' => $plugin->refreshCache->refreshCachedUrls([$excluded->getUrl(), $cacheable->getUrl()]),
            'site' => $plugin->refreshCache->refreshSite($site->id),
            'all' => $plugin->refreshCache->refreshAll(),
            'console site' => $this->controller->actionRefreshSite($site->id),
            'console all' => $this->controller->actionRefresh(),
            'job' => (new RefreshCacheJob(['data' => $refreshData->data]))->execute($plugin->queue),
        };

        expect(SiteUriHelper::getCacheIdsFromSiteUris([$excluded]))->toBeEmpty()
            ->and($plugin->cacheStorage->get($excluded))->toBeNull()
            ->and($plugin->cacheStorage->get($cacheable))->toBe('Cached content')
            ->and(CacheRecord::find()->where($cacheable->toArray())->one()?->expiryDate)->not->toBeNull();
    } finally {
        $plugin->cacheStorage->deleteUris($siteUris);
        $transaction->rollBack();
        $plugin->set('cachePurger', $originalPurger);
        $settings->setAttributes($originalSettings, safeOnly: false);
    }
})->with(['URLs', 'site', 'all', 'console site', 'console all', 'job', ['all', true], ['console all', true]]);

test('Console site refresh can retry a purge that throws for an excluded cached URL', function(int $refreshMode) {
    $plugin = Blitz::$plugin;
    $settings = $plugin->settings;
    $originalSettings = $settings->getAttributes();
    $originalPurger = $plugin->cachePurger;
    $site = Craft::$app->getSites()->getPrimarySite();
    $siteUri = createSiteUri($site->id, 'retry-refresh-' . bin2hex(random_bytes(6)));

    try {
        $settings->cachingEnabled = true;
        $settings->refreshMode = $refreshMode;
        $settings->excludedUriPatterns = [['siteId' => $site->id, 'uriPattern' => '^' . $siteUri->uri . '$']];
        Craft::$app->getDb()->createCommand()->insert(CacheRecord::tableName(), array_merge($siteUri->toArray(), [
            'uriHash' => SiteUriHelper::getSiteUriHash($siteUri->siteId, $siteUri->uri),
        ]))->execute();
        $plugin->cacheStorage->save('Cached content', $siteUri);

        $purger = Mockery::mock(DummyPurger::class)->makePartial();
        $purger->isDummy = false;
        $purger->shouldReceive('shouldPurgeAfterRefresh')->andReturn(false);
        $purgeAttempts = 0;
        $purger->shouldReceive('purgeUris')->twice()->andReturnUsing(function(array $siteUris) use ($siteUri, &$purgeAttempts) {
            expect(SiteUriHelper::getUrlsFromSiteUris($siteUris))->toContain($siteUri->getUrl());
            if (++$purgeAttempts === 1) {
                throw new RuntimeException('Purge failed');
            }
        });
        $plugin->set('cachePurger', $purger);
        $this->controller->queue = true;

        expect(fn() => $this->controller->actionRefreshSite($site->id))->toThrow(RuntimeException::class, 'Purge failed')
            ->and(SiteUriHelper::getCacheIdsFromSiteUris([$siteUri]))->toHaveCount(1)
            ->and($plugin->cacheStorage->get($siteUri))->toBeNull();

        expect($this->controller->actionRefreshSite($site->id))->toBe(ExitCode::OK)
            ->and(SiteUriHelper::getCacheIdsFromSiteUris([$siteUri]))->toBeEmpty();
    } finally {
        CacheRecord::deleteAll($siteUri->toArray());
        $plugin->cacheStorage->deleteUris([$siteUri]);
        $plugin->set('cachePurger', $originalPurger);
        $settings->setAttributes($originalSettings, safeOnly: false);
    }
})->with([SettingsModel::REFRESH_MODE_CLEAR, SettingsModel::REFRESH_MODE_EXPIRE]);
