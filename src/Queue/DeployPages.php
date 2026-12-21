<?php

namespace PutYourLightsOn\Blitz\Queue;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Queue\Job;
use PutYourLightsOn\Blitz\Deploy\Deployer;
use PutYourLightsOn\Blitz\Settings;

use function CraftCms\Cms\t;

class DeployPages extends Job
{
    public int $tries;

    public function __construct(Settings $settings, public bool $delete = false)
    {
        parent::__construct();
        $this->tries = $settings->maxRetryAttempts;
        $this->timeout = $settings->queueJobTtr;
        $this->queue = Cms::config()->queue->lowPriorityName;
    }

    public function handle(DriverQueue $queue, Deployer $deployer, Settings $settings): void
    {
        $method = $this->delete ? 'deleteUrisWithProgress' : 'deployUrisWithProgress';
        $processed = $queue->process('deployer', $method, fn(array $uris) => $deployer->deployUris($uris, $this->delete));
        if ($processed) {
            $this->setProgress(100);
        }

        if ($queue->getPendingCount('deployer', $method) > 0) {
            self::dispatch($settings, $this->delete)->delay($processed ? 0 : 1);
        }
    }

    protected function defaultDescription(): string
    {
        return t('Deploying Blitz cache', category: 'blitz');
    }
}
