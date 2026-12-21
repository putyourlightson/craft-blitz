<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Storage;

use PutYourLightsOn\Blitz\Data\SiteUri;

class DummyStorage implements CacheStorage
{
    public function get(SiteUri $siteUri): ?string
    {
        return null;
    }

    public function getCompressed(SiteUri $siteUri): ?string
    {
        return null;
    }

    public function save(string $value, SiteUri $siteUri, ?int $duration = null, bool $allowEncoding = true): void
    {
    }

    public function deleteUris(array $siteUris): void
    {
    }

    public function deleteAll(): void
    {
    }
}
