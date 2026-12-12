<?php

use craft\elements\db\ElementQuery;
use craft\elements\Entry;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\drivers\purgers\BaseCachePurger;
use putyourlightson\blitz\events\RefreshCacheEvent;
use putyourlightson\blitz\jobs\RefreshCacheJob;
use putyourlightson\blitz\models\RefreshDataModel;
use putyourlightson\blitz\models\SettingsModel;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\records\CacheRecord;
use putyourlightson\blitz\records\ElementQueryCacheRecord;
use putyourlightson\blitz\records\ElementQueryRecord;
use putyourlightson\blitz\services\ClearCacheService;
use putyourlightson\blitz\services\RefreshCacheService;
use yii\base\Event;

beforeEach(function() {
    $this->originalPurger = Blitz::$plugin->cachePurger;
    $this->purger = new class() extends BaseCachePurger {
        public array $purgedSiteUris = [];

        public static function displayName(): string
        {
            return 'Test';
        }

        public function purgeUrisWithProgress(array $siteUris, ?callable $setProgressHandler = null): void
        {
            $this->purgedSiteUris[] = $siteUris;
        }
    };
    Blitz::$plugin->set('cachePurger', $this->purger);
});

afterEach(function() {
    Blitz::$plugin->set('cachePurger', $this->originalPurger);
});

