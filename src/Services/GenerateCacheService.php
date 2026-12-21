<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\ActiveRecord;
use craft\elements\db\ElementQuery;
use craft\elements\Entry;
use craft\events\CancelableEvent;
use craft\events\EagerLoadElementsEvent;
use craft\events\PopulateElementEvent;
use craft\events\TemplateEvent;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\Section;
use craft\records\Element as ElementRecord;
use craft\records\Section as SectionRecord;
use craft\services\Elements;
use craft\web\View;
use PutYourLightsOn\Blitz\Blitz;
use PutYourLightsOn\Blitz\Drivers\Storage\FileStorage;
use PutYourLightsOn\Blitz\Events\SaveCacheEvent;
use PutYourLightsOn\Blitz\Helpers\BacktraceHelper;
use PutYourLightsOn\Blitz\Helpers\ElementQueryHelper;
use PutYourLightsOn\Blitz\Helpers\ElementTypeHelper;
use PutYourLightsOn\Blitz\Helpers\SiteUriHelper;
use PutYourLightsOn\Blitz\Models\BaseDataModel;
use PutYourLightsOn\Blitz\Models\CacheOptionsModel;
use PutYourLightsOn\Blitz\Models\GenerateDataModel;
use PutYourLightsOn\Blitz\Models\SettingsModel;
use PutYourLightsOn\Blitz\Models\SiteUriModel;
use PutYourLightsOn\Blitz\Records\CacheRecord;
use PutYourLightsOn\Blitz\Records\ElementCacheRecord;
use PutYourLightsOn\Blitz\Records\ElementQueryAttributeRecord;
use PutYourLightsOn\Blitz\Records\ElementQueryCacheRecord;
use PutYourLightsOn\Blitz\Records\ElementQueryRecord;
use PutYourLightsOn\Blitz\Records\ElementQuerySiteRecord;
use PutYourLightsOn\Blitz\Records\ElementQuerySourceRecord;
use PutYourLightsOn\Blitz\Records\IncludeRecord;
use PutYourLightsOn\Blitz\Records\SsiIncludeCacheRecord;
use yii\base\Event;
use yii\db\Exception;
use yii\log\Logger;

class GenerateCacheService extends Component
{
    /**
     * @event RefreshCacheEvent
     */
    public const EVENT_BEFORE_SAVE_CACHE = 'beforeSaveCache';

    /**
     * @event RefreshCacheEvent
     */
    public const EVENT_AFTER_SAVE_CACHE = 'afterSaveCache';

    /**
     * @const string
     */
    public const MUTEX_LOCK_NAME_CACHE_RECORDS = 'blitz:cacheRecords';

    /**
     * @const string
     */
    public const MUTEX_LOCK_NAME_ELEMENT_QUERY_RECORDS = 'blitz:elementQueryRecords';

    /**
     * @const string
     */
    public const MUTEX_LOCK_NAME_INCLUDE_RECORDS = 'blitz:includeRecords';

    /**
     * @var GenerateDataModel
     */
    public GenerateDataModel $generateData;

