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
use putyourlightson\blitz\records\ElementQueryCacheRecord;
use putyourlightson\blitz\records\ElementQueryRecord;
use putyourlightson\blitz\records\ElementQuerySiteRecord;
use Throwable;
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
    private const ELEMENT_QUERY_ID_BATCH_SIZE = 1000;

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
        $condition = ['or'];
        foreach ($elementIds as $elementId) {
            $elementCondition = ['and', [$table . '.elementId' => $elementId]];
            $siteIds = $refreshData->getElementSiteIds($elementType, $elementId);
            if ($siteIds !== null) {
                $siteIds = array_merge([BaseDataModel::SITE_ID_ANY], $siteIds);
                $elementCondition[] = [$table . '.siteId' => $siteIds];
            }
            if ($refreshData->getIsChangedByFields($elementType, $elementId)) {
                $elementCondition[] = ['fieldInstanceUid' => $refreshData->getChangedFields($elementType, $elementId)];
                if ($siteIds !== null) {
                    $elementCondition[] = [$fieldTable . '.siteId' => $siteIds];
                }
            }
            $condition[] = $elementCondition;
        }

        return ElementCacheRecord::find()
            ->select(ElementCacheRecord::tableName() . '.cacheId')
            ->where($condition)
            ->joinWith('elementFieldCaches', false)
            ->groupBy(ElementCacheRecord::tableName() . '.cacheId')
            ->column();
    }

    /**
     * Returns element query records of the provided element type using the
     * provided refresh data. If either attributes or custom fields caused the
     * elements to change, then only element queries that depend on those
     * attributes or fields are returned.
     *
     * @return ElementQueryRecord[]
     */
    public static function getElementTypeQueryRecords(string $elementType, RefreshDataModel $refreshData): array
    {
        // Get element query records without eager loading
        $query = ElementQueryRecord::find()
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
            $siteTable = ElementQuerySiteRecord::tableName();
            $query->innerJoinWith('elementQuerySites', false)
                ->andWhere([$siteTable . '.siteId' => array_unique($affectedSiteIds)]);
        }

        // Ignore element queries linked to cache IDs that we already have, or not linked to any cache IDs.
        $ignoreCacheIds = $refreshData->getCacheIds();
        $query->innerJoinWith('elementQueryCaches', false)
            ->andWhere(['not', ['cacheId' => $ignoreCacheIds]]);

        // Limit to queries without any sources or with sources in `sourceIds`.
        $sourceIds = $refreshData->getSourceIds($elementType);
        $query->joinWith('elementQuerySources', false)
            ->andWhere([
                'or',
                ['sourceId' => null],
                ['sourceId' => $sourceIds],
            ]);

        // Only limit the query if every element was changed by attributes and/or fields.
        if ($refreshData->getCombinedIsChangedByAttributesOrFields($elementType)) {
            $changedAttributes = $refreshData->getCombinedChangedAttributes($elementType);
            $changedFields = $refreshData->getCombinedChangedFields($elementType);

            // Limit queries to only those with attributes or fields that have changed
            $query->joinWith('elementQueryAttributes', false)
                ->joinWith('elementQueryFields', false)
                ->andWhere([
                    'or',
                    // Any date updated attributes should always be included
                    ['attribute' => ['dateUpdated']],
                    ['attribute' => $changedAttributes],
                    ['fieldInstanceUid' => $changedFields],
                ]);
        }

        // Deduplicate IDs before loading full records, which may contain large backtraces.
        $queryIds = $query
            ->select([ElementQueryRecord::tableName() . '.id'])
            ->distinct();

        /** @var ElementQueryRecord[] */
        return ElementQueryRecord::find()
            ->where(['id' => $queryIds])
            ->orderBy(['id' => SORT_ASC])
            ->all();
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
}
