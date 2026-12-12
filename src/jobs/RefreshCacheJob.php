<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\jobs;

use Craft;
use craft\queue\BaseJob;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\helpers\RefreshCacheHelper;
use putyourlightson\blitz\helpers\SiteUriHelper;
use putyourlightson\blitz\models\RefreshDataModel;
use putyourlightson\blitz\services\RefreshCacheService;
use yii\queue\RetryableJobInterface;

class RefreshCacheJob extends BaseJob implements RetryableJobInterface
{
    // In benchmarks, 25 skipped nearly as many replays as checking queries individually, with fewer cache-link lookups.
    private const ELEMENT_QUERY_BATCH_SIZE = 25;

    /**
     * @var array
     */
    public array $data = [];

    /**
     * @var bool
     */
    public bool $forceClear = false;

    /**
     * @var bool
     */
    public bool $forceGenerate = false;

    /**
     * @inheritdoc
     */
    public function getTtr(): int
    {
        return Blitz::$plugin->settings->queueJobTtr;
    }

    /**
     * @inheritdoc
     */
    public function canRetry($attempt, $error): bool
    {
        return $attempt < Blitz::$plugin->settings->maxRetryAttempts;
    }

    /**
     * @inheritdoc
     */
    public function execute($queue): void
    {
        $refreshData = RefreshDataModel::createFromData($this->data);

        // Update URIs for moved entries and affected descendants before resolving the URLs.
        RefreshCacheHelper::updateDescendantSlugsAndUris($refreshData);

        // Resolve element pages once, including updated descendants, for clearing, purging and generation.
        $elementSiteUris = RefreshCacheHelper::getElementSiteUris($refreshData);

        // Wait for listeners to approve or filter the complete URI list before touching the cache.
        if ($elementSiteUris !== []
            && Blitz::$plugin->settings->shouldClearOnRefresh($this->forceClear)
            && !Blitz::$plugin->refreshCache->hasEventHandlers(RefreshCacheService::EVENT_BEFORE_REFRESH_CACHE)
        ) {
            Blitz::$plugin->clearCache->clearUris($elementSiteUris);
            Blitz::$plugin->cachePurger->purgeUris($elementSiteUris, queue: false);
        }

        // Collect direct dependencies and source-tag matches for the final refresh.
        foreach ($refreshData->getElementTypes() as $elementType) {
            $refreshData->addCacheIds(RefreshCacheHelper::getElementCacheIds($elementType, $refreshData));
            $refreshData->addCacheIds(RefreshCacheHelper::getSourceTagCacheIds($elementType, $refreshData));
        }

        // Find cached pages affected by tracked element queries.
        foreach ($refreshData->getElementTypes() as $elementType) {
            if (!empty($refreshData->getElementIds($elementType))) {
                $elementQueryRecords = RefreshCacheHelper::getElementTypeQueryRecords($elementType, $refreshData);
                $total = count($elementQueryRecords);
                $lastProgressAt = null;
                $coveredCacheIds = array_fill_keys($refreshData->getCacheIds(), true);
                $initialCacheCount = count($coveredCacheIds);

                foreach (array_chunk($elementQueryRecords, self::ELEMENT_QUERY_BATCH_SIZE, true) as $batch) {
                    // The candidate lookup already accounted for the cache IDs we started with.
                    $uncoveredQueryIds = null;
                    if (count($coveredCacheIds) > $initialCacheCount) {
                        $uncoveredQueryIds = RefreshCacheHelper::getElementQueryIdsWithUncoveredCaches(
                            array_column($batch, 'id'),
                            $coveredCacheIds,
                        );
                    }

                    $matchingQueryIds = [];
                    foreach ($batch as $index => $elementQueryRecord) {
                        if (($uncoveredQueryIds === null || isset($uncoveredQueryIds[$elementQueryRecord->id]))
                            && RefreshCacheHelper::elementQueryMatches($elementQueryRecord, $refreshData)
                        ) {
                            $matchingQueryIds[] = $elementQueryRecord->id;
                        }

                        $count = $index + 1;
                        $now = time();
                        if ($now !== $lastProgressAt || $count === $total) {
                            $this->setProgress($queue, $count / $total,
                                Craft::t('blitz', 'Checking {count} of {total} {elementType} queries', [
                                    'count' => $count,
                                    'total' => $total,
                                    'elementType' => $elementType::lowerDisplayName(),
                                ])
                            );
                            $lastProgressAt = $now;
                        }
                    }

                    $cacheIds = RefreshCacheHelper::getCacheIdsForElementQueryIds($matchingQueryIds);
                    $refreshData->addCacheIds($cacheIds);
                    $coveredCacheIds += array_fill_keys($cacheIds, true);
                }
            }
        }

        // Site URIs to refresh, keyed by site ID and URI, to maintain order and uniqueness.
        $siteUris = [];

        // Generate element pages first.
        foreach ($elementSiteUris as $siteUri) {
            $siteUris[$siteUri->siteId . ':' . $siteUri->uri] ??= $siteUri;
        }

        // Append affected cached pages without duplicating element pages.
        foreach (SiteUriHelper::getCachedSiteUris($refreshData->getCacheIds()) as $siteUri) {
            $siteUris[$siteUri->siteId . ':' . $siteUri->uri] ??= $siteUri;
        }

        $purgeSiteUris = [];

        if (Blitz::$plugin->settings->shouldPurgeAssetImages()) {
            // Include changed asset images in the final purge.
            $assetIds = $refreshData->getAssetsChangedByFile();
            $purgeSiteUris = SiteUriHelper::getAssetSiteUris($assetIds);
        }

        Blitz::$plugin->refreshCache->refreshSiteUris(
            array_values($siteUris),
            $purgeSiteUris,
            $this->forceClear,
            $this->forceGenerate,
        );
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): string
    {
        return Craft::t('blitz', 'Refreshing Blitz cache');
    }
}