test('Refresh jobs synchronously clear and purge only element pages before query checks', function(bool $cached, int $refreshMode, bool $forceClear) {
    $plugin = Blitz::$plugin;
    $plugin->cacheStorage->deleteAll();
    $plugin->flushCache->flushAll(true);
    $previousRefreshMode = $plugin->settings->refreshMode;
    $plugin->settings->refreshMode = $refreshMode;
    $entry = createEntry();
    $refreshData = new RefreshDataModel();
    $refreshData->addElementId(Entry::class, $entry->id, [$entry->siteId]);
    $refreshData->addSourceId(Entry::class, $entry->sectionId);

    $savePage = function(string $uri, bool $direct = false, array $queries = []) use ($plugin, $entry): int {
        $plugin->generateCache->reset();
        $plugin->generateCache->options->cachingEnabled = true;
        if ($direct) {
            $plugin->generateCache->addElement($entry);
        }
        foreach ($queries as $query) {
            $plugin->generateCache->addElementQuery($query);
        }
        $siteUri = createSiteUri($entry->siteId, $uri);
        $plugin->generateCache->save(createOutput(), $siteUri);

        return (int)CacheRecord::find()->select('id')->where($siteUri->toArray())->scalar();
    };

    $sectionQuery = Entry::find()->sectionId($entry->sectionId)->siteId($entry->siteId);
    $titleQuery = Entry::find()->sectionId($entry->sectionId)->siteId($entry->siteId)->title($entry->title);

    // Reverse insertion order and overlap dependencies to verify sorting and deduplication.
    $savePage('z-direct', direct: true, queries: [$sectionQuery]);
    $directCacheId = $savePage('m-direct', direct: true);
    $refreshData->addCacheId($savePage('n-explicit'));
    $savePage('b-query', queries: [$titleQuery]);
    $savePage('a-query', queries: [$sectionQuery, $titleQuery]);
    $taggedCacheId = $savePage('c-tagged');
    $plugin->cacheTags->saveTags('sectionId:' . $entry->sectionId, $taggedCacheId);
    $plugin->cacheTags->saveTags('sectionId:' . $entry->sectionId, $directCacheId);
    $savePage('unrelated');
    if ($cached) {
        $savePage($entry->uri, queries: [$sectionQuery]);
    }

    $clearedUris = [];
    $refreshedUris = [];
    $queriesChecked = false;
    $queryHandler = function() use (&$queriesChecked) {
        $queriesChecked = true;
    };
    $afterClearHandler = function() use ($plugin, $entry, &$queriesChecked) {
        if ($queriesChecked) {
            return;
        }
        expect($plugin->cacheStorage->get(createSiteUri($entry->siteId, $entry->uri)))->toBeNull();
        foreach (['m-direct', 'n-explicit', 'z-direct', 'c-tagged', 'a-query', 'b-query', 'unrelated'] as $uri) {
            expect($plugin->cacheStorage->get(createSiteUri($entry->siteId, $uri)))->not->toBeNull();
        }
    };
    $clearHandler = function(RefreshCacheEvent $event) use (&$clearedUris, &$queriesChecked) {
        if (!$queriesChecked) {
            $clearedUris = array_map(fn($siteUri) => $siteUri->uri, $event->siteUris);
        }
    };
    $refreshHandler = function(RefreshCacheEvent $event) use (&$refreshedUris) {
        $refreshedUris = array_values(array_map(fn($siteUri) => $siteUri->uri, $event->siteUris));
    };
    $purgeHandler = function() use ($entry, &$queriesChecked, &$clearedUris) {
        if (!$queriesChecked) {
            expect($clearedUris)->toBe([$entry->uri]);
        }
    };
    $originalRefresh = $plugin->refreshCache;
    // The debug toolbar can register a listener for every event.
    $refresh = new class() extends RefreshCacheService {
        public function hasEventHandlers($name): bool
        {
            return $name !== self::EVENT_BEFORE_REFRESH_CACHE && parent::hasEventHandlers($name);
        }
    };
    $plugin->set('refreshCache', $refresh);
    $transaction = Craft::$app->getDb()->beginTransaction();
    Event::on(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $queryHandler);
    $plugin->clearCache->on(ClearCacheService::EVENT_BEFORE_CLEAR_CACHE, $clearHandler);
    $plugin->clearCache->on(ClearCacheService::EVENT_AFTER_CLEAR_CACHE, $afterClearHandler);
    $refresh->on(RefreshCacheService::EVENT_AFTER_REFRESH_CACHE, $refreshHandler);
    $this->purger->on(BaseCachePurger::EVENT_BEFORE_PURGE_CACHE, $purgeHandler);

    try {
        (new RefreshCacheJob(['data' => $refreshData->data, 'forceClear' => $forceClear]))->execute($plugin->queue);

        expect($refreshedUris[0])->toBe($entry->uri)
            ->and(array_slice($refreshedUris, 1))
            ->toBe(['a-query', 'b-query', 'c-tagged', 'm-direct', 'n-explicit', 'z-direct']);

        $expectedClearedUris = [];
        if ($refreshMode === SettingsModel::REFRESH_MODE_CLEAR_AND_GENERATE || $forceClear) {
            $expectedClearedUris = [$entry->uri];
        }
        expect($clearedUris)->toBe($expectedClearedUris)
            ->and($queriesChecked)->toBeTrue()
            ->and(array_map(
                fn(array $siteUris) => array_map(fn($siteUri) => $siteUri->uri, $siteUris),
                $this->purger->purgedSiteUris,
            ))->toBe($expectedClearedUris === [] ? [] : [$expectedClearedUris]);
    } finally {
        $transaction->rollBack();
        Event::off(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $queryHandler);
        $plugin->clearCache->off(ClearCacheService::EVENT_AFTER_CLEAR_CACHE, $afterClearHandler);
        $plugin->clearCache->off(ClearCacheService::EVENT_BEFORE_CLEAR_CACHE, $clearHandler);
        $plugin->set('refreshCache', $originalRefresh);
        $plugin->settings->refreshMode = $previousRefreshMode;
        $this->purger->off(BaseCachePurger::EVENT_BEFORE_PURGE_CACHE, $purgeHandler);
    }
})->with([true, false])->with([
    'clear and generate' => [SettingsModel::REFRESH_MODE_CLEAR_AND_GENERATE, false],
    'expire and generate' => [SettingsModel::REFRESH_MODE_EXPIRE_AND_GENERATE, false],
    'forced clear' => [SettingsModel::REFRESH_MODE_EXPIRE_AND_GENERATE, true],
]);

