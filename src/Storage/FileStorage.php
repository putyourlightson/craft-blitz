<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Storage;

use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\File;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Settings;
use Symfony\Component\Finder\Finder;

class FileStorage implements CacheStorage
{
    public const int MAX_FILE_PATH_SEGMENT_LENGTH = 255;
    private const string CACHED_INCLUDE_PREFIX = '_cached_include_';

    /** @var array<int, string> */
    private array $sitePaths = [];
    private readonly string $cacheFolderPath;

    public function __construct(
        private readonly Sites $sites,
        private readonly Settings $settings,
        public readonly string $folderPath = '@webroot/cache/blitz',
        public readonly bool $compressCachedValues = false,
        public readonly bool $countCachedFiles = true,
    ) {
        $path = Env::parse($folderPath);
        $this->cacheFolderPath = $path ? File::absolutePath($path) : '';
    }

    public function get(SiteUri $siteUri): ?string
    {
        return $this->getFileContents($siteUri, '');
    }

    public function getCompressed(SiteUri $siteUri): ?string
    {
        return $this->getFileContents($siteUri, '.gz');
    }

    public function save(string $value, SiteUri $siteUri, ?int $duration = null, bool $allowEncoding = true): void
    {
        $compressed = $allowEncoding && $this->compressCachedValues && function_exists('gzencode')
            ? gzencode($value)
            : false;

        foreach ($this->getFilePaths($siteUri) as $filePath) {
            File::makeDirectory(dirname($filePath));
            File::replace($filePath, $value);

            if ($this->isWithinLengthLimits($filePath . '.gz') && $this->isWithin($filePath . '.gz', $this->cacheFolderPath)) {
                if ($compressed !== false) {
                    File::replace($filePath . '.gz', $compressed);
                } else {
                    File::delete($filePath . '.gz');
                }
            }
        }
    }

    public function deleteUris(array $siteUris): void
    {
        foreach ($siteUris as $siteUri) {
            foreach ($this->getFilePaths($siteUri) as $filePath) {
                File::delete($filePath);
                if ($this->isWithinLengthLimits($filePath . '.gz')) {
                    File::delete($filePath . '.gz');
                }
            }
        }
    }

    public function deleteAll(): void
    {
        if ($this->cacheFolderPath !== '' && !is_link($this->cacheFolderPath)) {
            File::deleteDirectory($this->cacheFolderPath);
        }
    }

    /** @return list<string> */
    public function getFilePaths(SiteUri $siteUri): array
    {
        $sitePath = $this->getSitePath((int)$siteUri->siteId);
        if ($sitePath === null || !$this->isWithin($sitePath, $this->cacheFolderPath)) {
            return [];
        }

        $uri = $siteUri->uri;
        if (str_contains($uri, '?')) {
            [$path, $query] = explode('?', $uri, 2);
            $normalizedQuery = File::normalizePath(rawurldecode($query));
            // Query paths need their own directory beneath the page.
            if ($normalizedQuery === '' || str_starts_with($normalizedQuery, '.')) {
                return [];
            }

            if (str_starts_with($path, self::CACHED_INCLUDE_PREFIX)
                && $this->settings->queryStringCaching === Settings::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE
            ) {
                $uri = $path;
            }
        }

        $filePath = $this->normalizeFilePath($sitePath, $uri);
        if (!$this->isWithin($filePath, $sitePath)) {
            return [];
        }

        $paths = $this->isWithinLengthLimits($filePath) ? [$filePath] : [];
        // rawurldecode() retains literal plus signs in paths and query strings.
        $decodedFilePath = $this->normalizeFilePath($sitePath, rawurldecode($uri));
        if ($decodedFilePath !== $filePath
            && $this->isWithin($decodedFilePath, $sitePath)
            && $this->isWithinLengthLimits($decodedFilePath)
        ) {
            $paths[] = $decodedFilePath;
        }

        return $paths;
    }

    public function getSitePath(int $siteId): ?string
    {
        if (isset($this->sitePaths[$siteId])) {
            return $this->sitePaths[$siteId];
        }

        $baseUrl = $this->sites->getSiteById($siteId, true)?->getBaseUrl();
        if ($this->cacheFolderPath === '' || !$baseUrl) {
            return null;
        }

        // Rewrite paths omit the scheme and any colon used by the port.
        $hostPath = str_replace(':', '', preg_replace('/^https?:\/\//i', '', $baseUrl));

        return $this->sitePaths[$siteId] = File::normalizePath($this->cacheFolderPath . '/' . $hostPath);
    }

    /** @return array<int, array{name: string, path: string, pageCount: int, includeCount: int}> */
    public function getSitePageCount(): array
    {
        if (!$this->countCachedFiles) {
            return [];
        }

        $sites = [];
        foreach ($this->sites->getAllSites() as $site) {
            $path = $this->getSitePath($site->id);
            if ($path === null) {
                continue;
            }
            $pageCount = 0;
            $includeCount = 0;
            if (is_dir($path)) {
                $includePath = '~(?:^|/)' . preg_quote(self::CACHED_INCLUDE_PREFIX, '~') . '[^/]*/~';
                $pageCount = Finder::create()->files()->in($path)->notPath($includePath)->name('index.html')->count();
                $includeCount = Finder::create()->directories()->in($path)->depth(0)->name(self::CACHED_INCLUDE_PREFIX . '*')->count();
            }
            $sites[$site->id] = [
                'name' => $site->name,
                'path' => $this->folderPath . substr($path, strlen($this->cacheFolderPath)),
                'pageCount' => $pageCount,
                'includeCount' => $includeCount,
            ];
        }

        // A site mounted beneath another site has its own cached page count.
        foreach ($sites as $siteId => &$site) {
            foreach ($sites as $otherSiteId => $other) {
                if ($siteId !== $otherSiteId && str_starts_with($other['path'], $site['path'] . '/')) {
                    $site['pageCount'] -= $other['pageCount'];
                }
            }
        }

        return $sites;
    }

    private function getFileContents(SiteUri $siteUri, string $suffix): ?string
    {
        foreach ($this->getFilePaths($siteUri) as $filePath) {
            $path = $filePath . $suffix;
            if ($this->isWithinLengthLimits($path) && $this->isWithin($path, $this->cacheFolderPath) && is_file($path)) {
                $value = file_get_contents($path);
                if ($value !== false) {
                    return $value;
                }
            }
        }

        return null;
    }

    private function normalizeFilePath(string $sitePath, string $uri): string
    {
        $parts = explode('?', $uri);
        $query = str_replace(['/', '[', ']'], ['%2F', '%5B', '%5D'], $parts[1] ?? '');

        return File::normalizePath($sitePath . '/' . $parts[0] . '/' . $query . '/index.html');
    }

    private function isWithinLengthLimits(string $path): bool
    {
        return strlen($path) < PHP_MAXPATHLEN && !array_any(
            explode(DIRECTORY_SEPARATOR, $path),
            fn(string $segment) => strlen($segment) > self::MAX_FILE_PATH_SEGMENT_LENGTH,
        );
    }

    private function isWithin(string $path, string $base): bool
    {
        if (str_contains($path, "\0") || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
            return false;
        }

        // Refuse symlinks below the cache root so cache writes cannot leave the intended directory.
        while ($path !== $base) {
            if (is_link($path)) {
                return false;
            }
            $path = dirname($path);
        }

        return true;
    }
}
