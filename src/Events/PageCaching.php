<?php

namespace PutYourLightsOn\Blitz\Events;

use CraftCms\Cms\Shared\Concerns\ValidatableEvent;
use DateTimeInterface;
use PutYourLightsOn\Blitz\Data\SiteUri;

class PageCaching
{
    use ValidatableEvent;

    /** @param list<string> $tags */
    public function __construct(
        public SiteUri $siteUri,
        public string $output,
        public array $tags,
        public ?DateTimeInterface $expiry,
        public ?int $duration,
    ) {
    }
}
