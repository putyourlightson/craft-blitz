<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Queue;
use DateTime;
use putyourlightson\blitz\behaviors\ElementChangedBehavior;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\events\RefreshCacheEvent;
use putyourlightson\blitz\events\RefreshCacheTagsEvent;
use putyourlightson\blitz\events\RefreshElementEvent;
use putyourlightson\blitz\events\RefreshSiteCacheEvent;
use putyourlightson\blitz\helpers\CacheGeneratorHelper;
use putyourlightson\blitz\helpers\CachePurgerHelper;
use putyourlightson\blitz\helpers\DeployerHelper;
use putyourlightson\blitz\helpers\ElementTypeHelper;
use putyourlightson\blitz\helpers\SiteUriHelper;
use putyourlightson\blitz\jobs\RefreshCacheJob;
use putyourlightson\blitz\models\RefreshDataModel;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\records\CacheRecord;
use putyourlightson\blitz\records\ElementExpiryDateRecord;
use putyourlightson\blitz\records\SsiIncludeCacheRecord;
use yii\db\ActiveQuery;

/**
 * This class is responsible for keeping the cache fresh.
 *
 * @property SiteUriModel[] $allSiteUris
 */
class RefreshCacheService extends Component
{
    /**
     * @event RefreshElementEvent
     */
    public const EVENT_BEFORE_ADD_ELEMENT = 'beforeAddElement';

    /**
     * @event RefreshElementEvent
     */
    public const EVENT_AFTER_ADD_ELEMENT = 'afterAddElement';

    /**
     * @event RefreshCacheEvent
     */
    public const EVENT_BEFORE_REFRESH_CACHE = 'beforeRefreshCache';

    /**
     * @event RefreshCacheEvent
     */
    public const EVENT_AFTER_REFRESH_CACHE = 'afterRefreshCache';

    /**
     * @event RefreshCacheTagsEvent
     */
    public const EVENT_BEFORE_REFRESH_CACHE_TAGS = 'beforeRefreshCacheTags';

    /**
     * @event RefreshCacheTagsEvent
     */
    public const EVENT_AFTER_REFRESH_CACHE_TAGS = 'afterRefreshCacheTags';

    /**
     * @event RefreshCacheEvent
     */
    public const EVENT_BEFORE_REFRESH_ALL_CACHE = 'beforeRefreshAllCache';

    /**
     * @event RefreshCacheEvent
     */
    public const EVENT_AFTER_REFRESH_ALL_CACHE = 'afterRefreshAllCache';

    /**
     * @event RefreshSiteCacheEvent
     */
    public const EVENT_BEFORE_REFRESH_SITE_CACHE = 'beforeRefreshSiteCache';

    /**
     * @event RefreshSiteCacheEvent
     */
    public const EVENT_AFTER_REFRESH_SITE_CACHE = 'afterRefreshSiteCache';

    /**
     * @var bool
     * @deprecated in 5.7.0
     */
    public bool $batchMode = false;

    /**
     * @var bool Whether the cache should be forcibly generated when refreshed.
     * @since 5.7.0
     */
    public bool $forceGenerate = false;

