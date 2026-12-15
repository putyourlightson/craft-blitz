<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\helpers;

use craft\base\Element;
use craft\db\Query;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Json;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\models\RefreshDataModel;
use putyourlightson\blitz\records\ElementCacheRecord;
use putyourlightson\blitz\records\ElementQueryRecord;
use Throwable;
use TypeError;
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
        $table = ElementCacheRecord::tableName();
        $cacheIds = [];
        $filterByFields = $refreshData->getCombinedIsChangedByFields($elementType);

        // Bound the size of the query even when every element has different changed fields.
        foreach (array_chunk($elementIds, self::ELEMENT_CACHE_BATCH_SIZE) as $batch) {
            $condition = [$table . '.elementId' => $batch];

            if ($filterByFields) {
                $groups = [];

                foreach ($batch as $elementId) {
                    $changedFields = null;
                    if ($refreshData->getIsChangedByFields($elementType, $elementId)) {
                        $changedFields = $refreshData->getChangedFields($elementType, $elementId);
                        sort($changedFields, SORT_NUMERIC);
                    }

                    $key = serialize($changedFields);
                    $groups[$key]['fields'] = $changedFields;
                    $groups[$key]['elementIds'][] = $elementId;
                }

                $condition = ['or'];
                foreach ($groups as $group) {
                    $elementCondition = [$table . '.elementId' => $group['elementIds']];
                    if ($group['fields'] !== null) {
                        $elementCondition['fieldId'] = $group['fields'];
                    }
                    $condition[] = $elementCondition;
                }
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

        // Ignore element queries linked to cache IDs that we already have, or not linked to any cache IDs.
        $ignoreCacheIds = $refreshData->getCacheIds();
        $query->innerJoinWith('elementQueryCaches', false)
            ->andWhere([
                'not',
                ['cacheId' => $ignoreCacheIds],
            ]);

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
                    ['fieldId' => $changedFields],
                ]);
        }

        // Deduplicate IDs before loading full records, which may contain large backtraces.
        $queryIds = $query
            ->select([ElementQueryRecord::tableName() . '.id'])
            ->distinct();

        /** @var ElementQueryRecord[] */
        return ElementQueryRecord::find()
            ->where(['id' => $queryIds])
            ->all();
    }

    /**
     * Returns cache IDs for an element query record using the provided refresh data.
     *
     * @return int[]
     */
    public static function getElementQueryCacheIds(ElementQueryRecord $elementQueryRecord, RefreshDataModel $refreshData): array
    {
        // Ensure class still exists as a plugin may have been removed since being saved
        if (!class_exists($elementQueryRecord->type)) {
            $elementQueryRecord->delete();

            return [];
        }

        $params = Json::decodeIfJson($elementQueryRecord->params);

        // If JSON decoding is unsuccessful then delete the record.
        if (!is_array($params)) {
            $elementQueryRecord->delete();

            return [];
        }

        /** @var Element $elementType */
        $elementType = $elementQueryRecord->type;
        $elementQuery = self::getElementQueryWithParams($elementType, $params);

        if ($elementQuery === null) {
            $elementQueryRecord->delete();

            return [];
        }

        $elementQueryIds = [];
        /**
         * Execute the element query, deleting the record if any exception is thrown.
         * Avoid calling the `ids()` method, as it catches exceptions.
         *
         * @see Query::column()
         */
        try {
            $elementQueryIds = $elementQuery
                ->select(['elements.id' => 'elements.id'])
                ->createCommand()
                ->queryColumn();
        } catch (Throwable) {
            $elementQueryRecord->delete();
        }

        if (empty($elementQueryIds)) {
            return [];
        }

        $elementIds = $refreshData->getElementIds($elementType);

        // If no element IDs are in the element query’s IDs
        if (empty(array_intersect($elementIds, $elementQueryIds))) {
            return [];
        }

        // Return related element query cache IDs
        return $elementQueryRecord->getElementQueryCaches()
            ->select(['cacheId'])
            ->column();
    }

    /**
     * Returns an element query of the provided element type with the params applied.
     */
    public static function getElementQueryWithParams(string $elementType, array $params): ?ElementQueryInterface
    {
        /** @var Element $elementType */
        $elementQuery = $elementType::find();

        // Get elements with all statuses
        // https://github.com/putyourlightson/craft-blitz/issues/527
        $elementQuery->status(null);

        // Assign params, catching any missing types.
        // https://github.com/putyourlightson/craft-blitz/issues/579
        try {
            foreach ($params as $key => $val) {
                /** @throws TypeError if the type does not exist. */
                $elementQuery->{$key} = $val;
            }
        } catch (TypeError $exception) {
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
