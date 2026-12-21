<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Mcp\Capabilities;

use CraftCms\Cms\Mcp\Attributes\RequiresPermission;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\DB;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use PutYourLightsOn\Blitz\Utility\Utilities\CacheUtility;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Deploy\DummyDeployer;
use PutYourLightsOn\Blitz\Purge\DummyPurger;
use PutYourLightsOn\Blitz\Queue\ElementExpiryDates;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Queue\SiteUris;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\CacheStorage;
use PutYourLightsOn\Blitz\Storage\FileStorage;
use PutYourLightsOn\Blitz\Storage\PageCache;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

readonly class CacheTools
{
    public function __construct(
        private Settings $settings,
        private Sites $sites,
        private SiteUris $uris,
        private CacheStorage $storage,
        private PageCache $cache,
        private RefreshPages $refresh,
        private ElementExpiryDates $expiryDates,
    ) {
    }

    #[McpTool(
        name: 'blitz.status',
        description: 'Returns Blitz settings, configured drivers, cache actions, and file cache counts.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('utility:blitz-cache')]
    public function status(): array
    {
        $actions = array_filter(CacheUtility::actions(), fn(string $action) => currentUser()?->can('blitz:' . $action), ARRAY_FILTER_USE_KEY);

        return [
            'cachingEnabled' => $this->settings->cachingEnabled,
            'refreshMode' => $this->settings->refreshMode,
            'cacheStorage' => $this->storage::class,
            'cacheGenerator' => $this->settings->cacheGeneratorType,
            'cachePurger' => $this->settings->cachePurgerType,
            'deployer' => $this->settings->deployerType,
            'actions' => $actions,
            'sites' => $this->storage instanceof FileStorage ? $this->storage->getSitePageCount() : null,
        ];
    }

    #[McpTool(
        name: 'blitz.tags',
        description: 'Returns tags available for scoped Blitz cache operations.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('blitz:refresh-tagged')]
    public function tags(): array
    {
        return ['tags' => DB::table('blitz_cachetags')->distinct()->orderBy('tag')->pluck('tag')->all()];
    }

    #[McpTool(
        name: 'blitz.clear',
        description: 'Deletes cached pages.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:clear')]
    public function clear(): array
    {
        $this->cache->clearAll();

        return $this->success('clear');
    }

    #[McpTool(
        name: 'blitz.clear-site',
        description: 'Deletes cached pages for the specified site.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:clear')]
    public function clearSite(#[Schema(minimum: 1)] int $siteId): array
    {
        $this->storage->deleteUris($this->siteUris($siteId));

        return $this->success('clear-site');
    }

    #[McpTool(
        name: 'blitz.clear-urls',
        description: 'Deletes cached pages matching the specified URLs.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:clear')]
    public function clearUrls(#[Schema(items: ['type' => 'string', 'minLength' => 1], minItems: 1)] array $urls): array
    {
        $this->storage->deleteUris($this->uris->fromUrls($this->values($urls)));

        return $this->success('clear-urls');
    }

    #[McpTool(
        name: 'blitz.clear-tagged',
        description: 'Deletes cached pages with the specified tags.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:clear')]
    public function clearTagged(#[Schema(items: ['type' => 'string', 'minLength' => 1], minItems: 1)] array $tags): array
    {
        $this->storage->deleteUris($this->uris->tagged($this->values($tags)));

        return $this->success('clear-tagged');
    }

    #[McpTool(
        name: 'blitz.generate',
        description: 'Queues cache generation.',
    )]
    #[RequiresPermission('blitz:generate')]
    public function generate(): array
    {
        $this->requireCaching();
        $this->refresh->generate($this->uris->all());

        return $this->success('generate');
    }

    #[McpTool(
        name: 'blitz.generate-site',
        description: 'Queues cache generation for the specified site.',
    )]
    #[RequiresPermission('blitz:generate')]
    public function generateSite(#[Schema(minimum: 1)] int $siteId): array
    {
        $this->requireCaching();
        $this->refresh->generate($this->siteUris($siteId));

        return $this->success('generate-site');
    }

    #[McpTool(
        name: 'blitz.generate-urls',
        description: 'Queues cache generation matching the specified URLs.',
    )]
    #[RequiresPermission('blitz:generate')]
    public function generateUrls(#[Schema(items: ['type' => 'string', 'minLength' => 1], minItems: 1)] array $urls): array
    {
        $this->requireCaching();
        $this->refresh->generate($this->uris->fromUrls($this->values($urls)));

        return $this->success('generate-urls');
    }

    #[McpTool(
        name: 'blitz.generate-tagged',
        description: 'Queues cache generation with the specified tags.',
    )]
    #[RequiresPermission('blitz:generate')]
    public function generateTagged(#[Schema(items: ['type' => 'string', 'minLength' => 1], minItems: 1)] array $tags): array
    {
        $this->requireCaching();
        $this->refresh->generate($this->uris->tagged($this->values($tags)));

        return $this->success('generate-tagged');
    }

    #[McpTool(
        name: 'blitz.purge',
        description: 'Queues deletion of cached pages from the reverse proxy.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:purge')]
    public function purge(): array
    {
        $this->queuePurge();

        return $this->success('purge');
    }

    #[McpTool(
        name: 'blitz.purge-site',
        description: 'Queues deletion of cached pages from the reverse proxy for the specified site.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:purge')]
    public function purgeSite(#[Schema(minimum: 1)] int $siteId): array
    {
        $this->queuePurge($this->siteUris($siteId));

        return $this->success('purge-site');
    }

    #[McpTool(
        name: 'blitz.purge-urls',
        description: 'Queues deletion of cached pages from the reverse proxy matching the specified URLs.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:purge')]
    public function purgeUrls(#[Schema(items: ['type' => 'string', 'minLength' => 1], minItems: 1)] array $urls): array
    {
        $this->queuePurge($this->uris->fromUrls($this->values($urls)));

        return $this->success('purge-urls');
    }

    #[McpTool(
        name: 'blitz.purge-tagged',
        description: 'Queues deletion of cached pages from the reverse proxy with the specified tags.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:purge')]
    public function purgeTagged(#[Schema(items: ['type' => 'string', 'minLength' => 1], minItems: 1)] array $tags): array
    {
        $this->queuePurge($this->uris->tagged($this->values($tags)));

        return $this->success('purge-tagged');
    }

    #[McpTool(
        name: 'blitz.flush',
        description: 'Deletes cache records from the database.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:flush')]
    public function flush(): array
    {
        $this->cache->flush();

        return $this->success('flush');
    }

    #[McpTool(
        name: 'blitz.flush-site',
        description: 'Deletes cache records from the database for the specified site.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:flush')]
    public function flushSite(#[Schema(minimum: 1)] int $siteId): array
    {
        $this->cache->flush($this->siteUris($siteId));

        return $this->success('flush-site');
    }

    #[McpTool(
        name: 'blitz.flush-urls',
        description: 'Deletes cache records from the database matching the specified URLs.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:flush')]
    public function flushUrls(#[Schema(items: ['type' => 'string', 'minLength' => 1], minItems: 1)] array $urls): array
    {
        $this->cache->flush($this->uris->fromUrls($this->values($urls)));

        return $this->success('flush-urls');
    }

    #[McpTool(
        name: 'blitz.flush-tagged',
        description: 'Deletes cache records from the database with the specified tags.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresPermission('blitz:flush')]
    public function flushTagged(#[Schema(items: ['type' => 'string', 'minLength' => 1], minItems: 1)] array $tags): array
    {
        $this->cache->flush($this->uris->tagged($this->values($tags)));

        return $this->success('flush-tagged');
    }

    #[McpTool(
        name: 'blitz.refresh',
        description: 'Refreshes cached pages using the configured refresh mode.',
    )]
    #[RequiresPermission('blitz:refresh')]
    public function refresh(): array
    {
        $this->refresh->refreshAll();

        return $this->success('refresh');
    }

    #[McpTool(
        name: 'blitz.refresh-site',
        description: 'Refreshes cached pages using the configured refresh mode for the specified site.',
    )]
    #[RequiresPermission('blitz:refresh-site')]
    public function refreshSite(#[Schema(minimum: 1)] int $siteId): array
    {
        $this->refresh->refresh($this->siteUris($siteId));

        return $this->success('refresh-site');
    }

    #[McpTool(
        name: 'blitz.refresh-urls',
        description: 'Refreshes cached pages using the configured refresh mode matching the specified URLs.',
    )]
    #[RequiresPermission('blitz:refresh-urls')]
    public function refreshUrls(#[Schema(items: ['type' => 'string', 'minLength' => 1], minItems: 1)] array $urls): array
    {
        $this->refresh->refresh($this->uris->fromUrls($this->values($urls)));

        return $this->success('refresh-urls');
    }

    #[McpTool(
        name: 'blitz.refresh-tagged',
        description: 'Refreshes cached pages using the configured refresh mode with the specified tags.',
    )]
    #[RequiresPermission('blitz:refresh-tagged')]
    public function refreshTagged(#[Schema(items: ['type' => 'string', 'minLength' => 1], minItems: 1)] array $tags): array
    {
        $this->refresh->refresh($this->uris->tagged($this->values($tags)));

        return $this->success('refresh-tagged');
    }

    #[McpTool(name: 'blitz.deploy', description: 'Queues deployment of cached pages.')]
    #[RequiresPermission('blitz:deploy')]
    public function deploy(): array
    {
        $this->requireCaching();
        if ($this->settings->deployerType === DummyDeployer::class) {
            throw new ToolCallException('Deploying is disabled.');
        }
        $this->refresh->deploy($this->uris->all());

        return $this->success('deploy');
    }

    #[McpTool(name: 'blitz.refresh-expired', description: 'Queues regeneration of expired pages.')]
    #[RequiresPermission('blitz:refresh-expired')]
    public function refreshExpired(): array
    {
        $this->refresh->refresh($this->uris->expired(), forceGenerate: true);

        return $this->success('refresh-expired');
    }

    #[McpTool(name: 'blitz.refresh-expired-elements', description: 'Refreshes pages tracking expired elements.')]
    #[RequiresPermission('blitz:refresh-expired')]
    public function refreshExpiredElements(): array
    {
        $this->expiryDates->refresh();

        return $this->success('refresh-expired-elements');
    }

    #[McpTool(name: 'blitz.generate-expiry-dates', description: 'Stores upcoming entry status changes for cache invalidation.')]
    #[RequiresPermission('blitz:generate')]
    public function generateExpiryDates(): array
    {
        $this->expiryDates->generate();

        return $this->success('generate-expiry-dates');
    }

    /** @return list<SiteUri> */
    private function siteUris(int $siteId): array
    {
        if ($siteId < 1 || $this->sites->getSiteById($siteId) === null) {
            throw new ToolCallException('A valid site ID must be provided.');
        }

        return $this->uris->all($siteId);
    }

    /** @return list<string> */
    private function values(array $values): array
    {
        if ($values === [] || array_any($values, fn($value) => !is_string($value) || trim($value) === '')) {
            throw new ToolCallException('Supply at least one non-empty string.');
        }

        return array_values($values);
    }

    /** @param list<SiteUri>|null $siteUris */
    private function queuePurge(?array $siteUris = null): void
    {
        if ($this->settings->cachePurgerType === DummyPurger::class) {
            throw new ToolCallException('Cache purging is disabled.');
        }
        $this->refresh->purge($siteUris);
    }

    private function requireCaching(): void
    {
        if (!$this->settings->cachingEnabled) {
            throw new ToolCallException('Blitz caching is disabled.');
        }
    }

    private function success(string $action): array
    {
        return ['success' => true, 'message' => t(
            'Blitz action “{action}” submitted. Any queued jobs must be processed by the configured Blitz queue.',
            ['action' => $action],
            'blitz',
        )];
    }
}
