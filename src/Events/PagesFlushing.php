<?php

namespace PutYourLightsOn\Blitz\Events;

use CraftCms\Cms\Shared\Concerns\ValidatableEvent;
use PutYourLightsOn\Blitz\Data\SiteUri;

class PagesFlushing
{
    use ValidatableEvent;

    /** @param list<SiteUri> $siteUris */
    public function __construct(public array $siteUris, public readonly bool $all)
    {
    }
}
