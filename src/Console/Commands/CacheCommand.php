<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Console\Commands;

use CraftCms\Cms\Site\Sites;
use Illuminate\Console\Command;
use PutYourLightsOn\Blitz\Queue\ElementExpiryDates;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Queue\SiteUris;
use PutYourLightsOn\Blitz\Storage\CacheStorage;
use PutYourLightsOn\Blitz\Storage\PageCache;

class CacheCommand extends Command
{
    protected $signature = 'blitz:cache
        {operation : clear, flush, generate, purge, deploy, refresh, refresh-expired, refresh-expired-elements, or generate-expiry-dates}
        {--site= : Limit an operation to a site ID}
        {--url=* : Limit an operation to these URLs or wildcard patterns}
        {--tag=* : Limit an operation to pages with these cache tags}';

    protected $description = 'Manage the Blitz page cache';

    public function handle(
        PageCache $cache,
        CacheStorage $storage,
        RefreshPages $refresh,
        SiteUris $uris,
        Sites $sites,
        ElementExpiryDates $expiryDates,
    ): int {
        $operation = $this->argument('operation');
        $site = $this->option('site');
        $urls = $this->option('url');
        $tags = $this->option('tag');
        $siteId = $site === null ? null : filter_var($site, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($siteId === false || ($siteId !== null && $sites->getSiteById($siteId) === null)) {
            $this->error('Supply a valid site ID.');

            return self::FAILURE;
        }
        if (array_any([...$urls, ...$tags], fn(string $value) => trim($value) === '')
            || (int)($siteId !== null) + (int)($urls !== []) + (int)($tags !== []) > 1
        ) {
            $this->error('Supply one scope using a site ID, URLs, or tags.');

            return self::FAILURE;
        }
        if (($siteId !== null || $urls !== [] || $tags !== []) && !in_array($operation, ['clear', 'flush', 'generate', 'purge', 'refresh'], true)) {
            $this->error('This operation does not accept a scope.');

            return self::FAILURE;
        }
        $scope = match (true) {
            $siteId !== null => $uris->all($siteId),
            $urls !== [] => $uris->fromUrls($urls),
            $tags !== [] => $uris->tagged($tags),
            default => null,
        };

        switch ($operation) {
            case 'clear':
                if ($scope === null) {
                    $cache->clearAll();
                } else {
                    $storage->deleteUris($scope);
                }
                break;
            case 'flush':
                $cache->flush($scope);
                break;
            case 'generate':
                $refresh->generate($scope ?? $uris->all());
                break;
            case 'purge':
                $refresh->purge($scope);
                break;
            case 'deploy':
                $refresh->deploy($uris->all());
                break;
            case 'refresh':
                if ($scope === null) {
                    $refresh->refreshAll();
                } else {
                    $refresh->refresh($scope);
                }
                break;
            case 'refresh-expired':
                $expiryDates->refresh(includeExpiredPages: true);
                break;
            case 'refresh-expired-elements':
                $expiryDates->refresh();
                break;
            case 'generate-expiry-dates':
                $expiryDates->generate();
                break;
            default:
                $this->error('Unknown cache operation.');

                return self::FAILURE;
        }

        $this->info('Blitz cache operation completed.');

        return self::SUCCESS;
    }
}
