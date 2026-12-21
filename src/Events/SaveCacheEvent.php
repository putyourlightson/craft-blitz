<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Events;

use craft\events\CancelableEvent;
use PutYourLightsOn\Blitz\Models\SiteUriModel;

class SaveCacheEvent extends CancelableEvent
{
    /**
     * @var string
     */
    public string $output;

    /**
     * @var SiteUriModel
     */
    public SiteUriModel $siteUri;

    /**
     * @var int|null
     */
    public ?int $duration = null;

    /**
     * @var bool
     */
    public bool $allowEncoding = true;
}
