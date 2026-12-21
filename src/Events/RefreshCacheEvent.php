<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Events;

use craft\events\CancelableEvent;
use PutYourLightsOn\Blitz\Models\SiteUriModel;

class RefreshCacheEvent extends CancelableEvent
{
    /**
     * @var SiteUriModel[]
     */
    public array $siteUris = [];
}
