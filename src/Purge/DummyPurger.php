<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Purge;

class DummyPurger implements CachePurger
{
    public function purgeAll(): void
    {
    }

    public function purgeUris(array $siteUris): void
    {
    }
}
