<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Queue;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Queue\Job;
use PutYourLightsOn\Blitz\Purge\CachePurger;
use PutYourLightsOn\Blitz\Settings;

use function CraftCms\Cms\t;

class PurgePages extends Job
{
    public int $tries;

    public function __construct(Settings $settings, public bool $all = false)
    {
        parent::__construct();
        $this->tries = $settings->maxRetryAttempts;
        $this->timeout = $settings->queueJobTtr;
        $this->queue = Cms::config()->queue->lowPriorityName;
    }

    public function handle(DriverQueue $queue, CachePurger $purger, Settings $settings): void
    {
        if ($this->all) {
            $purger->purgeAll();
            $this->setProgress(100);

            return;
        }

        $processed = $queue->process('cachePurger', 'purgeUrisWithProgress', $purger->purgeUris(...), $settings->driverJobBatchSize);
        if ($processed) {
            $this->setProgress(100);
        }

        if ($queue->getPendingCount('cachePurger', 'purgeUrisWithProgress') > 0) {
            self::dispatch($settings)->delay($processed ? 0 : 1);
        }
    }

    protected function defaultDescription(): string
    {
        return t('Purging Blitz cache', category: 'blitz');
    }
}
