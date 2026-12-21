<?php

namespace PutYourLightsOn\Blitz\Events;

use PutYourLightsOn\Blitz\Data\SiteUri;

readonly class PagesFlushed
{
    /** @param list<SiteUri> $siteUris */
    public function __construct(public array $siteUris, public bool $all)
    {
    }
}
