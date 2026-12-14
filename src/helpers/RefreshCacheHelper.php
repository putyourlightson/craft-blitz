<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\db\ElementQuery;
use craft\elements\db\ElementQueryInterface;
use craft\elements\Entry;
use craft\helpers\Json;
use craft\models\Section;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\models\BaseDataModel;
use putyourlightson\blitz\models\RefreshDataModel;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\records\ElementCacheRecord;
use putyourlightson\blitz\records\ElementFieldCacheRecord;
use putyourlightson\blitz\records\ElementQueryAttributeRecord;
use putyourlightson\blitz\records\ElementQueryCacheRecord;
use putyourlightson\blitz\records\ElementQueryFieldRecord;
use putyourlightson\blitz\records\ElementQueryRecord;
use putyourlightson\blitz\records\ElementQuerySiteRecord;
use putyourlightson\blitz\records\ElementQuerySourceRecord;
use Throwable;
use yii\db\Expression;
use yii\log\Logger;

/**
 * This class provides methods that are mostly called by the [[RefreshCacheJob]]
 * class. They have been extracted into this class to make them testable, and
 * they have been added here instead of in [[RefreshCacheService]] since they
 * don’t relate to a current refresh cache request.
 *
 * @since 4.4.0
 */
class RefreshCacheHelper
{
    private const ELEMENT_CACHE_BATCH_SIZE = 500;
    private const ELEMENT_QUERY_ID_BATCH_SIZE = 500;

    /**
     * Updates moved entries’ and descendants’ URIs before resolving the URLs to refresh.
     */
    public static function updateDescendantSlugsAndUris(RefreshDataModel $refreshData): void
    {
        $refreshCache = Blitz::$plugin->refreshCache;
        $pendingRefreshData = $refreshCache->refreshData;
        $elements = Craft::$app->getElements();

        // Collect Craft’s URI update events in this refresh rather than queueing another one.
        $refreshCache->refreshData = $refreshData;

        try {
            foreach ($refreshData->getElementIds(Entry::class) as $elementId) {
                $moved = $refreshData->getIsMoved(Entry::class, $elementId);
                if (!$moved && !array_intersect(['slug', 'uri'], $refreshData->getChangedAttributes(Entry::class, $elementId))) {
                    continue;
                }

                $entries = Entry::find()->id($elementId)->siteId('*')->unique(false)->status(null)->all();
                $entry = $entries[0] ?? null;

                if ($entry === null || !$entry->getIsCanonical() || $entry->getSection()?->type !== Section::TYPE_STRUCTURE) {
                    continue;
                }

                // Include descendants even on retries, when their URIs may already have been updated.
                // Other sites are updated too, so conservatively refresh all their variants.
                $descendantIds = Entry::find()->descendantOf($entry)->status(null)->siteId('*')->ids();
                $refreshData->addElementIds(Entry::class, $descendantIds);

                // Walk each site separately so descendants absent from another site are included too.
                foreach ($entries as $entry) {
                    if ($moved) {
                        $elements->updateElementSlugAndUri($entry, false, true, false);
                    } else {
                        $elements->updateDescendantSlugsAndUris($entry, false);
                    }
                }
            }
        } finally {
            $refreshCache->refreshData = $pendingRefreshData;
        }
    }

    /**
     * Returns the changed elements’ own site URIs, ordered by site ID and URI.
     *
     * @return SiteUriModel[]
     */
    public static function getElementSiteUris(RefreshDataModel $refreshData): array
    {
        $elementSiteUris = [];

        // Merge in site URIs of element IDs to ensure that uncached elements are also generated
        foreach ($refreshData->getElementTypes() as $elementType) {
            /** @var class-string<ElementInterface> $elementType */
            if ($elementType::hasUris()) {
                $elementGroups = [];
                foreach ($refreshData->getElementIds($elementType) as $elementId) {
                    $siteIds = $refreshData->getElementSiteIds($elementType, $elementId);
                    $siteIdsKey = $siteIds === null ? BaseDataModel::SITE_ID_ANY : implode(',', $siteIds);
                    $elementGroups[$siteIdsKey]['siteIds'] = $siteIds;
                    $elementGroups[$siteIdsKey]['elementIds'][] = $elementId;
                }
                foreach ($elementGroups as $elementGroup) {
                    array_push($elementSiteUris, ...SiteUriHelper::getElementSiteUris($elementGroup['elementIds'], $elementGroup['siteIds']));
                }
            }
        }

        usort($elementSiteUris, fn(SiteUriModel $a, SiteUriModel $b) => ($a->siteId <=> $b->siteId) ?: strcmp($a->uri, $b->uri));

        return $elementSiteUris;
    }

