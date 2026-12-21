<?php

namespace PutYourLightsOn\Blitz\Storage;

use PutYourLightsOn\Blitz\Data\SiteUri;

interface CacheStorage
{
    public function get(SiteUri $siteUri): ?string;

    public function getCompressed(SiteUri $siteUri): ?string;

    public function save(string $value, SiteUri $siteUri, ?int $duration = null, bool $allowEncoding = true): void;

    /** @param list<SiteUri> $siteUris */
    public function deleteUris(array $siteUris): void;

    public function deleteAll(): void;
}
