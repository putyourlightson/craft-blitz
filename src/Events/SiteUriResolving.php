<?php

namespace PutYourLightsOn\Blitz\Events;

use Illuminate\Http\Request;
use PutYourLightsOn\Blitz\Data\SiteUri;

class SiteUriResolving
{
    public function __construct(public readonly Request $request, public ?SiteUri $siteUri)
    {
    }
}