    /**
     * Returns cache IDs matching the changed elements’ source tags.
     *
     * @param class-string<ElementInterface> $elementType
     * @return int[]
     */
    public static function getSourceTagCacheIds(string $elementType, RefreshDataModel $refreshData): array
    {
        $sourceIdAttribute = ElementTypeHelper::getSourceIdAttribute($elementType);
        $tags = [$sourceIdAttribute . ':*'];

        foreach ($refreshData->getSourceIds($elementType) as $sourceId) {
            $tags[] = $sourceIdAttribute . ':' . $sourceId;
        }

        return Blitz::$plugin->cacheTags->getCacheIds($tags);
    }

    /**
     * Returns cache IDs for an element type using the provided refresh data.
     * If one or more custom fields caused the elements to change, then only
     * elements that track those fields are returned.
     *
     * @return int[]
     */
    public static function getElementCacheIds(string $elementType, RefreshDataModel $refreshData): array
    {
        $elementIds = $refreshData->getElementIds($elementType);
        if (empty($elementIds)) {
            return [];
        }

        $table = ElementCacheRecord::tableName();
        $fieldTable = ElementFieldCacheRecord::tableName();
        $cacheIds = [];

        // Batch by element ID to bound the number of OR branches even when every filter differs.
        foreach (array_chunk($elementIds, self::ELEMENT_CACHE_BATCH_SIZE) as $batch) {
            $groups = [];
            foreach ($batch as $elementId) {
                $filters = [];
                $siteIds = $refreshData->getElementSiteIds($elementType, $elementId);
                if ($siteIds !== null) {
                    $siteIds[] = BaseDataModel::SITE_ID_ANY;
                    sort($siteIds, SORT_NUMERIC);
                    $filters[$table . '.siteId'] = $siteIds;
                }
                if ($refreshData->getIsChangedByFields($elementType, $elementId)) {
                    $changedFields = $refreshData->getChangedFields($elementType, $elementId);
                    sort($changedFields, SORT_STRING);
                    $filters['fieldInstanceUid'] = $changedFields;
                    if ($siteIds !== null) {
                        $filters[$fieldTable . '.siteId'] = $siteIds;
                    }
                }
                $key = serialize($filters);
                $groups[$key]['filters'] = $filters;
                $groups[$key]['elementIds'][] = $elementId;
            }

            $condition = ['or'];
            foreach ($groups as $group) {
                $condition[] = [$table . '.elementId' => $group['elementIds']] + $group['filters'];
            }

            $ids = ElementCacheRecord::find()
                ->select($table . '.cacheId')
                ->where($condition)
                ->joinWith('elementFieldCaches', false)
                ->groupBy($table . '.cacheId')
                ->column();
            foreach ($ids as $id) {
                $cacheIds[$id] = $id;
            }
        }

        return array_values($cacheIds);
    }

