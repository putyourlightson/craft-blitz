<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\behaviors\CustomFieldBehavior;
use craft\db\ActiveRecord;
use craft\elements\db\ElementQuery;
use craft\elements\Entry;
use craft\events\CancelableEvent;
use craft\events\EagerLoadElementsEvent;
use craft\events\PopulateElementEvent;
use craft\events\PopulateElementsEvent;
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
use putyourlightson\blitz\behaviors\BlitzCustomFieldBehavior;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\drivers\storage\FileStorage;
use putyourlightson\blitz\events\SaveCacheEvent;
use putyourlightson\blitz\helpers\BacktraceHelper;
use putyourlightson\blitz\helpers\ElementQueryHelper;
use putyourlightson\blitz\helpers\ElementTypeHelper;
use putyourlightson\blitz\helpers\SiteUriHelper;
use putyourlightson\blitz\models\BaseDataModel;
use putyourlightson\blitz\models\CacheOptionsModel;
use putyourlightson\blitz\models\GenerateDataModel;
use putyourlightson\blitz\models\SettingsModel;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\records\CacheRecord;
use putyourlightson\blitz\records\ElementCacheRecord;
use putyourlightson\blitz\records\ElementFieldCacheRecord;
use putyourlightson\blitz\records\ElementQueryAttributeRecord;
use putyourlightson\blitz\records\ElementQueryCacheRecord;
use putyourlightson\blitz\records\ElementQueryFieldRecord;
use putyourlightson\blitz\records\ElementQueryRecord;
use putyourlightson\blitz\records\ElementQuerySiteRecord;
use putyourlightson\blitz\records\ElementQuerySourceRecord;
use putyourlightson\blitz\records\IncludeRecord;
use putyourlightson\blitz\records\SsiIncludeCacheRecord;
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
        /**
         * Both the `EVENT_AFTER_POPULATE_ELEMENT` and `EVENT_AFTER_POPULATE_ELEMENTS`
         * events must be used to ensure that eager-loaded elements and eager-loaded
         * fields are tracked respectively.
         * https://github.com/putyourlightson/craft-blitz/issues/514
         */
        // Track eager-loaded elements
        Event::on(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT,
            function(PopulateElementEvent $event) {
                if (Craft::$app->getResponse()->getIsOk() && $this->shouldTrackElementsOfType($event->element::class)) {
                    $this->addElement($event->element);

                    // Query fields determine whether this element appears, even when the template never accesses them.
                    /** @var ElementQuery $elementQuery */
                    $elementQuery = $event->sender;
                    foreach (ElementQueryHelper::getElementQueryFieldHandles($elementQuery) as $handle) {
                        $this->generateData->addElementTrackField($event->element, $handle);
                    }
                }
            }
        );

        // Track eager-loaded fields
        Event::on(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENTS,
            function(PopulateElementsEvent $event) {
                if (Craft::$app->getResponse()->getIsOk()) {
                    $elementQuery = $event->sender;
                    $planHandles = [];
                    if ($elementQuery->with) {
                        $plans = Craft::$app->getElements()->createEagerLoadingPlans($elementQuery->with);
                        foreach ($plans as $plan) {
                            $planHandles[$plan->handle] = true;
                        }
                    }

                    foreach ($event->elements as $element) {
                        // Add eager-loaded fields since they will be accessed directly on the element
                        $this->addEagerLoadedFields($element, $planHandles);
                    }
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

                            // Fetch rows rather than elements, since populating nested entries without their owners results in extra queries per entry to find their field layouts.
                            $rows = $query->id($targetElementIds)
                                ->status(null)
                                ->offset(null)
                                ->limit(null)
                                ->asArray()
                                // Keep `select` after `asArray` so PHPStan can resolve the element-query methods
                                ->select(['elements.id', 'elements_sites.siteId', 'elements.fieldLayoutId'])
                                ->all();

                            foreach ($rows as $row) {
                                $elementId = $row['id'];
                                $siteId = $row['siteId'];
                                $this->generateData->addElementId($elementId, $siteId);

                                if ($row['fieldLayoutId'] !== null) {
                                    $fieldLayout = Craft::$app->getFields()->getLayoutById($row['fieldLayoutId']);
                                    if ($fieldLayout !== null) {
                                        $this->generateData->addElementIdsTrackField([$elementId], $fieldLayout, $plan->handle, $siteId);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        );

        /**
         * Catch elements injected into rendered templates as variables or preloaded singles,
         * so we can also track fields eager-loaded via `eagerLoadElements()` directly.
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

        // Replace the custom field behavior with our own (only once)
        $customFields = $element->getBehavior('customFields');
        if ($customFields instanceof CustomFieldBehavior) {
            $element->attachBehavior('customFields',
                BlitzCustomFieldBehavior::create($customFields)
            );
        }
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
                $this->saveElementQueryFields($elementQuery, $queryId);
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
     * Saves an element query’s fields.
     */
    public function saveElementQueryFields(ElementQuery $elementQuery, int $queryId): void
    {
        $fieldInstanceUids = ElementQueryHelper::getElementQueryFieldInstanceUids($elementQuery);

        $this->batchInsertQueries(
            $queryId,
            $fieldInstanceUids,
            ElementQueryFieldRecord::tableName(),
            'fieldInstanceUid',
        );
    }

    /**
     * Saves an include.
     */
    public function saveInclude(int $siteId, string $template, array $params, bool $cacheable = true): ?array
    {
        $attributes = [
            'siteId' => $siteId,
            'template' => $template,
            'params' => Json::encode($params),
        ];
        // The prefix lets the request handler check the include type before looking up the index.
        $prefix = $cacheable ? CacheRequestService::CACHED_INDEX_PREFIX : CacheRequestService::DYNAMIC_INDEX_PREFIX;
        $index = $prefix . hash('sha256', Json::encode($attributes));

        // Require a mutex to avoid doing the same operation multiple times
        $mutex = Craft::$app->getMutex();
        $lockName = self::MUTEX_LOCK_NAME_INCLUDE_RECORDS . ':' . $index;

        if (!$mutex->acquire($lockName, Blitz::$plugin->settings->mutexTimeout)) {
            return null;
        }

        try {
            $db = Craft::$app->getDb();

            // Use the primary connection to avoid inserting a duplicate while a replica is behind.
            $include = $db->usePrimary(fn() => IncludeRecord::find()->where(['index' => $index])->one());

            if ($include instanceof IncludeRecord) {
                // Never reuse an index for a different include, even if the digests match.
                if (
                    (int)$include->siteId !== $siteId ||
                    $include->template !== $template ||
                    $include->params !== $attributes['params']
                ) {
                    Blitz::$plugin->log('Include index belongs to a different include.', [], Logger::LEVEL_ERROR);

                    return null;
                }

                return [(int)$include->id, $index];
            }

            // Use DB connection, so we can exclude audit columns when inserting.
            $db->createCommand()
                ->insert(IncludeRecord::tableName(), ['index' => $index] + $attributes)
                ->execute();

            return [(int)$db->getLastInsertID(), $index];
        } catch (Exception $exception) {
            Blitz::$plugin->log($exception->getMessage(), [], Logger::LEVEL_ERROR);

            return null;
        } finally {
            $mutex->release($lockName);
        }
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
     * Adds eager-loaded fields to an element recursively.
     * https://github.com/putyourlightson/craft-blitz/issues/657
     *
     * @param array<string, true> $planHandles
     */
    private function addEagerLoadedFields(ElementInterface $element, array $planHandles): void
    {
        $fieldHandles = array_keys(CustomFieldBehavior::$fieldHandles);

        foreach ($fieldHandles as $handle) {
            if ($element->hasEagerLoadedElements($handle)) {
                $this->generateData->addElementTrackField($element, $handle);
                $eagerLoadedElements = $element->getEagerLoadedElements($handle);

                foreach ($eagerLoadedElements as $eagerLoadedElement) {
                    $this->addEagerLoadedFields($eagerLoadedElement, $planHandles);
                }
            } elseif (isset($planHandles[$handle])) {
                $this->generateData->addElementTrackField($element, $handle);
            }
        }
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
        $fieldSites = $this->generateData->getElementFieldSiteIds();
        $elementRows = [];
        $fieldRows = [];
        foreach ($validIds as $elementId) {
            $sites = array_fill_keys($elementSites[$elementId], true);
            foreach ($fieldSites[$elementId] ?? [] as $field => $siteIds) {
                foreach ($siteIds as $siteId) {
                    $sites[$siteId] = true;
                    $fieldRows[] = [$cacheId, $elementId, $siteId, $field];
                }
            }
            foreach (array_keys($sites) as $siteId) {
                $elementRows[] = [$cacheId, $elementId, $siteId];
            }
        }

        foreach (
            [
                [ElementCacheRecord::tableName(), ['cacheId', 'elementId', 'siteId'], $elementRows],
                [ElementFieldCacheRecord::tableName(), ['cacheId', 'elementId', 'siteId', 'fieldInstanceUid'], $fieldRows],
            ] as [$table, $columns, $rows]
        ) {
            foreach (array_chunk($rows, Blitz::$plugin->settings->batchInsertSize) as $chunk) {
                try {
                    Craft::$app->getDb()->createCommand()->batchInsert($table, $columns, $chunk)->execute();
                } catch (Exception $exception) {
                    Blitz::$plugin->log($exception->getMessage(), [], Logger::LEVEL_ERROR);
                }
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