    /**
     * @var CacheOptionsModel
     */
    public CacheOptionsModel $options;

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        $this->reset();
    }

    /**
     * Resets the component, so it can be used multiple times in the same request.
     */
    public function reset(): void
    {
        $this->generateData = new GenerateDataModel();
        $this->options = new CacheOptionsModel();

        // Set default attributes from the plugin settings
        $this->options->setAttributes(Blitz::$plugin->settings->getAttributes(), false);
    }

    /**
     * Registers element prepare events.
     */
    public function registerElementPrepareEvents(): void
    {
        Event::on(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT,
            function(PopulateElementEvent $event) {
                if (Craft::$app->getResponse()->getIsOk() && $this->shouldTrackElementsOfType($event->element::class)) {
                    $this->addElement($event->element);
                }
            }
        );

        /**
         * Track eager-loaded elements, including disabled elements, from the mapping target.
         * https://github.com/putyourlightson/craft-blitz/issues/555
         *
         * @see Elements::_eagerLoadElementsInternal()
         */
        Event::on(Elements::class, Elements::EVENT_BEFORE_EAGER_LOAD_ELEMENTS,
            function(EagerLoadElementsEvent $event) {
                foreach ($event->with as $plan) {
                    // Get the eager-loading map from the source element type
                    /** @var class-string<ElementInterface> $sourceElementType */
                    $sourceElementType = $event->elementType;
                    $map = $sourceElementType::eagerLoadingMap($event->elements, $plan->handle);

                    if (is_array($map)) {
                        /** @var class-string<ElementInterface>|null $targetElementType */
                        $targetElementType = $map['elementType'] ?? null;
                        if ($targetElementType && $this->shouldTrackElementsOfType($targetElementType)) {
                            $targetElementIds = [];
                            foreach ($map['map'] as $mapping) {
                                $targetElementIds[] = $mapping['target'];
                            }

                            // Query for the element IDs of the target elements using the provided criteria, which also helps avoid including archived or deleted elements.
                            $query = $targetElementType::find();
                            $criteria = array_merge(
                                $map['criteria'] ?? [],
                                $plan->criteria
                            );
                            Craft::configure($query, $criteria);
                            if (!$query->siteId) {
                                $siteIds = [];
                                foreach ($event->elements as $element) {
                                    if (!in_array($element->siteId, $siteIds, true)) {
                                        $siteIds[] = $element->siteId;
                                    }
                                }
                                $query->siteId($siteIds);
                            }

                            // Fetch rows rather than elements, to avoid hydrating each target element.
                            $rows = $query->id($targetElementIds)
                                ->status(null)
                                ->offset(null)
                                ->limit(null)
                                ->asArray()
                                // Keep `select` after `asArray` so PHPStan can resolve the element-query methods
                                ->select(['elements.id', 'elements_sites.siteId'])
                                ->all();

                            foreach ($rows as $row) {
                                $elementId = $row['id'];
                                $siteId = $row['siteId'];
                                $this->generateData->addElementId($elementId, $siteId);
                            }
                        }
                    }
                }
            }
        );

        /**
         * Track elements passed to templates as variables or preloaded singles.
         *
         * @see Elements::eagerLoadElements()
         */
        Event::on(View::class, View::EVENT_AFTER_RENDER_TEMPLATE,
            function(TemplateEvent $event) {
                if (Craft::$app->getResponse()->getIsOk()) {
                    $variables = $event->variables;

                    if (Craft::$app->getConfig()->getGeneral()->preloadSingles) {
                        $singles = Craft::$app->getEntries()->getSectionsByType(Section::TYPE_SINGLE);
                        $handles = array_map(fn(Section $section) => $section->handle, $singles);
                        $variables += Craft::$app->getEntries()->getSingleEntriesByHandle($handles);
                    }

                    foreach ($variables as $variable) {
                        if ($variable instanceof Element) {
                            $this->addElement($variable);
                        }
                    }
                }
            }
        );

        Event::on(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE,
            function(CancelableEvent $event) {
                if (Craft::$app->getResponse()->getIsOk()) {
                    /** @var ElementQuery $elementQuery */
                    $elementQuery = $event->sender;

                    $this->addElementQuery($elementQuery);
                }
            }
        );
    }

    /**
     * Adds an element to be cached.
     */
    public function addElement(ElementInterface $element): void
    {
        if (!$this->shouldTrackElementsOfType($element::class)) {
            return;
        }

        $this->generateData->addElement($element);
    }

    /**
     * Adds an element query to be cached.
     */
    public function addElementQuery(ElementQuery $elementQuery): void
    {
        if (!$this->shouldTrackElementQueriesOfType($elementQuery->elementType)) {
            return;
        }

        // Don’t proceed if the element query is a clone
        if (ElementQueryHelper::isClone($elementQuery)) {
            return;
        }

        // Don’t proceed if the query has numeric element IDs, but add them in case this is a nested or relation field query so that disabled elements will trigger a refresh whenever enabled. Required from Craft 5.3.0.
        // https://github.com/putyourlightson/craft-blitz/issues/555
        $numericElementIds = ElementQueryHelper::getNumericElementIds($elementQuery);
        if (!empty($numericElementIds)) {
            $this->addQueryElementIds($elementQuery, $numericElementIds);

            return;
        }

        // Don’t proceed if this is a relation field query, but add related element IDs with all statuses so that disabled elements will trigger a refresh whenever enabled.
        // https://github.com/putyourlightson/craft-blitz/issues/555
        if (ElementQueryHelper::isRelationFieldQuery($elementQuery)) {
            $this->addQueryElementIds($elementQuery, ElementQueryHelper::getRelatedElementIds($elementQuery));

            return;
        }

        // Don’t proceed if this is an eager-loaded relation field query
        if (ElementQueryHelper::isEagerLoadedRelationFieldQuery($elementQuery)) {
            return;
        }

        // Don’t proceed if the query has fixed IDs or slugs
        if (ElementQueryHelper::hasFixedIdsOrSlugs($elementQuery)) {
            return;
        }

        // Don’t proceed if the query contains an expression criteria
        if (ElementQueryHelper::containsExpressionCriteria($elementQuery)) {
            return;
        }

        // Don’t proceed if the order is random
        if (ElementQueryHelper::isOrderByRandom($elementQuery)) {
            return;
        }

        // Don’t proceed if this is a draft or revision query
        if (ElementQueryHelper::isDraftOrRevisionQuery($elementQuery)) {
            return;
        }

        // Don’t proceed if this is an entry query for “single” sections
        if (ElementQueryHelper::isEntryQueryForSingleSections($elementQuery)) {
            return;
        }

        // Don’t proceed if this is a nested entry query
        if (ElementQueryHelper::isNestedEntryQuery($elementQuery)) {
            return;
        }

        // Don’t proceed if this is an asset query with a filename
        if (ElementQueryHelper::isAssetQueryWithFilename($elementQuery)) {
            return;
        }

        $this->saveElementQuery($elementQuery);
    }

    /**
     * Adds an SSI include.
     */
    public function addSsiInclude(int $includeId): void
    {
        // Don’t proceed if element query caching is disabled
        if (Blitz::$plugin->settings->cachingEnabled === false) {
            return;
        }

        $this->generateData->addSsiIncludes($includeId);
    }

    /**
     * Saves an element query.
     */
    public function saveElementQuery(ElementQuery $elementQuery): void
    {
        $params = ElementQueryHelper::getUniqueElementQueryParams($elementQuery);
        $encodedParams = Json::encode($params);
        $index = $this->createUniqueIndex($elementQuery->elementType . $encodedParams);

        // Require a mutex for the element query index to avoid doing the same operation multiple times
        $mutex = Craft::$app->getMutex();
        $lockName = self::MUTEX_LOCK_NAME_ELEMENT_QUERY_RECORDS . ':' . $index;

        if (!$mutex->acquire($lockName, Blitz::$plugin->settings->mutexTimeout)) {
            return;
        }

        $db = Craft::$app->getDb();

        // Use the primary connection when fetching the record
        $queryId = $db->usePrimary(fn() => ElementQueryRecord::find()
            ->select(['id'])
            ->where(['index' => $index])
            ->scalar()
        );

        if (!$queryId) {
            try {
                [$template, $code] = BacktraceHelper::getOriginTemplateCode();

                // Use DB connection, so we can exclude audit columns when inserting
                $db->createCommand()
                    ->insert(
                        ElementQueryRecord::tableName(),
                        [
                            'index' => $index,
                            'type' => $elementQuery->elementType,
                            'params' => $encodedParams,
                            'template' => $template,
                            'code' => $code,
                            'backtrace' => App::backtrace(),
                        ],
                    )
                    ->execute();

                $queryId = (int)$db->getLastInsertID();

                $this->saveElementQuerySites($elementQuery, $queryId);
                $this->saveElementQuerySources($elementQuery, $queryId);
                $this->saveElementQueryAttributes($elementQuery, $queryId);
            } catch (Exception $exception) {
                Blitz::$plugin->log($exception->getMessage(), [], Logger::LEVEL_ERROR);
            }
        }

        if ($queryId) {
            $this->generateData->addElementQuery($queryId, $elementQuery->elementType, $params);
        }

        $mutex->release($lockName);
    }

    /**
     * Saves an element query's sites.
     */
    public function saveElementQuerySites(ElementQuery $elementQuery, int $queryId): void
    {
        $siteIds = $elementQuery->siteId;

        if (in_array('dateUpdated', ElementQueryHelper::getElementQueryAttributes($elementQuery), true)) {
            $siteIds = BaseDataModel::SITE_ID_ANY;
        } elseif (!$siteIds) {
            $siteIds = Craft::$app->getSites()->getCurrentSite()->id;
        }

        $siteIds = (array)$siteIds;
        foreach ($siteIds as $siteId) {
            if (!is_numeric($siteId)) {
                $siteIds = [BaseDataModel::SITE_ID_ANY];
                break;
            }
        }

        $siteIds = array_unique(array_map('intval', $siteIds));
        $this->batchInsertQueries(
            $queryId,
            $siteIds,
            ElementQuerySiteRecord::tableName(),
            'siteId',
        );
    }

    /**
     * Saves an element query's sources.
     */
    public function saveElementQuerySources(ElementQuery $elementQuery, int $queryId): void
    {
        $sourceIdAttribute = ElementTypeHelper::getSourceIdAttribute($elementQuery->elementType);
        $sourceIds = $sourceIdAttribute ? $elementQuery->{$sourceIdAttribute} : null;

        if (empty($sourceIds)) {
            // Get the source ID from the structure, if one is set.
            if ($elementQuery->elementType === Entry::class && $elementQuery->structureId !== null) {
                $sourceIds = $this->getSourceIdsFromStructureId($elementQuery->structureId);
            }

            if (empty($sourceIds)) {
                return;
            }
        }

        // Normalize source IDs
        $sourceIds = ElementQueryHelper::getNormalizedElementQueryIdParam($sourceIds);

        // Convert to an array
        if (!is_array($sourceIds)) {
            $sourceIds = [$sourceIds];
        }

        foreach ($sourceIds as $sourceId) {
            // Stop if a string is encountered
            if (is_string($sourceId)) {
                return;
            }
        }

        $this->batchInsertQueries(
            $queryId,
            $sourceIds,
            ElementQuerySourceRecord::tableName(),
            'sourceId',
        );
    }

    /**
     * Saves an element query’s attributes.
     */
    public function saveElementQueryAttributes(ElementQuery $elementQuery, int $queryId): void
    {
        $attributes = ElementQueryHelper::getElementQueryAttributes($elementQuery);

        $this->batchInsertQueries(
            $queryId,
            $attributes,
            ElementQueryAttributeRecord::tableName(),
            'attribute',
        );
    }

    /**
     * Saves an include.
     */
    public function saveInclude(int $siteId, string $template, array $params): ?array
    {
        $params = json_encode($params);
        $index = $this->createUniqueIndex($siteId . $template . $params);

        // Require a mutex to avoid doing the same operation multiple times
        $mutex = Craft::$app->getMutex();
        $lockName = self::MUTEX_LOCK_NAME_INCLUDE_RECORDS . ':' . $index;

        if (!$mutex->acquire($lockName, Blitz::$plugin->settings->mutexTimeout)) {
            return null;
        }

        $db = Craft::$app->getDb();

        // Use the primary connection when fetching the record
        $includeId = $db->usePrimary(fn() => IncludeRecord::find()
            ->select(['id'])
            ->where(['index' => $index])
            ->scalar()
        );

        if (!$includeId) {
            try {
                // Use DB connection, so we can exclude audit columns when inserting
                $db->createCommand()
                    ->insert(
                        IncludeRecord::tableName(),
                        [
                            'index' => $index,
                            'siteId' => $siteId,
                            'template' => $template,
                            'params' => $params,
                        ],
                    )
                    ->execute();

                $includeId = $db->getLastInsertID();
            } catch (Exception $exception) {
                Blitz::$plugin->log($exception->getMessage(), [], Logger::LEVEL_ERROR);
            }
        }

        $mutex->release($lockName);

        return $includeId ? [$includeId, $index] : null;
    }

    /**
     * Saves the content for a site URI to the cache.
     */
    public function save(string $content, SiteUriModel $siteUri): ?string
    {
        if ($this->options->cachingEnabled === false) {
            return null;
        }

        $storage = Blitz::$plugin->cacheStorage;
        if ($storage instanceof FileStorage && $storage->getFilePaths($siteUri) === []) {
            return null;
        }

        // Don’t cache if the output contains any transform generation URLs
        // https://github.com/putyourlightson/craft-blitz/issues/125
        if (StringHelper::contains(stripslashes($content), 'assets/generate-transform')) {
            Blitz::$plugin->debug('Page not cached because it contains transform generation URLs. Consider setting the `generateTransformsBeforePageLoad` general config setting to `true` to fix this.', [], $siteUri->getUrl());

            return null;
        }

        $mutex = Craft::$app->getMutex();
        $lockName = self::MUTEX_LOCK_NAME_CACHE_RECORDS;

        if (!$mutex->acquire($lockName, Blitz::$plugin->settings->mutexTimeout)) {
            Blitz::$plugin->debug('Page not cached because a `{lockName}` mutex could not be acquired.', [
                'lockName' => $lockName,
            ], $siteUri->getUrl());

            return null;
        }

        $db = Craft::$app->getDb();

        $uriHash = SiteUriHelper::getSiteUriHash($siteUri->siteId, $siteUri->uri);
        $cacheValue = $siteUri->toArray();
        $cacheValue['uriHash'] = $uriHash;

        // Delete cache records so we get a fresh cache.
        CacheRecord::deleteAll(['uriHash' => $uriHash]);

        // Don’t paginate URIs that are already paginated.
        $paginate = SiteUriHelper::isPaginatedUri($siteUri->uri) ? null : $this->options->paginate;

        $cacheValue = array_merge($cacheValue, [
            'paginate' => $paginate,
            'dateCached' => Db::prepareDateForDb('now'),
            'expiryDate' => Db::prepareDateForDb($this->options->expiryDate),
        ]);

        $db->createCommand()
            ->insert(
                CacheRecord::tableName(),
                $cacheValue
            )
            ->execute();

        $cacheId = (int)$db->getLastInsertID();

        $this->batchInsertElementCaches($cacheId);

        $this->batchInsertCaches(
            $cacheId,
            $this->generateData->getElementQueryIds(),
            ElementQueryRecord::tableName(),
            ElementQueryCacheRecord::tableName(),
            'queryId',
        );

        $this->batchInsertCaches(
            $cacheId,
            $this->generateData->getSsiIncludeIds(),
            IncludeRecord::tableName(),
            SsiIncludeCacheRecord::tableName(),
            'includeId',
        );

        // Save cache tags
        if (!empty($this->options->tags)) {
            Blitz::$plugin->cacheTags->saveTags($this->options->tags, $cacheId);
        }

        $content = $this->appendCachedByComment($content, $siteUri);

        $duration = $this->options->getCacheDuration();

        // Disallow encoding for cached includes and pages with includes
        $allowEncoding = !Blitz::$plugin->cacheRequest->getIsCachedInclude()
            && !$this->generateData->getHasIncludes();

        $this->saveOutput($content, $siteUri, $duration, $allowEncoding);

        $this->reset();

        $mutex->release($lockName);

        return $content;
    }

    /**
     * Saves the output for a site URI.
     */
    public function saveOutput(string $output, SiteUriModel $siteUri, int $duration = null, bool $allowEncoding = true): void
    {
        $event = new SaveCacheEvent([
            'output' => $output,
            'siteUri' => $siteUri,
            'duration' => $duration,
            'allowEncoding' => $allowEncoding,
        ]);
        $this->trigger(self::EVENT_BEFORE_SAVE_CACHE, $event);

        if (!$event->isValid) {
            Blitz::$plugin->debug('Page not cached because the `{event}` event is not valid.', [
                'event' => self::EVENT_BEFORE_SAVE_CACHE,
            ], $siteUri->getUrl());

            return;
        }

        Blitz::$plugin->cacheStorage->save($event->output, $event->siteUri, $event->duration, $event->allowEncoding);

        if ($this->hasEventHandlers(self::EVENT_AFTER_SAVE_CACHE)) {
            $this->trigger(self::EVENT_AFTER_SAVE_CACHE, $event);
        }
    }

    /**
     * Appends a “cached by” comment.
     */
    private function appendCachedByComment(string $content, SiteUriModel $siteUri): string
    {
        if (Blitz::$plugin->cacheRequest->shouldAppendComments(SettingsModel::OUTPUT_COMMENTS_CACHED, $siteUri)) {
            $content .= '<!-- Cached by Blitz on ' . date('c') . ' -->';
        }

        return $content;
    }

    /**
     * Returns whether elements of a given type should be tracked.
     */
    private function shouldTrackElementsOfType(string $elementType): bool
    {
        // Don’t proceed if element tracking is disabled
        if (!Blitz::$plugin->settings->trackElements || !$this->options->trackElements) {
            return false;
        }

        // Don’t proceed if not a cacheable element type
        if (!ElementTypeHelper::getIsCacheableElementType($elementType)) {
            return false;
        }

        return true;
    }

    /**
     * Returns whether element queries of a given type should be tracked.
     */
    private function shouldTrackElementQueriesOfType(string $elementType): bool
    {
        // Don’t proceed if element query tracking is disabled
        if (!Blitz::$plugin->settings->trackElementQueries || !$this->options->trackElementQueries) {
            return false;
        }

        // Don’t proceed if not a cacheable element type
        if (!ElementTypeHelper::getIsCacheableElementType($elementType)) {
            return false;
        }

        return true;
    }

    /**
     * Returns the source IDs associated with a structure ID.
     */
    private function getSourceIdsFromStructureId(int $structureId): array
    {
        return SectionRecord::find()
            ->select(['id'])
            ->where(['structureId' => $structureId])
            ->column();
    }

    /**
     * Batch inserts element caches into the database.
     */
    private function batchInsertElementCaches(int $cacheId): void
    {
        $elementIds = $this->generateData->getElementIds();
        if (empty($elementIds)) {
            return;
        }
        $validIds = ElementRecord::find()->select(['id'])->where(['id' => $elementIds])->column();
        $elementSites = $this->generateData->getElementSiteIds();
        $rows = [];
        foreach ($validIds as $elementId) {
            foreach ($elementSites[$elementId] as $siteId) {
                $rows[] = [$cacheId, $elementId, $siteId];
            }
        }

        foreach (array_chunk($rows, Blitz::$plugin->settings->batchInsertSize) as $chunk) {
            try {
                Craft::$app->getDb()->createCommand()
                    ->batchInsert(ElementCacheRecord::tableName(), ['cacheId', 'elementId', 'siteId'], $chunk)
                    ->execute();
            } catch (Exception $exception) {
                Blitz::$plugin->log($exception->getMessage(), [], Logger::LEVEL_ERROR);
            }
        }
    }

    /**
     * Keeps disabled and not-yet-created variants as dependencies without assuming the page's site.
     *
     * @since 5.13.0
     */
    private function addQueryElementIds(ElementQuery $query, array $elementIds): void
    {
        $sites = $query->siteId;
        if (!$sites) {
            $sites = Craft::$app->getSites()->getCurrentSite()->id;
        }
        if ($sites === '*') {
            $sites = Craft::$app->getSites()->getAllSiteIds();
        }
        $sites = (array)$sites;
        foreach ($sites as $siteId) {
            if (!is_numeric($siteId)) {
                $this->generateData->addElementIds($elementIds);
                return;
            }
        }
        foreach ($sites as $siteId) {
            $this->generateData->addElementIds($elementIds, (int)$siteId);
        }
    }

    /**
     * Batch inserts cache values into the database.
     */
    private function batchInsertCaches(int $cacheId, array $ids, string $checkTable, string $insertTable, string $columnName, array $extraColumnValues = null, string $extraColumnName = null): void
    {
        if (empty($ids)) {
            return;
        }

        // Get valid IDs by selecting only records with existing IDs
        $validIds = ActiveRecord::find()
            ->from([$checkTable])
            ->select(['id'])
            ->where(['id' => $ids])
            ->column();

        $values = [];
        foreach ($validIds as $id) {
            if ($extraColumnValues === null) {
                $values[] = [$cacheId, $id];
            } elseif (isset($extraColumnValues[$id])) {
                foreach ($extraColumnValues[$id] as $extraValue) {
                    $values[] = [$cacheId, $id, $extraValue];
                }
            }
        }
        $chunks = array_chunk($values, Blitz::$plugin->settings->batchInsertSize);

        $columns = ['cacheId', $columnName];
        if ($extraColumnName !== null) {
            $columns[] = $extraColumnName;
        }

        try {
            foreach ($chunks as $chunk) {
                Craft::$app->getDb()->createCommand()
                    ->batchInsert(
                        $insertTable,
                        $columns,
                        $chunk,
                    )
                    ->execute();
            }
        } catch (Exception $exception) {
            Blitz::$plugin->log($exception->getMessage(), [], Logger::LEVEL_ERROR);
        }
    }

    /**
     * Batch inserts query values into the database.
     */
    private function batchInsertQueries(int $queryId, array $ids, string $insertTable, string $columnName): void
    {
        $values = [];
        foreach ($ids as $id) {
            $values[] = [$queryId, $id];
        }
        $chunks = array_chunk($values, Blitz::$plugin->settings->batchInsertSize);

        $columns = ['queryId', $columnName];

        try {
            foreach ($chunks as $chunk) {
                Craft::$app->getDb()->createCommand()
                    ->batchInsert(
                        $insertTable,
                        $columns,
                        $chunk,
                    )
                    ->execute();
            }
        } catch (Exception $exception) {
            Blitz::$plugin->log($exception->getMessage(), [], Logger::LEVEL_ERROR);
        }
    }

    /**
     * Creates a unique index for quicker indexing and less storage.
     */
    private function createUniqueIndex(string $value): string
    {
        return sprintf('%u', crc32($value));
    }
}