    /**
     * Returns the records needed to replay tracked queries for the given element type.
     * When every element changed through attributes or custom fields, only queries
     * that depend on those attributes, fields, or dateUpdated are returned.
     *
     * @return ElementQueryRecord[]
     */
    public static function getElementTypeQueryRecords(string $elementType, RefreshDataModel $refreshData): array
    {
        $query = ElementQueryRecord::find()
            ->select(['id', 'type', 'params'])
            ->where(['type' => $elementType]);

        $affectedSiteIds = [];
        foreach ($refreshData->getElementIds($elementType) as $elementId) {
            $siteIds = $refreshData->getElementSiteIds($elementType, $elementId);
            if ($siteIds === null) {
                $affectedSiteIds = null;
                break;
            }
            array_push($affectedSiteIds, ...$siteIds);
        }

        if ($affectedSiteIds !== null) {
            if ($affectedSiteIds === []) {
                return [];
            }
            $affectedSiteIds[] = BaseDataModel::SITE_ID_ANY;
            $sites = self::elementQueryDependency(ElementQuerySiteRecord::tableName());
            $query->andWhere(['exists', $sites->andWhere(['siteId' => array_unique($affectedSiteIds)])]);
        }

        // Only consider queries linked to at least one cache ID that still needs refreshing.
        $caches = self::elementQueryDependency(ElementQueryCacheRecord::tableName());
        $query->andWhere(['exists', $caches->andWhere(['not', ['cacheId' => $refreshData->getCacheIds()]])]);

        // Match any source for unscoped queries, or at least one affected source for scoped queries.
        $sourceIds = $refreshData->getSourceIds($elementType);
        $sources = self::elementQueryDependency(ElementQuerySourceRecord::tableName());
        $query->andWhere([
            'or',
            ['not exists', $sources],
            ['exists', (clone $sources)->andWhere(['sourceId' => $sourceIds])],
        ]);

        // Only limit the query if every element was changed by attributes and/or fields.
        if ($refreshData->getCombinedIsChangedByAttributesOrFields($elementType)) {
            // A save can affect queries that use dateUpdated regardless of which fields changed.
            $changedAttributes = array_merge(['dateUpdated'], $refreshData->getCombinedChangedAttributes($elementType));
            $attributes = self::elementQueryDependency(ElementQueryAttributeRecord::tableName());
            $fields = self::elementQueryDependency(ElementQueryFieldRecord::tableName());
            $query->andWhere([
                'or',
                ['exists', $attributes->andWhere(['attribute' => array_unique($changedAttributes)])],
                ['exists', $fields->andWhere(['fieldInstanceUid' => $refreshData->getCombinedChangedFields($elementType)])],
            ]);
        }

        /** @var ElementQueryRecord[] */
        return $query->orderBy(['id' => SORT_ASC])->all();
    }

    /**
     * Returns a set of query IDs linked to at least one cache ID that still needs refreshing.
     *
     * @param int[] $queryIds
     * @param array<int, true> $coveredCacheIds
     * @return array<int, true>
     */
    public static function getElementQueryIdsWithUncoveredCaches(array $queryIds, array $coveredCacheIds): array
    {
        $query = ElementQueryCacheRecord::find()
            ->select(['cacheId', 'queryId'])
            ->where(['queryId' => $queryIds])
            ->asArray();

        $uncoveredQueryIds = [];
        foreach ($query->each() as $row) {
            if (!isset($coveredCacheIds[$row['cacheId']])) {
                $uncoveredQueryIds[(int)$row['queryId']] = true;
            }
        }

        return $uncoveredQueryIds;
    }

    /**
     * Returns distinct cache IDs linked to the given tracked query IDs.
     *
     * @param int[] $queryIds
     * @return int[]
     */
    public static function getCacheIdsForElementQueryIds(array $queryIds): array
    {
        $cacheIds = [];
        foreach (array_chunk($queryIds, self::ELEMENT_QUERY_ID_BATCH_SIZE) as $chunk) {
            $ids = ElementQueryCacheRecord::find()
                ->select(['cacheId'])
                ->distinct()
                ->where(['queryId' => $chunk])
                ->column();
            foreach ($ids as $id) {
                $cacheIds[(int)$id] = true;
            }
        }

        return array_keys($cacheIds);
    }

