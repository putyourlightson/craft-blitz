<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Deploy;

use PutYourLightsOn\Blitz\Data\SiteUri;

interface Deployer
{
    /** @param list<SiteUri> $siteUris */
    public function deployUris(array $siteUris, bool $delete = false): void;
}
