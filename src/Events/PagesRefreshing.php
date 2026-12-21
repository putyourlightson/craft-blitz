<?php

namespace PutYourLightsOn\Blitz\Events;

use CraftCms\Cms\Shared\Concerns\ValidatableEvent;
use PutYourLightsOn\Blitz\Data\SiteUri;

class PagesRefreshing
{
    use ValidatableEvent;

    /** @param list<SiteUri> $siteUris @param list<SiteUri> $retiredUris */
    public function __construct(
        public array $siteUris,
        public array $retiredUris,
        public readonly bool $all = false,
    ) {
    }
}