    /**
     * Returns whether the tracked query’s results include an affected element.
     */
    public static function elementQueryMatches(ElementQueryRecord $elementQueryRecord, RefreshDataModel $refreshData): bool
    {
        // Ensure class still exists as a plugin may have been removed since being saved
        if (!class_exists($elementQueryRecord->type)) {
            $elementQueryRecord->delete();

            return false;
        }

        $params = Json::decodeIfJson($elementQueryRecord->params);

        // If JSON decoding is unsuccessful then delete the record.
        if (!is_array($params)) {
            $elementQueryRecord->delete();

            return false;
        }

        /** @var class-string<ElementInterface> $elementType */
        $elementType = $elementQueryRecord->type;
        $elementQuery = self::getElementQueryWithParams($elementType, $params);

        if ($elementQuery === null) {
            $elementQueryRecord->delete();

            return false;
        }

        $elementIds = $refreshData->getElementIds($elementType);

        // Craft updates timestamps across propagated variants even when only translated content changes.
        $usesDateUpdated = !($elementQuery instanceof ElementQuery)
            || in_array('dateUpdated', ElementQueryHelper::getElementQueryAttributes($elementQuery), true);

        if (!$usesDateUpdated && !self::elementQueryMatchesAffectedSites($elementQuery, $elementType, $elementIds, $refreshData)) {
            return false;
        }

        $elementQueryResults = [];
        /**
         * Execute the element query, deleting the record if any exception is thrown.
         * Avoid calling the `ids()` method, as it catches exceptions.
         *
         * @see Query::column()
         */
        try {
            $elementQueryResults = $elementQuery
                ->select(['id' => 'elements.id', 'siteId' => 'elements_sites.siteId'])
                ->createCommand()
                ->queryAll();
        } catch (Throwable) {
            $elementQueryRecord->delete();
        }

        if (empty($elementQueryResults)) {
            return false;
        }

        // Build the lookup once to avoid scanning changed IDs for every query result.
        $elementIdSet = array_fill_keys($elementIds, true);
        foreach ($elementQueryResults as $row) {
            if (!isset($elementIdSet[$row['id']])) {
                continue;
            }
            $siteIds = $refreshData->getElementSiteIds($elementType, (int)$row['id']);
            if ($usesDateUpdated || $siteIds === null || in_array((int)$row['siteId'], $siteIds, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns whether an element query includes a site affected by the refresh data.
     *
     * @param class-string<ElementInterface> $elementType
     * @param int[] $elementIds
     */
    private static function elementQueryMatchesAffectedSites(ElementQuery $elementQuery, string $elementType, array $elementIds, RefreshDataModel $refreshData): bool
    {
        $querySiteIds = (array)$elementQuery->siteId;

        if ($querySiteIds === [] || in_array('*', $querySiteIds, true)) {
            return true;
        }

        foreach ($querySiteIds as $querySiteId) {
            if (!is_numeric($querySiteId)) {
                return true;
            }
        }

        $querySiteIds = array_map('intval', $querySiteIds);
        foreach ($elementIds as $elementId) {
            $affectedSiteIds = $refreshData->getElementSiteIds($elementType, $elementId);
            if ($affectedSiteIds === null || array_intersect($querySiteIds, $affectedSiteIds) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns an element query of the provided element type with the params applied.
     *
     * @param class-string<ElementInterface> $elementType
     */
    public static function getElementQueryWithParams(string $elementType, array $params): ?ElementQueryInterface
    {
        $elementQuery = $elementType::find();

        // Get elements with all statuses
        // https://github.com/putyourlightson/craft-blitz/issues/527
        $elementQuery->status(null);

        // Assign params, catching any missing types.
        // https://github.com/putyourlightson/craft-blitz/issues/579
        try {
            foreach ($params as $key => $val) {
                $elementQuery->{$key} = $val;
            }
        } catch (Throwable $exception) {
            Blitz::$plugin->log('Element query param `' . $key . '` could not be applied: ' . $exception->getMessage(), [], Logger::LEVEL_ERROR);

            return null;
        }

        // If the element query has an offset then add it to the limit and make it `null`. This is required to ensure that new elements are included in the query result when pagination is involved, for example.
        if (is_int($elementQuery->offset) && $elementQuery->offset > 0) {
            if (is_int($elementQuery->limit)) {
                $elementQuery->limit($elementQuery->limit + $elementQuery->offset);
            }

            $elementQuery->offset(null);
        }

        return $elementQuery;
    }

    /**
     * Checks for a matching dependency without multiplying rows in the candidate query.
     */
    private static function elementQueryDependency(string $table): Query
    {
        return (new Query())
            ->select(new Expression('1'))
            ->from($table)
            ->where('[[queryId]] = ' . ElementQueryRecord::tableName() . '.[[id]]');
    }
}
