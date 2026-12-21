<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Events;

use craft\base\Event;
use PutYourLightsOn\Blitz\Models\SiteUriModel;

class SiteUriEvent extends Event
{
    /**
     * @var SiteUriModel
     */
    public SiteUriModel $siteUri;
}
