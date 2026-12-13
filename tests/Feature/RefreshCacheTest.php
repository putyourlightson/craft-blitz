<?php

/**
 * Tests the tracking of changes to elements and the resulting element cache IDs and element query type records.
 */

use craft\elements\Asset;
use craft\elements\Entry;
use craft\events\ElementEvent;
use craft\helpers\StringHelper;
use craft\services\Elements;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\helpers\RefreshCacheHelper;
use putyourlightson\blitz\helpers\SiteUriHelper;
use putyourlightson\blitz\models\RefreshDataModel;
use putyourlightson\blitz\records\CacheRecord;
use putyourlightson\blitz\records\ElementQueryRecord;
use putyourlightson\blitz\records\ElementQuerySourceRecord;
use putyourlightson\blitz\services\CacheRequestService;
use yii\base\Event;

beforeEach(function() {
    Blitz::$plugin->cacheStorage->deleteAll();
    Blitz::$plugin->flushCache->flushAll(true);
    Blitz::$plugin->generateCache->options->cachingEnabled = true;
    Blitz::$plugin->refreshCache->reset();
    Blitz::$plugin->settings->refreshCacheWhenElementSavedUnchanged = false;
    Blitz::$plugin->settings->refreshCacheWhenElementSavedNotLive = false;
});

test('Element is not tracked when it is unchanged', function() {
    $entry = createEntry();
    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toNotBeTracked();
});

test('Element is tracked when `refreshCacheWhenElementSavedUnchanged` is `true` and it is unchanged', function() {
    $entry = createEntry();
    Blitz::$plugin->settings->refreshCacheWhenElementSavedUnchanged = true;
    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toBeTracked();
});

test('Element is not tracked when disabled and its attribute is changed', function() {
    $entry = createEntry(enabled: false);
    $entry->title = 'Title123';
    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toNotBeTracked();
});

test('Element is tracked when disabled and `refreshCacheWhenElementSavedNotLive` is `true` and its attribute is changed', function() {
    $entry = createEntry(enabled: false);
    Blitz::$plugin->settings->refreshCacheWhenElementSavedNotLive = true;
    $entry->title = 'Title123';
    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toBeTracked('attributes', ['title']);
});

test('Element is tracked when its status is changed', function() {
    $entry = createEntry();
    $entry->enabled = false;
    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toBeTracked();
});

test('Element is tracked when its status for another site is changed', function() {
    $entry = createEntry();
    $entry->setEnabledForSite([
        2 => false,
    ]);
    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toBeTracked();
});

test('Element is tracked when it expires', function() {
    $entry = createEntry();
    $entry->expiryDate = new DateTime('20010101');
    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toBeTracked();
});

test('Element is tracked when it is deleted', function() {
    $entry = createEntry();
    Craft::$app->getElements()->deleteElement($entry);

    expect($entry)
        ->toBeTracked();
});

test('Element is tracked when its attribute is changed', function() {
    $entry = createEntry();
    $entry->title = 'Title123';
    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toBeTracked(
            changedBy: 'attributes',
            changedAttributes: ['title'],
        );
});

test('Element is tracked when its slug or URI changes without being marked dirty', function(string $attribute) {
    $entry = createEntry();
    $entry->$attribute = 'updated-' . $entry->$attribute;

    expect($entry->getDirtyAttributes())
        ->not->toContain($attribute);

    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toBeTracked('attributes', [$attribute]);
})->with(['slug', 'uri']);

