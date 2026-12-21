<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Storage;

use Illuminate\Cache\Repository;
use PutYourLightsOn\Blitz\Data\SiteUri;
use RuntimeException;

/** Shared page encoding for the Redis and database drivers. */
abstract readonly class RepositoryStorage implements CacheStorage
{
    protected function __construct(
        private Repository $cache,
        public bool $compressCachedValues,
        private bool $textOnly = false,
    ) {
    }

    public function get(SiteUri $siteUri): ?string
    {
        return $this->contents($siteUri, false);
    }

    public function getCompressed(SiteUri $siteUri): ?string
    {
        return $this->contents($siteUri, true);
    }

    public function save(string $value, SiteUri $siteUri, ?int $duration = null, bool $allowEncoding = true): void
    {
        $gzip = $allowEncoding && $this->compressCachedValues && function_exists('gzencode')
            ? gzencode($value)
            : false;
        $body = $gzip === false ? $value : $gzip;
        // Compressed or binary output may be invalid in the database cache table’s text column.
        $encoded = $this->textOnly && ($gzip !== false || str_contains($body, "\0") || !mb_check_encoding($body, 'UTF-8'));

        $this->cache->put($this->key($siteUri), [
            'body' => $encoded ? base64_encode($body) : $body,
            'compressed' => $gzip !== false,
            'encoded' => $encoded,
        ], $duration ?: null);
    }

    public function deleteUris(array $siteUris): void
    {
        $this->cache->deleteMultiple(array_map($this->key(...), $siteUris));
    }

    public function deleteAll(): void
    {
        if (!$this->cache->flush()) {
            throw new RuntimeException('Blitz could not clear its page cache.');
        }
    }

    private function contents(SiteUri $siteUri, bool $compressed): ?string
    {
        $entry = $this->cache->get($this->key($siteUri));
        if ($entry === null || ($compressed && !$entry['compressed'])) {
            return null;
        }

        $body = $entry['encoded'] ? base64_decode($entry['body'], true) : $entry['body'];
        if ($body !== false && $entry['compressed'] && !$compressed) {
            $body = gzdecode($body);
        }

        return $body === false ? null : $body;
    }

    private function key(SiteUri $siteUri): string
    {
        return md5((int)$siteUri->siteId . ':' . $siteUri->uri);
    }
}
