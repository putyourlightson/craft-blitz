<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Queue;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Support\Url;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Generate\CacheGenerator;
use PutYourLightsOn\Blitz\Settings;

use function CraftCms\Cms\t;

class GeneratePages extends Job
{
    public int $tries;

    public function __construct(Settings $settings)
    {
        parent::__construct();
        $this->tries = $settings->maxRetryAttempts;
        $this->timeout = $settings->queueJobTtr;
        $this->queue = Cms::config()->queue->lowPriorityName;
    }

    public function handle(DriverQueue $driverQueue, Settings $settings, CacheGenerator $generator): void
    {
        if (!$settings->cachingEnabled) {
            return;
        }

        $processed = $driverQueue->process('cacheGenerator', 'generateUrisWithProgress', function(array $siteUris) use ($generator) {
            $siteUris = array_filter($siteUris, fn(SiteUri $siteUri) =>
                !Url::isAbsoluteUrl($siteUri->uri) && !Url::isProtocolRelativeUrl($siteUri->uri)
            );
            $urls = array_values(array_map(fn(SiteUri $siteUri) => $siteUri->getUrl(), $siteUris));
            $generator->generate(
                $urls,
                fn(int $count, int $total) => $this->setProgress((int)($count * 100 / $total)),
            );
        }, max(1, $settings->driverJobBatchSize));

        if ($driverQueue->getPendingCount('cacheGenerator', 'generateUrisWithProgress') > 0) {
            self::dispatch($settings)->delay($processed ? 0 : 1);
        }
    }

    protected function defaultDescription(): string
    {
        return t('Generating Blitz cache', category: 'blitz');
    }
}
