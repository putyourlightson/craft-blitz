<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\services;

use Craft;
use craft\base\Component;
use craft\helpers\StringHelper;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\records\CacheTagRecord;
use yii\db\Exception;
use yii\log\Logger;

/**
 * @property-read string[] $allTags
 */
class CacheTagsService extends Component
{
    /**
     * Returns all unique tags.
     *
     * @return string[]
     */
    public function getAllTags(): array
    {
        return CacheTagRecord::find()
            ->select(['tag'])
            ->groupBy(['tag'])
            ->column();
    }

    /**
     * Returns tags for the given site URI.
     *
     * @return string[]
     */
    public function getSiteUriTags(SiteUriModel $siteUri): array
    {
        return CacheTagRecord::find()
            ->select(['tag'])
            ->joinWith('cache', false)
            ->where($siteUri->toArray())
            ->groupBy(['tag'])
            ->column();
    }

    /**
     * Returns cache IDs for the given tags.
     *
     * @param string[] $tags
     * @return int[]
     */
    public function getCacheIds(array $tags): array
    {
        if (empty($tags)) {
            return [];
        }

        return CacheTagRecord::find()
            ->select(['cacheId'])
            ->where(['tag' => $tags])
            ->groupBy(['cacheId'])
            ->column();
    }

    /**
     * Saves one or more tags given a cache ID.
     *
     * @param string[]|string $tags
     */
    public function saveTags(array|string $tags, int $cacheId): void
    {
        $values = [];
        $tags = is_string($tags) ? StringHelper::split($tags) : $tags;
        $tags = array_unique($tags);

        foreach ($tags as $tag) {
            $values[] = [$cacheId, $tag];
        }

        try {
            Craft::$app->getDb()->createCommand()
                ->batchInsert(
                    CacheTagRecord::tableName(),
                    ['cacheId', 'tag'],
                    $values,
                )
                ->execute();
        } catch (Exception $exception) {
            Blitz::$plugin->log($exception->getMessage(), [], Logger::LEVEL_ERROR);
        }
    }
}