test('Queued URI updates track the element and its old cached page', function() {
    $entry = createEntry();
    $oldUri = $entry->uri;
    Blitz::$plugin->generateCache->addElement($entry);
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri($entry->siteId, $oldUri));
    Blitz::$plugin->refreshCache->reset();

    // Reload the element as Craft’s queue job does, without dirty attributes.
    $entry = Entry::find()->id($entry->id)->siteId($entry->siteId)->one();
    $newUri = 'updated-' . $oldUri;
    $handler = function(ElementEvent $event) use ($entry, $newUri) {
        if ($event->element === $entry) {
            $event->element->uri = $newUri;
            $event->handled = true;
        }
    };
    Event::on(Elements::class, Elements::EVENT_SET_ELEMENT_URI, $handler);

    try {
        Craft::$app->getElements()->updateElementSlugAndUri($entry, false, false);
    } finally {
        Event::off(Elements::class, Elements::EVENT_SET_ELEMENT_URI, $handler);
    }

    expect($entry)
        ->toBeTracked('attributes', ['uri'])
        ->and($entry->getDirtyAttributes())
        ->not->toContain('uri')
        ->and(RefreshCacheHelper::getElementCacheIds(Entry::class, Blitz::$plugin->refreshCache->refreshData))
        ->toHaveCount(1)
        ->and(SiteUriHelper::getElementSiteUris([$entry->id], [$entry->siteId])[0]->uri)
        ->toBe($newUri);
});

test('Element is tracked when its field is changed', function() {
    $entry = createEntry();
    $entry->setFieldValue('plainText', 'Text123');
    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toBeTracked(
            changedBy: 'fields',
            changedFields: ['plainText'],
        );
});

test('Element is tracked when its attribute and field are changed', function() {
    $entry = createEntry();
    $entry->title = 'Title123';
    $entry->setFieldValue('plainText', 'Text123');
    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toBeTracked(
            changedBy: 'attributes',
            changedAttributes: ['title'],
            changedFields: ['plainText'],
        );
});

test('Element is tracked when its status and attribute and field are changed', function() {
    $entry = createEntry();
    $entry->enabled = false;
    $entry->title = 'Title123';
    $entry->setFieldValue('plainText', 'Text123');
    Blitz::$plugin->refreshCache->addElement($entry);

    expect($entry)
        ->toBeTracked(
            changedAttributes: ['title'],
            changedFields: ['plainText'],
        );
});

test('Asset is tracked when its file is replaced', function() {
    $asset = createAsset();
    $asset->scenario = Asset::SCENARIO_REPLACE;
    Blitz::$plugin->refreshCache->addElement($asset);

    expect($asset)
        ->toBeChangedByFile();
});

test('Asset is tracked when its filename is changed', function() {
    $asset = createAsset();
    $asset->newFilename = 'new-filename-' . StringHelper::randomString() . '.jpg';
    Craft::$app->getElements()->saveElement($asset);
    Blitz::$plugin->refreshCache->addElement($asset);

    expect($asset)
        ->toBeChangedByFile();
});

test('Asset is tracked when it is moved between folders', function() {
    $asset = createAsset();
    // Must be a valid folder ID
    $asset->newFolderId = 6;
    Craft::$app->getElements()->saveElement($asset);
    Blitz::$plugin->refreshCache->addElement($asset);

    expect($asset)
        ->toBeChangedByFile();
});

test('Asset is tracked when its focal point is changed', function() {
    $asset = createAsset();
    $asset->setFocalPoint([
        'x' => 101,
        'y' => 102,
    ]);
    Blitz::$plugin->refreshCache->addElement($asset);

    expect($asset)
        ->toBeChangedByFile();
});

test('Element expiry date record is saved when an entry has a future post date', function() {
    $entry = createEntry();
    $entry->postDate = (new DateTime('now'))->add(new DateInterval('P2D'));
    Blitz::$plugin->refreshCache->addElementExpiryDates($entry);

    expect($entry)
        ->toExpireOn($entry->postDate);
});

test('Element expiry date record is saved when an entry has a future expiry date', function() {
    $entry = createEntry();
    $entry->expiryDate = (new DateTime('now'))->add(new DateInterval('P2D'));
    Blitz::$plugin->refreshCache->addElementExpiryDates($entry);

    expect($entry)
        ->toExpireOn($entry->expiryDate);
});

