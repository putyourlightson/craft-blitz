<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\drivers\storage;

use Craft;
use craft\helpers\App;
use craft\helpers\FileHelper;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\events\RefreshCacheEvent;
use putyourlightson\blitz\helpers\FilePathHelper;
use putyourlightson\blitz\helpers\SiteUriHelper;
use putyourlightson\blitz\models\SettingsModel;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\services\CacheRequestService;
use yii\base\ErrorException;
use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\log\Logger;

/**
 * The recommended cache storage method, due to its simplicity and performance,
 * especially when used with server rewrites.
 *
 * @property-read null|string $settingsHtml
 */
class FileStorage extends BaseCacheStorage
{
    /*
     * @const int
     */
    public const MAX_FILE_PATH_SEGMENT_LENGTH = FilePathHelper::MAX_SEGMENT_LENGTH;

    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return Craft::t('blitz', 'Blitz File Storage');
    }

    /**
     * @var string The storage folder path.
     */
    public string $folderPath = '@webroot/cache/blitz';

    /**
     * @var bool Whether cached files may be counted.
     */
    public bool $countCachedFiles = true;

    /**
     * @var string
     */
    private string $cacheFolderPath;

    /**
     * @var array
     */
    private array $sitePaths = [];

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        if (!empty($this->folderPath)) {
            $this->cacheFolderPath = FileHelper::normalizePath(
                App::parseEnv($this->folderPath)
            );
        }
    }

    /**
     * @inheritdoc
     */
    public function get(SiteUriModel $siteUri): ?string
    {
        $filePaths = $this->getFilePaths($siteUri);

        foreach ($filePaths as $filePath) {
            if (is_file($filePath)) {
                return file_get_contents($filePath);
            }
        }

        return null;
    }

    /**
     * @inheritdoc
     */
    public function getCompressed(SiteUriModel $siteUri): ?string
    {
        $filePaths = $this->getFilePaths($siteUri);

        foreach ($filePaths as $filePath) {
            $filePath .= '.gz';
            if (FilePathHelper::isWithinLengthLimits($filePath) && is_file($filePath)) {
                return file_get_contents($filePath);
            }
        }

        return null;
    }

    /**
     * @inheritdoc
     */
    public function save(string $value, SiteUriModel $siteUri, int $duration = null, bool $allowEncoding = true): void
    {
        $filePaths = $this->getFilePaths($siteUri);

        if (empty($filePaths)) {
            return;
        }

        foreach ($filePaths as $filePath) {
            $this->saveToFile($filePath, $value);

            if ($allowEncoding && $this->canCompressCachedValues()) {
                $this->saveToFile($filePath . '.gz', gzencode($value));
            }
        }
    }

    /**
     * @inheritdoc
     */
    public function deleteUris(array $siteUris): void
    {
        $event = new RefreshCacheEvent(['siteUris' => $siteUris]);
        $this->trigger(self::EVENT_BEFORE_DELETE_URIS, $event);

        if (!$event->isValid) {
            return;
        }

        foreach ($siteUris as $siteUri) {
            $filePaths = $this->getFilePaths($siteUri);

            foreach ($filePaths as $filePath) {
                $this->delete($filePath);
            }
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_DELETE_URIS)) {
            $this->trigger(self::EVENT_AFTER_DELETE_URIS, $event);
        }
    }

    /**
     * @inheritdoc
     */
    public function deleteAll(): void
    {
        $event = new RefreshCacheEvent();
        $this->trigger(self::EVENT_BEFORE_DELETE_ALL, $event);

        if (!$event->isValid) {
            return;
        }

        if (empty($this->cacheFolderPath)) {
            return;
        }

        try {
            FileHelper::removeDirectory($this->cacheFolderPath);
        } catch (ErrorException $exception) {
            Blitz::$plugin->log($exception->getMessage(), [], Logger::LEVEL_ERROR);
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_DELETE_ALL)) {
            $this->trigger(self::EVENT_AFTER_DELETE_ALL, $event);
        }
    }

    /**
     * @inheritdoc
     */
    public function getUtilityHtml(): string
    {
        if ($this->countCachedFiles === false) {
            return '';
        }

        return Craft::$app->getView()->renderTemplate('blitz/_drivers/storage/file/utility', [
            'sites' => $this->getSitePageCount(),
        ]);
    }

    /**
     * @inheritdoc
     */
    public function getWidgetHtml(): string
    {
        if ($this->countCachedFiles === false) {
            return '';
        }

        return Craft::$app->getView()->renderTemplate('blitz/_drivers/storage/file/widget', [
            'sites' => $this->getSitePageCount(),
        ]);
    }

    /**
     * @inheritdoc
     */
    public function getSettingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('blitz/_drivers/storage/file/settings', [
            'driver' => $this,
            'gzipSupported' => function_exists('gzencode'),
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }

    /**
     * Returns the file paths for the provided site ID and URI.
     *
     * @return string[]
     */
    public function getFilePaths(SiteUriModel $siteUri): array
    {
        $sitePath = $this->getSitePath($siteUri->siteId);

        if (empty($sitePath)) {
            return [];
        }

        if ($this->hasInvalidQueryString($siteUri->uri)) {
            return [];
        }

        $uri = $siteUri->uri;

        // Same-page rewrites ignore the query parameter used to route cached includes.
        if (str_starts_with($uri, CacheRequestService::CACHED_INCLUDE_PREFIX)
            && Blitz::$plugin->settings->queryStringCaching === SettingsModel::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE
        ) {
            $uri = explode('?', $uri, 2)[0];
        }

        $filePath = $this->getNormalizedFilePath($sitePath, $uri);

        // Ensure the file path is a subpath of the site path
        if (!FileHelper::isWithin($filePath, $sitePath)) {
            return [];
        }

        $filePaths = FilePathHelper::isWithinLengthLimits($filePath) ? [$filePath] : [];

        /**
         * If the filename includes URL encoded characters, create a copy with the characters decoded.
         * Use `rawurldecode()` which does not decode plus symbols ('+') into spaces (`urldecode()` does).
         *
         * Solves:
         * https://github.com/putyourlightson/craft-blitz/issues/222
         * https://github.com/putyourlightson/craft-blitz/issues/224
         * https://github.com/putyourlightson/craft-blitz/issues/252
         *
         * Similar issue: https://www.drupal.org/project/boost/issues/1398578
         * Solution: https://www.drupal.org/files/issues/boost-n1398578-19.patch
         */
        $decodedUri = rawurldecode($uri);
        $decodedFilePath = $this->getNormalizedFilePath($sitePath, $decodedUri);
        if ($decodedFilePath !== $filePath
            && FileHelper::isWithin($decodedFilePath, $sitePath)
            && FilePathHelper::isWithinLengthLimits($decodedFilePath)
        ) {
            $filePaths[] = $decodedFilePath;
        }

        return $filePaths;
    }

    /**
     * Returns the site path for the provided site ID.
     */
    public function getSitePath(int $siteId): ?string
    {
        if (!empty($this->sitePaths[$siteId])) {
            return $this->sitePaths[$siteId];
        }

        if (empty($this->cacheFolderPath)) {
            return null;
        }

        // Get the site host and path from the site’s base URL.
        $site = Craft::$app->getSites()->getSiteById($siteId, true);
        if ($site === null) {
            return null;
        }

        $siteUrl = Craft::getAlias($site->getBaseUrl());
        $siteHostPath = preg_replace('/^(http|https):\/\//i', '', $siteUrl);

        // Remove colons in path, for port numbers for example.
        // https://github.com/putyourlightson/craft-blitz/issues/369
        $siteHostPath = str_replace(':', '', $siteHostPath);

        $this->sitePaths[$siteId] = FileHelper::normalizePath($this->cacheFolderPath . '/' . $siteHostPath);

        return $this->sitePaths[$siteId];
    }

    /**
     * Returns the number of cached pages in the provided path.
     */
    public function getCachedPageCount(string $path): int
    {
        if (!$this->countCachedFiles) {
            return 0;
        }

        if (!is_dir($path)) {
            return 0;
        }

        return count(FileHelper::findFiles($path, [
            'except' => [CacheRequestService::CACHED_INCLUDE_PREFIX . '*/'],
            'only' => ['index.html'],
        ]));
    }

    /**
     * Returns the number of cached includes in the provided path.
     */
    public function getCachedIncludeCount(string $path): int
    {
        if (!$this->countCachedFiles) {
            return 0;
        }

        if (!is_dir($path)) {
            return 0;
        }

        return count(FileHelper::findDirectories($path, [
            'filter' => fn($path) => str_starts_with(basename($path), CacheRequestService::CACHED_INCLUDE_PREFIX),
            'recursive' => false,
        ]));
    }

    /**
     * @inheritdoc
     */
    protected function defineRules(): array
    {
        return [
            [['folderPath'], 'required'],
        ];
    }

    /**
     * Returns cached page and include counts for each site.
     */
    public function getSitePageCount(): array
    {
        $sites = [];

        $allSites = Craft::$app->getSites()->getAllSites();

        foreach ($allSites as $site) {
            $sitePath = $this->getSitePath($site->id);
            if (!empty($sitePath)) {
                $sites[$site->id] = [
                    'name' => $site->name,
                    'path' => str_replace($this->cacheFolderPath, $this->folderPath, $sitePath),
                    'pageCount' => $this->getCachedPageCount($sitePath),
                    'includeCount' => $this->getCachedIncludeCount($sitePath),
                ];
            }
        }

        foreach ($sites as $siteId => &$site) {
            // Check if other site page counts should be reduced from this site
            foreach ($sites as $otherSiteId => $otherSite) {
                if ($otherSiteId == $siteId) {
                    continue;
                }

                if (str_starts_with($otherSite['path'], $site['path'] . '/')) {
                    $site['pageCount'] -= $otherSite['pageCount'];
                }
            }
        }

        return $sites;
    }

    private function getNormalizedFilePath(string $sitePath, string $uri): string
    {
        $uri = SiteUriHelper::encodeQueryString($uri);
        $uriPath = str_replace('?', '/', $uri);

        return FileHelper::normalizePath($sitePath . '/' . $uriPath . '/index.html');
    }

    private function hasInvalidQueryString(string $uri): bool
    {
        if (!str_contains($uri, '?')) {
            return false;
        }

        // Ensure that the query string path is at least one level deep
        // https://github.com/putyourlightson/craft-blitz/issues/343
        $queryString = substr($uri, strpos($uri, '?') + 1);
        $queryString = rawurldecode($queryString);
        $queryStringPath = FileHelper::normalizePath($queryString);

        if (empty($queryStringPath) || str_starts_with($queryStringPath, '.')) {
            return true;
        }

        return false;
    }

    /**
     * Saves the cached value to a file path.
     */
    private function saveToFile(string $filePath, string $value): void
    {
        if (!FilePathHelper::isWithinLengthLimits($filePath)) {
            return;
        }

        try {
            FileHelper::writeToFile($filePath, $value);
        } catch (Exception|ErrorException|InvalidArgumentException $exception) {
            Blitz::$plugin->log($exception->getMessage(), [], Logger::LEVEL_ERROR);
        }
    }

    /**
     * Deletes the cached values for a file path.
     */
    private function delete(string $filePath): void
    {
        $this->deleteIfExists($filePath);
        if (FilePathHelper::isWithinLengthLimits($filePath . '.gz')) {
            $this->deleteIfExists($filePath . '.gz');
        }
    }

    /**
     * Deletes a file if it exists.
     */
    private function deleteIfExists(string $filePath): void
    {
        if (file_exists($filePath)) {
            FileHelper::unlink($filePath);
        }
    }
}