test('Refresh jobs skip later queries only when all linked pages are already covered', function() {
    $plugin = Blitz::$plugin;
    $db = Craft::$app->getDb();
    $transaction = $db->beginTransaction();
    $previousRefreshMode = $plugin->settings->refreshMode;
    $plugin->settings->refreshMode = SettingsModel::REFRESH_MODE_CLEAR;
    $queryLimits = [];
    $refreshedUris = [];
    $onQuery = function($event) use (&$queryLimits) {
        $queryLimits[] = $event->sender->limit;
    };
    $onRefresh = function(RefreshCacheEvent $event) use (&$refreshedUris) {
        $refreshedUris = array_map(fn(SiteUriModel $siteUri) => $siteUri->uri, $event->siteUris);
    };

    try {
        CacheRecord::deleteAll();
        ElementQueryRecord::deleteAll();
        $entry = createEntry();
        $generate = $plugin->generateCache;
        $cacheIds = [];
        $siteUris = [];
        foreach (['shared', 'additional', 'unrelated'] as $uri) {
            $siteUri = createSiteUri($entry->siteId, 'query-coverage/' . $uri);
            $generate->reset();
            $generate->options->cachingEnabled = true;
            $generate->save(createOutput(), $siteUri);
            $cacheIds[$uri] = CacheRecord::find()->select('id')->where($siteUri->toArray())->scalar();
            $siteUris[$uri] = $siteUri;
            expect($plugin->cacheStorage->get($siteUri))->not->toBeNull();
        }

        $links = [];
        foreach (range(1000, 1027) as $limit) {
            $generate->reset();
            $query = Entry::find()->sectionId($entry->sectionId)->siteId($entry->siteId)->limit($limit);
            $query->title($limit === 1027 ? 'Unrelated ' . $entry->title : $entry->title);
            $generate->saveElementQuery($query);
            $queryId = $generate->generateData->getElementQueryIds()[0];
            $links[] = [$cacheIds['shared'], $queryId];
            if ($limit === 1026) {
                $links[] = [$cacheIds['additional'], $queryId];
            }
            if ($limit === 1027) {
                $links[] = [$cacheIds['unrelated'], $queryId];
            }
        }
        $db->createCommand()->batchInsert(ElementQueryCacheRecord::tableName(), ['cacheId', 'queryId'], $links)->execute();

        $refreshData = new RefreshDataModel();
        $refreshData->addElementId(Entry::class, $entry->id, [$entry->siteId]);
        $refreshData->addSourceId(Entry::class, $entry->sectionId);
        Event::on(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $onQuery);
        $plugin->refreshCache->on(RefreshCacheService::EVENT_AFTER_REFRESH_CACHE, $onRefresh);

        (new RefreshCacheJob(['data' => $refreshData->data]))->execute($plugin->queue);

        expect($queryLimits)->toBe([...range(1000, 1024), 1026, 1027])
            ->and($refreshedUris)->toBe([$entry->uri, 'query-coverage/additional', 'query-coverage/shared'])
            ->and($plugin->cacheStorage->get($siteUris['shared']))->toBeNull()
            ->and($plugin->cacheStorage->get($siteUris['additional']))->toBeNull()
            ->and($plugin->cacheStorage->get($siteUris['unrelated']))->not->toBeNull();
    } finally {
        Event::off(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $onQuery);
        $plugin->refreshCache->off(RefreshCacheService::EVENT_AFTER_REFRESH_CACHE, $onRefresh);
        $plugin->settings->refreshMode = $previousRefreshMode;
        $transaction->rollBack();
    }
});

test('Before refresh listeners can veto the refresh or remove element URLs', function(bool $veto) {
    $plugin = Blitz::$plugin;
    $previousRefreshMode = $plugin->settings->refreshMode;
    $plugin->settings->refreshMode = SettingsModel::REFRESH_MODE_CLEAR;
    $entry = createEntry();
    $elementUri = createSiteUri($entry->siteId, $entry->uri);
    $dependentUri = createSiteUri($entry->siteId, 'dependent-' . $entry->slug);
    $plugin->cacheStorage->save(createOutput(), $elementUri);
    $plugin->generateCache->reset();
    $plugin->generateCache->options->cachingEnabled = true;
    $plugin->generateCache->addElement($entry);
    $plugin->generateCache->save(createOutput(), $dependentUri);

    $refreshData = new RefreshDataModel();
    $refreshData->addElementId(Entry::class, $entry->id, [$entry->siteId]);
    $calls = 0;
    $purgedUris = [];
    $refreshHandler = function(RefreshCacheEvent $event) use ($plugin, $elementUri, $dependentUri, $veto, &$calls) {
        $calls++;
        expect($event->siteUris)->toEqual([$elementUri, $dependentUri])
            ->and($plugin->cacheStorage->get($elementUri))->not->toBeNull()
            ->and($plugin->cacheStorage->get($dependentUri))->not->toBeNull();
        $event->isValid = !$veto;
        unset($event->siteUris[0]);
    };
    $purgeHandler = function(RefreshCacheEvent $event) use (&$purgedUris) {
        $purgedUris[] = array_values($event->siteUris);
    };

    $transaction = Craft::$app->getDb()->beginTransaction();
    Event::on(RefreshCacheService::class, RefreshCacheService::EVENT_BEFORE_REFRESH_CACHE, $refreshHandler);
    $this->purger->on(BaseCachePurger::EVENT_BEFORE_PURGE_CACHE, $purgeHandler);

    try {
        (new RefreshCacheJob(['data' => $refreshData->data]))->execute($plugin->queue);

        expect($calls)->toBe(1)
            ->and($plugin->cacheStorage->get($elementUri))->not->toBeNull()
            ->and($plugin->cacheStorage->get($dependentUri) !== null)->toBe($veto)
            ->and($purgedUris)->toEqual($veto ? [] : [[$dependentUri]]);
    } finally {
        $transaction->rollBack();
        Event::off(RefreshCacheService::class, RefreshCacheService::EVENT_BEFORE_REFRESH_CACHE, $refreshHandler);
        $this->purger->off(BaseCachePurger::EVENT_BEFORE_PURGE_CACHE, $purgeHandler);
        $plugin->settings->refreshMode = $previousRefreshMode;
    }
})->with(['veto' => true, 'filter' => false]);

