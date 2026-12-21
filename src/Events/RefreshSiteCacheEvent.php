<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Events;

class RefreshSiteCacheEvent extends RefreshCacheEvent
{
    /**
     * @var int|null
     */
    public ?int $siteId = null;
}
