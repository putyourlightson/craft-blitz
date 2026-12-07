<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\services;

use Craft;
use craft\base\Component;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\events\RefreshCacheEvent;
use putyourlightson\blitz\helpers\SiteUriHelper;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\records\CacheRecord;
use putyourlightson\blitz\records\ElementQueryRecord;
use putyourlightson\blitz\records\IncludeRecord;
use yii\db\Exception;
use yii\log\Logger;

class FlushCacheService extends Component
{
    private const DELETE_BATCH_SIZE = 1000;

    /**
     * @event RefreshCacheEvent
     */
    public const EVENT_BEFORE_FLUSH_CACHE = 'beforeFlushCache';

    /**
     * @event RefreshCacheEvent
     */
    public const EVENT_AFTER_FLUSH_CACHE = 'afterFlushCache';

    /**
     * @event RefreshCacheEvent
     */
    public const EVENT_BEFORE_FLUSH_ALL_CACHE = 'beforeFlushAllCache';

    /**
     * @event RefreshCacheEvent
     */
    public const EVENT_AFTER_FLUSH_ALL_CACHE = 'afterFlushAllCache';

    /**
     * Flushes cache records given an array of site URIs.
     *
     * @param SiteUriModel[] $siteUris
     */
    public function flushUris(array $siteUris): void
    {
        $event = new RefreshCacheEvent(['siteUris' => $siteUris]);
        $this->trigger(self::EVENT_BEFORE_FLUSH_CACHE, $event);

        if (!$event->isValid) {
            return;
        }

        $mutex = Craft::$app->getMutex();
        $lockName = GenerateCacheService::MUTEX_LOCK_NAME_CACHE_RECORDS;

        if (!$mutex->acquire($lockName, Blitz::$plugin->settings->mutexTimeout)) {
            return;
        }

        try {
            foreach ($event->siteUris as $siteUri) {
                CacheRecord::deleteAll([
                    'siteId' => $siteUri->siteId,
                    'uri' => $siteUri->uri,
                ]);
            }

            $this->runGarbageCollection();
        } finally {
            $mutex->release($lockName);
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_FLUSH_CACHE)) {
            $this->trigger(self::EVENT_AFTER_FLUSH_CACHE, $event);
        }
    }

    /**
     * Flushes the cache for a given site.
     */
    public function flushSite(int $siteId): void
    {
        $siteUris = SiteUriHelper::getSiteUrisForSite($siteId);
        $this->flushUris($siteUris);
    }

    /**
     * Flushes the entire cache.
     */
    public function flushAll(bool $isAfterFullClear = false): void
    {
        $event = new RefreshCacheEvent();
        $this->trigger(self::EVENT_BEFORE_FLUSH_ALL_CACHE, $event);

        if (!$event->isValid) {
            return;
        }

        $mutex = Craft::$app->getMutex();
        $lockName = GenerateCacheService::MUTEX_LOCK_NAME_CACHE_RECORDS;

        if (!$mutex->acquire($lockName, Blitz::$plugin->settings->mutexTimeout)) {
            return;
        }

        try {
            $this->deleteAllCacheRecords();
            $this->runGarbageCollection($isAfterFullClear);
        } finally {
            $mutex->release($lockName);
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_FLUSH_ALL_CACHE)) {
            $this->trigger(self::EVENT_AFTER_FLUSH_ALL_CACHE, $event);
        }
    }

    /**
     * Runs garbage collection.
     */
    public function runGarbageCollection(bool $isAfterFullClear = false): void
    {
        // Delete element query records without an associated element query cache.
        $query = ElementQueryRecord::find()
            ->select(['id'])
            ->joinWith('elementQueryCaches', false)
            ->where(['cacheId' => null])
            ->orderBy(['id' => SORT_ASC])
            ->limit(self::DELETE_BATCH_SIZE);

        $ids = $query->column();
        while ($ids !== []) {
            ElementQueryRecord::deleteAll(['id' => $ids]);

            // Deleting each batch shifts row offsets, so resume after its last ID to avoid skipping records.
            $lastId = end($ids);
            $ids = (clone $query)->andWhere(['>', 'id', $lastId])->column();
        }

        // Delete includes only after a cache clear
        if ($isAfterFullClear === true) {
            IncludeRecord::deleteAll();
        }

        // Check if auto increment values should be reset
        if (CacheRecord::find()->count() == 0) {
            $this->resetAutoIncrement(CacheRecord::tableName());
        }
        if (ElementQueryRecord::find()->count() == 0) {
            $this->resetAutoIncrement(ElementQueryRecord::tableName());
        }
        if (IncludeRecord::find()->count() == 0) {
            $this->resetAutoIncrement(IncludeRecord::tableName());
        }
    }

    /**
     * Resets auto increment values of the given table.
     */
    private function resetAutoIncrement(string $table): void
    {
        $db = Craft::$app->getDb();
        $sql = 'ALTER TABLE ' . $table . ' AUTO_INCREMENT=1';
        if (Craft::$app->getDb()->getIsPgsql()) {
            $sql = 'ALTER SEQUENCE ' . str_replace('}}', '_id_seq}}', $table) . ' RESTART WITH 1';
        }

        try {
            $db->createCommand($sql)->execute();
        } catch (Exception $exception) {
            Blitz::$plugin->log('Failed to reset auto increment: ' . $exception->getMessage(), [], Logger::LEVEL_ERROR);
        }
    }

    /**
     * Limits the number of cache records cascading to dependency tables in each delete.
     *
     * @since 5.1.5
     */
    private function deleteAllCacheRecords(): void
    {
        $db = Craft::$app->getDb();
        $table = CacheRecord::tableName();
        $sql = 'DELETE FROM ' . $table . ' ORDER BY id LIMIT ' . self::DELETE_BATCH_SIZE;

        // Postgres does not support LIMIT in DELETE queries.
        if ($db->getIsPgsql()) {
            $sql = 'DELETE FROM ' . $table . ' WHERE id IN (SELECT id FROM ' . $table . ' ORDER BY id LIMIT ' . self::DELETE_BATCH_SIZE . ')';
        }

        $deleteCount = $db->createCommand($sql)->execute();
        while ($deleteCount === self::DELETE_BATCH_SIZE) {
            $deleteCount = $db->createCommand($sql)->execute();
        }
    }
}
