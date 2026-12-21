<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Purge;

use PutYourLightsOn\Blitz\Data\SiteUri;

interface CachePurger
{
    public function purgeAll(): void;

    /** @param list<SiteUri> $siteUris */
    public function purgeUris(array $siteUris): void;
}