    /**
     * @var RefreshDataModel
     */
    public RefreshDataModel $refreshData;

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
        $this->refreshData = new RefreshDataModel();
    }

    /**
     * Returns site URIs from SSI includes related to the provided site URIs.
     *
     * @param SiteUriModel[] $siteUris
     * @return SiteUriModel[]
     */
    public function getSsiIncludeSiteUris(array $siteUris): array
    {
        $indexes = [];
        $prefix = CacheRequestService::CACHED_INCLUDE_PREFIX;

        foreach ($siteUris as $siteUri) {
            $path = trim(parse_url($siteUri->uri, PHP_URL_PATH) ?: '', '/');

            if (str_starts_with($path, $prefix)) {
                $index = substr($path, strlen($prefix));
            } else {
                // Fall back to the legacy URI format used before version 5.12.0.
                $queryString = parse_url($siteUri->uri, PHP_URL_QUERY) ?: '';
                parse_str($queryString, $queryStringParams);
                $index = $queryStringParams['index'] ?? null;
            }

            if (is_string($index) && $index !== '') {
                $indexes[] = $index;
            }
        }

        if (empty($indexes)) {
            return [];
        }

        $cacheIds = SsiIncludeCacheRecord::find()
            ->select(['cacheId'])
            ->innerJoinWith([
                'include' => function(ActiveQuery $query) use ($indexes) {
                    $query->where(['index' => $indexes]);
                },
            ], false)
            ->column();

        return SiteUriHelper::getCachedSiteUris($cacheIds);
    }

    /**
     * Adds cache IDs to refresh.
     */
    public function addCacheIds(array $cacheIds): void
    {
        $this->refreshData->addCacheIds($cacheIds);
    }

    /**
     * Adds element IDs to refresh.
     */
    public function addElementIds(string $elementType, array $elementIds): void
    {
        $this->refreshData->addElementIds($elementType, $elementIds);
    }

    /**
     * Adds an element to refresh.
     */
    public function addElement(ElementInterface $element): void
    {
        $this->collectElement($element);
    }

    /**
     * Adds an entry moved within its section’s structure to refresh.
     */
    public function addMovedEntry(Entry $entry): void
    {
        $this->collectElement($entry, true);
    }

    private function collectElement(ElementInterface $element, bool $moved = false): void
    {
        // Refresh globals after saving, since they are populated on every request.
        if ($element instanceof GlobalSet) {
            if (!ElementHelper::isDraftOrRevision($element)
                && !$element->propagating
                && Blitz::$plugin->settings->refreshCacheAutomaticallyForGlobals
            ) {
                $this->refreshAll();
            }

            return;
        }

        if (!$this->isRefreshableElement($element)) {
            return;
        }

        // A structure move affects menus independently of any changes recorded during a save.
        /** @var ElementChangedBehavior|null $elementChanged */
        $elementChanged = $moved ? null : $element->getBehavior(ElementChangedBehavior::BEHAVIOR_NAME);

        if ($elementChanged !== null) {
            // Don’t proceed if element has not changed (and the config setting allows)
            if (!Blitz::$plugin->settings->refreshCacheWhenElementSavedUnchanged
                && !$elementChanged->getHasChanged()
            ) {
                return;
            }

            // Don’t proceed if the element status has not changed and is not refreshable (and the config setting allows). Refreshing pending (https://github.com/putyourlightson/craft-blitz/issues/422) and expired (https://github.com/putyourlightson/craft-blitz/issues/267) elements is necessary to clear cached pages.
            if (!Blitz::$plugin->settings->refreshCacheWhenElementSavedNotLive
                && !$elementChanged->getHasStatusChanged()
                && !$elementChanged->getHasRefreshableStatus()
            ) {
                return;
            }
        }

        $event = new RefreshElementEvent(['element' => $element]);
        $this->trigger(self::EVENT_BEFORE_ADD_ELEMENT, $event);

        if (!$event->isValid) {
            return;
        }

        // Add element to refresh data
        $this->refreshData->addElement($element, $elementChanged);
        if ($moved) {
            $this->refreshData->addIsMoved($element);
        }

        // Add element expiry dates
        $this->addElementExpiryDates($element);

        if ($this->hasEventHandlers(self::EVENT_AFTER_ADD_ELEMENT)) {
            $this->trigger(self::EVENT_AFTER_ADD_ELEMENT, $event);
        }
    }

    /**
     * Adds expiry dates for a given element.
     */
    public function addElementExpiryDates(ElementInterface $element): void
    {
        $expiryDate = null;
        $now = new DateTime();

        if (!empty($element->postDate) && $element->postDate > $now) {
            $expiryDate = $element->postDate;
        } elseif (!empty($element->expiryDate) && $element->expiryDate > $now) {
            $expiryDate = $element->expiryDate;
        }

        if ($expiryDate !== null) {
            $this->addElementExpiryDate($element, $expiryDate);
        }
    }

    /**
     * Adds or updates an expiry date for a given element.
     */
    public function addElementExpiryDate(ElementInterface $element, DateTime $expiryDate): void
    {
        $expiryDate = Db::prepareDateForDb($expiryDate);

        Craft::$app->getDb()->createCommand()
            ->upsert(
                ElementExpiryDateRecord::tableName(),
                [
                    'elementId' => $element->id,
                    'expiryDate' => $expiryDate,
                ],
                [
                    'expiryDate' => $expiryDate,
                ],
                [],
                false
            )
            ->execute();
    }

    /**
     * Returns whether an element is refreshable.
     *
     * @since 4.19.0
     */
    public function isRefreshableElement(ElementInterface $element): bool
    {
        // Don’t proceed if not an actual element
        if (!($element instanceof Element)) {
            return false;
        }

        // Don’t proceed if element is a draft or revision
        if (ElementHelper::isDraftOrRevision($element)) {
            return false;
        }

        // Don’t proceed if propagating
        if ($element->propagating) {
            return false;
        }

        // Don’t proceed if the element is an asset that is being indexed
        if ($element instanceof Asset && $element->getScenario() === Asset::SCENARIO_INDEX) {
            return false;
        }

        // Global sets refresh the entire cache rather than being tracked individually.
        if ($element instanceof GlobalSet) {
            return false;
        }

        $elementType = $element::class;

        // Don’t proceed if not a cacheable element type
        if (!ElementTypeHelper::getIsCacheableElementType($elementType)) {
            return false;
        }

        return true;
    }

    /**
     * Generates element expiry dates.
     *
     * @param class-string<ElementInterface>|null $elementType
     */
    public function generateExpiryDates(string $elementType = null): void
    {
        if ($elementType === null) {
            $elementType = Entry::class;
        }

        $now = Db::prepareDateForDb('now');

        /** @var Element[] $elements */
        $elements = $elementType::find()
            ->where([
                'or',
                ['>', 'postDate', $now],
                ['>', 'expiryDate', $now],
            ])
            ->status(null)
            ->all();

        foreach ($elements as $element) {
            $this->addElementExpiryDates($element);
        }
    }

    /**
     * Refreshes the cache via a queue job.
     */
    public function refresh(bool $forceClear = false, bool $forceGenerate = false): void
    {
        if ($this->refreshData->isEmpty()) {
            return;
        }

        $forceGenerate = $forceGenerate || $this->forceGenerate;

        $job = new RefreshCacheJob([
            'data' => $this->refreshData->data,
            'forceClear' => $forceClear,
            'forceGenerate' => $forceGenerate,
        ]);
        Queue::push(
            job: $job,
            priority: Blitz::$plugin->settings->refreshCacheJobPriority,
            queue: Blitz::$plugin->queue,
        );

        $this->reset();
    }

    /**
     * Refreshes site URIs.
     *
     * @param SiteUriModel[] $siteUris
     * @param SiteUriModel[] $purgeSiteUris
     */
    public function refreshSiteUris(array $siteUris, array $purgeSiteUris = [], bool $forceClear = false, bool $forceGenerate = false): void
    {
        $event = new RefreshCacheEvent(['siteUris' => $siteUris]);
        $this->trigger(self::EVENT_BEFORE_REFRESH_CACHE, $event);

        if (!$event->isValid) {
            return;
        }

        $siteUris = array_values($event->siteUris);
        [$refreshableSiteUris, $excludedSiteUris] = $this->getRefreshableAndExcludedSiteUris($siteUris);
        $clearOnRefresh = Blitz::$plugin->settings->shouldClearOnRefresh($forceClear);
        $purgeableSiteUris = array_merge($clearOnRefresh ? $siteUris : $refreshableSiteUris, $purgeSiteUris);

        // If SSI is enabled, merge site URIs from SSI includes into purgeable site URIs.
        if (Blitz::$plugin->settings->ssiEnabled) {
            array_push($purgeableSiteUris, ...$this->getSsiIncludeSiteUris($siteUris));
        }

        if ($clearOnRefresh) {
            Blitz::$plugin->clearCache->clearUris($siteUris);
            Blitz::$plugin->cachePurger->purgeUris($purgeableSiteUris);
        } elseif ($excludedSiteUris !== []) {
            Blitz::$plugin->clearCache->clearUris($excludedSiteUris);
            Blitz::$plugin->cachePurger->purgeUris($excludedSiteUris);
        }

        if ($refreshableSiteUris !== [] && Blitz::$plugin->settings->shouldExpireOnRefresh($forceClear, $forceGenerate)) {
            Blitz::$plugin->expireCache->expireUris($refreshableSiteUris);
        }

        if ($siteUris !== [] && Blitz::$plugin->settings->shouldGenerateOnRefresh($forceGenerate)) {
            if ($refreshableSiteUris !== []) {
                Blitz::$plugin->cacheGenerator->generateUris($refreshableSiteUris);
            }

            DeployerHelper::deployRefreshUris($refreshableSiteUris, $excludedSiteUris);
        }

        if ($excludedSiteUris !== []) {
            Blitz::$plugin->flushCache->flushUris($excludedSiteUris);
        }

        if ($purgeableSiteUris !== [] && Blitz::$plugin->settings->shouldPurgeAfterRefresh($forceClear)) {
            Blitz::$plugin->cachePurger->purgeUris($purgeableSiteUris);
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_REFRESH_CACHE)) {
            $this->trigger(self::EVENT_AFTER_REFRESH_CACHE, $event);
        }
    }

    /**
     * Refreshes the entire cache, respecting the “Refresh Mode”.
     */
    public function refreshAll(): void
    {
        $event = new RefreshCacheEvent();
        $this->trigger(self::EVENT_BEFORE_REFRESH_ALL_CACHE, $event);

        if (!$event->isValid) {
            return;
        }

        $clearOnRefresh = Blitz::$plugin->settings->shouldClearOnRefresh();
        $generateOnRefresh = Blitz::$plugin->settings->shouldGenerateOnRefresh();
        [$siteUris, $excludedSiteUris] = $this->getFullRefreshSiteUris($clearOnRefresh, $generateOnRefresh);
        $event->siteUris = $siteUris;

        if ($clearOnRefresh) {
            Blitz::$plugin->clearCache->clearAll();

            // Some purgers use the cache records to find URLs to purge, including URLs for deleted pages.
            Blitz::$plugin->cachePurger->purgeAll();
            Blitz::$plugin->flushCache->flushAll(isAfterFullClear: true);
        } elseif ($excludedSiteUris !== []) {
            Blitz::$plugin->clearCache->clearUris($excludedSiteUris);
        }

        if (Blitz::$plugin->settings->shouldExpireOnRefresh()) {
            Blitz::$plugin->expireCache->expireAll();
        }

        if ($generateOnRefresh) {
            Blitz::$plugin->cacheGenerator->generateUris($siteUris);
            DeployerHelper::deployRefreshUris($siteUris, $excludedSiteUris);
        }

        if (Blitz::$plugin->settings->shouldPurgeAfterRefresh()) {
            Blitz::$plugin->cachePurger->purgeAll();
        } elseif (!$clearOnRefresh && $excludedSiteUris !== []) {
            Blitz::$plugin->cachePurger->purgeUris($excludedSiteUris);
        }

        if (!$clearOnRefresh && $excludedSiteUris !== []) {
            Blitz::$plugin->flushCache->flushUris($excludedSiteUris);
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_REFRESH_ALL_CACHE)) {
            $this->trigger(self::EVENT_AFTER_REFRESH_ALL_CACHE, $event);
        }
    }

    /**
     * Collects the URIs to generate and the excluded URIs to remove before a full refresh flushes any records.
     *
     * @return array{list<SiteUriModel>, list<SiteUriModel>}
     */
    public function getFullRefreshSiteUris(bool $clearOnRefresh, bool $generateOnRefresh): array
    {
        if (!$generateOnRefresh) {
            return [[], $clearOnRefresh ? [] : $this->getExcludedCachedSiteUris()];
        }

        [$siteUris, $excludedSiteUris] = $this->getRefreshableAndExcludedSiteUris(SiteUriHelper::getAllSiteUrisWithCustomSiteUris());

        if (!$clearOnRefresh || !Blitz::$plugin->deployer->isDummy) {
            // A URI can appear in both the custom URI settings and the cache records.
            $excludedSiteUris = array_values(ArrayHelper::index(
                array_merge($excludedSiteUris, $this->getExcludedCachedSiteUris()),
                static fn(SiteUriModel $siteUri): string => $siteUri->siteId . ':' . $siteUri->uri,
            ));
        }

        return [$siteUris, $excludedSiteUris];
    }

    /**
     * Returns the refreshable and excluded site URIs, in that order.
     *
     * @param SiteUriModel[] $siteUris
     * @return array{list<SiteUriModel>, list<SiteUriModel>}
     */
    public function getRefreshableAndExcludedSiteUris(array $siteUris): array
    {
        $excludedPatterns = Blitz::$plugin->settings->excludedUriPatterns;
        if ($excludedPatterns === []) {
            return [array_values($siteUris), []];
        }

        $cacheRequest = Blitz::$plugin->cacheRequest;

        $refreshableSiteUris = [];
        $excludedSiteUris = [];
        foreach ($siteUris as $siteUri) {
            if (!$cacheRequest->getIsCachedInclude(mb_strtolower($siteUri->uri))
                && $cacheRequest->matchesUriPatterns($siteUri, $excludedPatterns)) {
                $excludedSiteUris[] = $siteUri;
            } else {
                $refreshableSiteUris[] = $siteUri;
            }
        }

        return [$refreshableSiteUris, $excludedSiteUris];
    }

    /**
     * Returns cached site URIs matching excluded URI patterns.
     *
     * @return SiteUriModel[]
     */
    public function getExcludedCachedSiteUris(): array
    {
        if (Blitz::$plugin->settings->excludedUriPatterns === []) {
            return [];
        }

        $excludedSiteUris = [];
        $query = CacheRecord::find()->select(['siteId', 'uri'])->asArray();
        foreach ($query->batch() as $rows) {
            $siteUris = array_map(static fn(array $row): SiteUriModel => new SiteUriModel($row), $rows);
            [, $excludedBatch] = $this->getRefreshableAndExcludedSiteUris($siteUris);
            array_push($excludedSiteUris, ...$excludedBatch);
        }

        return $excludedSiteUris;
    }

    /**
     * Refreshes a site.
     */
    public function refreshSite(int $siteId): void
    {
        $event = new RefreshSiteCacheEvent(['siteId' => $siteId]);
        $this->trigger(self::EVENT_BEFORE_REFRESH_SITE_CACHE, $event);

        if (!$event->isValid) {
            return;
        }

        // Get site URIs to generate before flushing the cache
        $siteUris = SiteUriHelper::getSiteUrisForSiteWithCustomSiteUris($siteId);

        $this->refreshSiteUris($siteUris);

        if ($this->hasEventHandlers(self::EVENT_AFTER_REFRESH_SITE_CACHE)) {
            $this->trigger(self::EVENT_AFTER_REFRESH_SITE_CACHE, $event);
        }
    }

    /**
     * Refreshes expired site URIs.
     */
    public function refreshExpiredSiteUris(array $siteUris): void
    {
        $cacheIds = SiteUriHelper::getCacheIdsFromSiteUris($siteUris);
        $this->addCacheIds($cacheIds);

        $this->forceRefresh();
    }

    /**
     * Refreshes all expired cache, forcibly generating if not cleared.
     */
    public function refreshExpiredCache(): void
    {
        $cacheIds = Blitz::$plugin->expireCache->getExpiredCacheIds();
        $this->addCacheIds($cacheIds);
        $this->addExpiredElements();

        $this->forceRefresh();
    }

    /**
     * Refreshes all expired elements.
     *
     * @since 4.15.0
     */
    public function refreshExpiredElements(): void
    {
        $this->addExpiredElements();
    }

    /**
     * Refreshes cached URLs.
     *
     * @param string[] $urls
     */
    public function refreshCachedUrls(array $urls): void
    {
        $siteUris = SiteUriHelper::getSiteUrisFromUrls($urls);

        $this->refreshSiteUris($siteUris);
    }

    /**
     * Refreshes cache tags.
     *
     * @param string[] $tags
     */
    public function refreshCacheTags(array $tags): void
    {
        $event = new RefreshCacheTagsEvent(['tags' => $tags]);
        $this->trigger(self::EVENT_BEFORE_REFRESH_CACHE_TAGS, $event);

        if (!$event->isValid) {
            return;
        }

        $tags = $event->tags;

        $cacheIds = Blitz::$plugin->cacheTags->getCacheIds($tags);
        $this->addCacheIds($cacheIds);

        if ($this->hasEventHandlers(self::EVENT_AFTER_REFRESH_CACHE_TAGS)) {
            $this->trigger(self::EVENT_AFTER_REFRESH_CACHE_TAGS, $event);
        }
    }

    /**
     * Releases generator, deployer and purger jobs.
     */
    public function releaseJobs(): void
    {
        CacheGeneratorHelper::releaseGeneratorJobs();
        DeployerHelper::releaseDeployerJobs();
        CachePurgerHelper::releasePurgerJobs();
    }

    /**
     * Adds expired elements to invalidate.
     */
    private function addExpiredElements(): void
    {
        /** @var ElementExpiryDateRecord[] $elementExpiryDates */
        $elementExpiryDates = ElementExpiryDateRecord::find()
            ->where(['<=', 'expiryDate', Db::prepareDateForDb('now')])
            ->all();

        $elementsService = Craft::$app->getElements();

        foreach ($elementExpiryDates as $elementExpiryDate) {
            $element = $elementsService->getElementById($elementExpiryDate->elementId, null, '*');

            // Do this before invalidating the element so that other expiry dates will be saved
            $elementExpiryDate->delete();

            if ($element !== null) {
                $this->addElement($element);
            }
        }
    }

    /**
     * Causes the cache to be forcibly generated if it will not be cleared.
     */
    private function forceRefresh(): void
    {
        $this->forceGenerate = !Blitz::$plugin->settings->shouldClearOnRefresh();
    }
}
