<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Drivers\Storage;

use PutYourLightsOn\Blitz\Models\SiteUriModel;

interface CacheStorageInterface
{
    /**
     * Returns the cached value for the provided site URI.
     */
    public function get(SiteUriModel $siteUri): ?string;

    /**
     * Returns the compressed cached value for the provided site URI.
     *
     * @since 4.5.0
     */
    public function getCompressed(SiteUriModel $siteUri): ?string;

    /**
     * Saves the cache value for the provided site URI.
     */
    public function save(string $value, SiteUriModel $siteUri, int $duration = null, bool $allowEncoding = true): void;

    /**
     * Deletes the cache values for the provided site URIs.
     *
     * @param SiteUriModel[] $siteUris
     */
    public function deleteUris(array $siteUris): void;

    /**
     * Deletes all cached values.
     */
    public function deleteAll(): void;

    /**
     * Returns the utility HTML.
     */
    public function getUtilityHtml(): string;

    /**
     * Returns the widget HTML.
     */
    public function getWidgetHtml(): string;

    /**
     * Returns whether cached values can be compressed.
     */
    public function canCompressCachedValues(): bool;
}