test('Cache-ID-only refreshes skip early clearing and purging', function() {
    $plugin = Blitz::$plugin;
    $previousRefreshMode = $plugin->settings->refreshMode;
    $plugin->settings->refreshMode = SettingsModel::REFRESH_MODE_CLEAR_AND_GENERATE;
    $plugin->generateCache->reset();
    $plugin->generateCache->options->cachingEnabled = true;
    $siteUri = createSiteUri(uri: 'cache-id-only');
    $plugin->generateCache->save(createOutput(), $siteUri);
    $refreshData = new RefreshDataModel();
    $refreshData->addCacheId((int)CacheRecord::find()->select('id')->where($siteUri->toArray())->scalar());
    $clears = 0;
    $refreshedUris = [];
    $clearHandler = function() use (&$clears) {
        $clears++;
    };
    $refreshHandler = function(RefreshCacheEvent $event) use (&$refreshedUris) {
        $refreshedUris = array_map(fn($siteUri) => $siteUri->uri, $event->siteUris);
        $event->isValid = false;
    };
    $plugin->clearCache->on(ClearCacheService::EVENT_BEFORE_CLEAR_CACHE, $clearHandler);
    $plugin->refreshCache->on(RefreshCacheService::EVENT_BEFORE_REFRESH_CACHE, $refreshHandler);

    try {
        (new RefreshCacheJob(['data' => $refreshData->data]))->execute($plugin->queue);

        expect($clears)->toBe(0)
            ->and($this->purger->purgedSiteUris)->toBe([])
            ->and($refreshedUris)->toBe([$siteUri->uri])
            ->and($plugin->cacheStorage->get($siteUri))->not->toBeNull();
    } finally {
        $plugin->clearCache->off(ClearCacheService::EVENT_BEFORE_CLEAR_CACHE, $clearHandler);
        $plugin->refreshCache->off(RefreshCacheService::EVENT_BEFORE_REFRESH_CACHE, $refreshHandler);
        $plugin->settings->refreshMode = $previousRefreshMode;
    }
});

test('Changed elements’ own pages are sorted by site ID and URI', function() {
    $plugin = Blitz::$plugin;
    $plugin->cacheStorage->deleteAll();
    $plugin->flushCache->flushAll(true);
    $suffix = bin2hex(random_bytes(4));
    $lastEntry = createEntry(params: ['slug' => 'z-' . $suffix]);
    $firstEntry = createEntry(params: ['slug' => 'a-' . $suffix]);
    $siteIds = Craft::$app->getSites()->getAllSiteIds();
    sort($siteIds);
    expect($siteIds)->toHaveCount(2);

    // Put the later site first and create entries in reverse URI order.
    $refreshData = new RefreshDataModel();
    $refreshData->addElementId(Entry::class, $lastEntry->id, [$siteIds[1]]);
    $refreshData->addElementId(Entry::class, $firstEntry->id, [$siteIds[0]]);
    $refreshData->addElementId(Entry::class, $lastEntry->id, [$siteIds[0]]);
    $refreshData->addElementId(Entry::class, $firstEntry->id, [$siteIds[1]]);

    $refreshedPages = [];
    $handler = function(RefreshCacheEvent $event) use (&$refreshedPages) {
        $refreshedPages = array_map(fn(SiteUriModel $siteUri) => [(int)$siteUri->siteId, $siteUri->uri], $event->siteUris);
        $event->isValid = false;
    };
    $plugin->refreshCache->on(RefreshCacheService::EVENT_BEFORE_REFRESH_CACHE, $handler);

    try {
        (new RefreshCacheJob(['data' => $refreshData->data]))->execute($plugin->queue);

        expect($refreshedPages)->toBe([
            [$siteIds[0], $firstEntry->uri],
            [$siteIds[0], $lastEntry->uri],
            [$siteIds[1], $firstEntry->uri],
            [$siteIds[1], $lastEntry->uri],
        ]);
    } finally {
        $plugin->refreshCache->off(RefreshCacheService::EVENT_BEFORE_REFRESH_CACHE, $handler);
    }
});