test('Element cache IDs are returned when an entry is changed', function() {
    $entry = createEntry();
    Blitz::$plugin->generateCache->addElement($entry);
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());
    $refreshData = RefreshDataModel::createFromElement($entry);

    expect(RefreshCacheHelper::getElementCacheIds(Entry::class, $refreshData))
        ->toHaveCount(1);
});

test('Element cache IDs are returned when an entry is changed by attributes', function() {
    $entry = createEntry();
    Blitz::$plugin->generateCache->addElement($entry);
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());
    $refreshData = RefreshDataModel::createFromElement($entry);
    $refreshData->addChangedAttribute($entry, 'title');
    $refreshData->addIsChangedByAttributes($entry, true);

    expect(RefreshCacheHelper::getElementCacheIds(Entry::class, $refreshData))
        ->toHaveCount(1);
});

test('Element cache IDs are not returned when an entry is changed by custom fields', function() {
    $entry = createEntry();
    Blitz::$plugin->generateCache->addElement($entry);
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());
    $refreshData = RefreshDataModel::createFromElement($entry);
    $refreshData->addChangedFieldHandle($entry, 'plainText');
    $refreshData->addIsChangedByFields($entry, true);

    expect(RefreshCacheHelper::getElementCacheIds(Entry::class, $refreshData))
        ->toBeEmpty();
});

test('Element cache IDs are returned when an entry no longer matches a custom field query', function() {
    $value = StringHelper::randomString();
    $entry = createEntry(customFields: ['plainText' => $value]);
    $generateCache = Blitz::$plugin->generateCache;
    $generateCache->registerElementPrepareEvents();

    $query = Entry::find()->sectionId($entry->sectionId)->plainText($value);
    $entries = $query->all();
    expect($entries)->toHaveCount(1);

    // Save the page without accessing the field used to filter its entries.
    $siteUri = createSiteUri();
    $generateCache->save(createOutput(), $siteUri);
    $cacheId = CacheRecord::find()->select('id')->where($siteUri->toArray())->scalar();

    $entry = $entries[0];
    $entry->setFieldValue('plainText', 'excluded');
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    expect((clone $query)->all())->toBeEmpty()
        ->and(Blitz::$plugin->refreshCache->refreshData->getIsChangedByFields(Entry::class, $entry->id))->toBeTrue()
        ->and(RefreshCacheHelper::getElementCacheIds(Entry::class, Blitz::$plugin->refreshCache->refreshData))->toEqual([$cacheId]);
});

test('Element query cache IDs are returned when a disabled entry is changed', function() {
    $entry = createEntry(enabled: false);
    Blitz::$plugin->generateCache->addElementQuery(Entry::find());
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());
    $refreshData = RefreshDataModel::createFromElement($entry);
    $elementQueryRecord = ElementQueryRecord::find()->orderBy(['id' => SORT_DESC])->one();

    expect(RefreshCacheHelper::elementQueryMatches($elementQueryRecord, $refreshData))->toBeTrue()
        ->and(RefreshCacheHelper::getCacheIdsForElementQueryIds([$elementQueryRecord->id]))->toHaveCount(1);
});

test('Element query type records are returned when an entry is changed', function() {
    $entry = createEntry();
    Blitz::$plugin->generateCache->addElementQuery(Entry::find());
    Blitz::$plugin->generateCache->addElementQuery(Entry::find()->sectionId($entry->sectionId));
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());
    $refreshData = RefreshDataModel::createFromElement($entry);

    expect(RefreshCacheHelper::getElementTypeQueryRecords(Entry::class, $refreshData))
        ->toHaveCount(2);
});

