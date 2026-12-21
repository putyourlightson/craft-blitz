<?php

namespace PutYourLightsOn\Blitz\Events;

use PutYourLightsOn\Blitz\Data\SiteUri;

readonly class PagesRefreshed
{
    /** @param list<SiteUri> $siteUris @param list<SiteUri> $retiredUris */
    public function __construct(public array $siteUris, public array $retiredUris)
    {
    }
}
