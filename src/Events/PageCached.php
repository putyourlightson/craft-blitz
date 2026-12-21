<?php

namespace PutYourLightsOn\Blitz\Events;

use PutYourLightsOn\Blitz\Data\SiteUri;

readonly class PageCached
{
    public function __construct(public SiteUri $siteUri)
    {
    }
}