test('Element query type records are loaded once when linked to multiple remaining caches', function() {
    $entry = createEntry();
    $generateCache = Blitz::$plugin->generateCache;
    for ($i = 0; $i < 3; $i++) {
        $generateCache->reset();
        $generateCache->options->cachingEnabled = true;
        $generateCache->addElementQuery(Entry::find());
        $generateCache->save(createOutput(), createSiteUri(uri: 'shared-query-' . $i));
    }

    $queryRecord = ElementQueryRecord::find()->innerJoinWith('elementQueryCaches', false)->one();
    $backtrace = str_repeat('backtrace', 800);
    $queryRecord->backtrace = $backtrace;
    $queryRecord->save(false);
    $cacheIds = $queryRecord->getElementQueryCaches()->select('cacheId')->column();
    expect($cacheIds)->toHaveCount(3);

    $refreshData = RefreshDataModel::createFromElement($entry);
    $refreshData->addCacheId((int)$cacheIds[0]);

    // Count models before Yii removes duplicate joined rows from the result.
    $models = [];
    $handler = function(Event $event) use (&$models) {
        $models[] = $event->sender;
    };
    Event::on(ElementQueryRecord::class, ElementQueryRecord::EVENT_INIT, $handler);
    try {
        $records = RefreshCacheHelper::getElementTypeQueryRecords(Entry::class, $refreshData);

        expect($records)->toHaveCount(1)
            ->and($records[0]->id)->toBe($queryRecord->id)
            ->and($records[0]->getOldAttributes())->not->toHaveKey('backtrace')
            ->and(array_filter($models, fn($model) => $model->id !== null))->toHaveCount(1);

        $refreshData->addCacheIds($cacheIds);
        expect(RefreshCacheHelper::getElementTypeQueryRecords(Entry::class, $refreshData))->toBeEmpty()
            ->and(array_filter($models, fn($model) => $model->id !== null))->toHaveCount(1);
    } finally {
        Event::off(ElementQueryRecord::class, ElementQueryRecord::EVENT_INIT, $handler);
    }
});

test('Element query type records without a cache ID are not returned when an entry is changed', function() {
    $entry = createEntry();
    $refreshData = RefreshDataModel::createFromElement($entry);

    // Add a rogue element query (without a cache ID)
    Craft::$app->db->createCommand()->insert(ElementQueryRecord::tableName(), [
        'index' => 1234567890,
        'type' => Entry::class,
        'params' => '[]',
    ])->execute();
    $queryId = Craft::$app->db->getLastInsertID();

    // Add a source ID
    Craft::$app->db->createCommand()->insert(ElementQuerySourceRecord::tableName(), [
        'queryId' => $queryId,
        'sourceId' => $entry->sectionId,
    ])->execute();

    expect(RefreshCacheHelper::getElementTypeQueryRecords(Entry::class, $refreshData))
        ->toBeEmpty();
});

test('Element query type records are returned when an entry is changed by attributes used in the query', function() {
    $entry = createEntry();
    Blitz::$plugin->generateCache->addElementQuery(Entry::find()->title('xyz'));
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());
    $refreshData = RefreshDataModel::createFromElement($entry);
    $refreshData->addChangedAttribute($entry, 'title');
    $refreshData->addIsChangedByAttributes($entry, true);

    expect(RefreshCacheHelper::getElementTypeQueryRecords(Entry::class, $refreshData))
        ->toHaveCount(1);
});

test('Element query type records are not returned when an entry is changed by attributes not used in the query', function() {
    $entry = createEntry();
    Blitz::$plugin->generateCache->addElementQuery(Entry::find()->title('xyz'));
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());
    $refreshData = RefreshDataModel::createFromElement($entry);
    $refreshData->addIsChangedByAttributes($entry, true);

    expect(RefreshCacheHelper::getElementTypeQueryRecords(Entry::class, $refreshData))
        ->toBeEmpty();
});

