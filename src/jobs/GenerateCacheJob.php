<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\jobs;

use Craft;
use craft\helpers\Queue as QueueHelper;
use craft\queue\BaseJob;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\helpers\CacheGeneratorHelper;
use putyourlightson\blitz\helpers\DriverQueueHelper;
use yii\queue\Queue;
use yii\queue\RetryableJobInterface;

/**
 * @since 4.14.0
 */
class GenerateCacheJob extends BaseJob implements RetryableJobInterface
{
    /**
     * Used to set the progress on the appropriate queue.
     *
     * @see self::setProgressHandler()
     */
    private Queue $queue;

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
     * Generates the cache for a batch of site URIs in one go.
     */
    public function execute($queue): void
    {
        $this->queue = $queue;
        $processedCount = DriverQueueHelper::process(CacheGeneratorHelper::DRIVER_ID, 'generateUrisWithProgress',
            fn(array $siteUris) => Blitz::$plugin->cacheGenerator->generateUrisWithProgress($siteUris, [$this, 'setProgressHandler']),
            Blitz::$plugin->settings->driverJobBatchSize,
        );

        $priority = DriverQueueHelper::getPendingPriority(CacheGeneratorHelper::DRIVER_ID, 'generateUrisWithProgress');
        if ($priority !== null) {
            // Leave a replacement in case a second reservation releases the lock holder's job before it fails.
            $delay = $processedCount === null ? 1 : 0;
            // Continue generation before deployment jobs at the same priority.
            $nextJob = new self([
                'description' => $this->description,
            ]);
            QueueHelper::push($nextJob, $priority - 1, $delay, $this->getTtr(), $queue);
        }
    }

    /**
     * Handles setting the progress.
     */
    public function setProgressHandler(int $count, int $total, string $label = null): void
    {
        $progress = $total > 0 ? ($count / $total) : 0;

        $this->setProgress($this->queue, $progress, $label);
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): string
    {
        return Craft::t('blitz', 'Generating Blitz cache');
    }
}