test('Element query type records are returned when an entry is changed by custom fields used in the query', function() {
    $entry = createEntry();
    Blitz::$plugin->generateCache->addElementQuery(Entry::find()->orderBy(['plainText' => SORT_ASC]));
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());
    $refreshData = RefreshDataModel::createFromElement($entry);
    $refreshData->addChangedFieldHandle($entry, 'plainText');
    $refreshData->addIsChangedByFields($entry, true);

    expect(RefreshCacheHelper::getElementTypeQueryRecords(Entry::class, $refreshData))
        ->toHaveCount(1);
});

test('Element query type records are not returned when an entry is changed by custom fields not used in the query', function() {
    $entry = createEntry();
    Blitz::$plugin->generateCache->addElementQuery(Entry::find()->orderBy(['plainText' => SORT_ASC]));
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());
    $refreshData = RefreshDataModel::createFromElement($entry);
    $refreshData->addIsChangedByFields($entry, true);

    expect(RefreshCacheHelper::getElementTypeQueryRecords(Entry::class, $refreshData))
        ->toBeEmpty();
});

test('Element query type records are returned when an entry is changed with the date updated used in the query', function() {
    $entry = createEntry();
    Blitz::$plugin->generateCache->addElementQuery(Entry::find()->orderBy(['dateUpdated' => SORT_ASC]));
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());
    $refreshData = RefreshDataModel::createFromElement($entry);
    $refreshData->addIsChangedByFields($entry, true);

    expect(RefreshCacheHelper::getElementTypeQueryRecords(Entry::class, $refreshData))
        ->toHaveCount(1);
});

test('Element query type records are deleted when executing them results in an exception', function() {
    Blitz::$plugin->generateCache->addElementQuery(Entry::find()->ancestorOf(999999999999999));

    // Disable tracking of element queries, so it doesn’t mess up our test!
    Blitz::$plugin->generateCache->options->trackElementQueries = false;

    $elementQueryRecord = ElementQueryRecord::find()->one();
    expect(RefreshCacheHelper::elementQueryMatches($elementQueryRecord, new RefreshDataModel()))->toBeFalse()
        ->and(ElementQueryRecord::find()->count())->toBe(0);
});

test('SSI include site URIs are returned for a cached include site URI', function() {
    [$includeId, $index] = Blitz::$plugin->generateCache->saveInclude(1, 't', []);
    Blitz::$plugin->generateCache->addSsiInclude($includeId);
    $siteUri = createSiteUri();
    Blitz::$plugin->generateCache->save(createOutput(), $siteUri);

    $includeUri = CacheRequestService::CACHED_INCLUDE_PREFIX . $index;
    $includeSiteUri = createSiteUri(uri: $includeUri . '?' . Blitz::$plugin->settings->cachedIncludePathParam . '=' . $includeUri);
    $ssiIncludeSiteUris = Blitz::$plugin->refreshCache->getSsiIncludeSiteUris([$includeSiteUri]);

    expect($ssiIncludeSiteUris)
        ->toHaveCount(1)
        ->and($ssiIncludeSiteUris[0]->uri)
        ->toBe($siteUri->uri);
});

test('SSI include site URIs are returned for a legacy cached include site URI', function() {
    [$includeId, $index] = Blitz::$plugin->generateCache->saveInclude(1, 't', []);
    Blitz::$plugin->generateCache->addSsiInclude($includeId);
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());

    $includeSiteUri = createSiteUri(uri: '_includes?action=blitz/include/cached&index=' . $index);

    expect(Blitz::$plugin->refreshCache->getSsiIncludeSiteUris([$includeSiteUri]))
        ->toHaveCount(1);
});

test('SSI include site URIs are not returned for a site URI that is not a cached include', function() {
    [$includeId] = Blitz::$plugin->generateCache->saveInclude(1, 't', []);
    Blitz::$plugin->generateCache->addSsiInclude($includeId);
    Blitz::$plugin->generateCache->save(createOutput(), createSiteUri());

    expect(Blitz::$plugin->refreshCache->getSsiIncludeSiteUris([createSiteUri()]))
        ->toBeEmpty();
});
