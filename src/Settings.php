<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz;

use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\Validation\Rules\EnvValueRule;
use Illuminate\Validation\Rule;
use Override;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Deploy\DummyDeployer;
use PutYourLightsOn\Blitz\Deploy\GitDeployer;
use PutYourLightsOn\Blitz\Generate\HttpGenerator;
use PutYourLightsOn\Blitz\Generate\LocalGenerator;
use PutYourLightsOn\Blitz\Purge\CloudflarePurger;
use PutYourLightsOn\Blitz\Purge\DummyPurger;
use PutYourLightsOn\Blitz\Storage\DummyStorage;
use PutYourLightsOn\Blitz\Storage\FileStorage;

use function CraftCms\Cms\t;

class Settings extends PluginSettings
{
    /**
     * @const int
     */
    public const REFRESH_MODE_EXPIRE = 0;

    /**
     * @const int
     */
    public const REFRESH_MODE_CLEAR = 1;

    /**
     * @const int
     */
    public const REFRESH_MODE_EXPIRE_AND_GENERATE = 2;

    /**
     * @const int
     */
    public const REFRESH_MODE_CLEAR_AND_GENERATE = 3;

    /**
     * @const int
     */
    public const QUERY_STRINGS_DO_NOT_CACHE_URLS = 0;

    /**
     * @const int
     */
    public const QUERY_STRINGS_CACHE_URLS_AS_UNIQUE_PAGES = 1;

    /**
     * @const int
     */
    public const QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE = 2;

    /**
     * @const int
     */
    public const OUTPUT_COMMENTS_CACHED = 2;

    /**
     * @const int
     */
    public const OUTPUT_COMMENTS_SERVED = 3;

    /**
     * With this setting enabled, Blitz will log detailed messages to `storage/logs/blitz.log`.
     */
    public bool $debug = false;

    /**
     * @deprecated since 5.10.0
     */
    public bool $hintsEnabled = false;

    /**
     * With this setting enabled, Blitz will begin caching pages according to the included/excluded URI patterns. Disable this setting to prevent Blitz from caching any new pages.
     */
    public bool $cachingEnabled = false;

    /**
     * With this setting enabled, Blitz will refresh cached pages whenever content changes or an integration triggers it. Disable this setting to prevent Blitz from refreshing cached pages.
     */
    public bool $refreshCacheEnabled = true;

    /**
     * Determines when and how the cache should be refreshed.
     *
     * - `self::REFRESH_MODE_CLEAR_AND_GENERATE`: Clear the cache and regenerate in a queue job
     * - `self::REFRESH_MODE_EXPIRE_AND_GENERATE`: Expire the cache and regenerate in a queue job
     * - `self::REFRESH_MODE_CLEAR`: Clear the cache, regenerate manually or organically
     * - `self::REFRESH_MODE_EXPIRE`: Expire the cache, regenerate manually or organically*
     */
    public int $refreshMode = self::REFRESH_MODE_CLEAR_AND_GENERATE;

    /**
     * The URI patterns to include in caching. Set `siteId` to a blank string to indicate all sites.
     *
     * [
     *     [
     *         'enabled' => true,
     *         'siteId' => 1,
     *         'uriPattern' => 'pages/.*',
     *     ],
     *     [
     *         'enabled' => true,
     *         'siteId' => '',
     *         'uriPattern' => 'articles/.*',
     *     ],
     * ]
     */
    public array $includedUriPatterns = [];

    /**
     * The URI patterns to exclude from caching (overrides any matching patterns to include). Set `siteId` to a blank string to indicate all sites.
     *
     * [
     *     [
     *         'enabled' => true,
     *         'siteId' => 1,
     *         'uriPattern' => 'pages/contact',
     *     ],
     * ]
     */
    public array $excludedUriPatterns = [];

    /**
     * The storage type to use.
     */
    public string $cacheStorageType = FileStorage::class;

    /**
     * The storage settings.
     */
    public array $cacheStorageSettings = [];

    /**
     * The storage type classes to add to the plugin’s default storage types.
     */
    public array $cacheStorageTypes = [];

    /**
     * The generator type to use.
     */
    public string $cacheGeneratorType = HttpGenerator::class;

    /**
     * The generator settings.
     */
    public array $cacheGeneratorSettings = [];

    /**
     * The generator type classes to add to the plugin’s default generator types.
     *
     * @var string[]
     */
    public array $cacheGeneratorTypes = [];

    /**
     * Custom site URIs to generate when either a site or the entire cache is generated.
     *
     * [
     *     [
     *         'siteId' => 1,
     *         'uri' => 'pages/custom',
     *     ],
     * ]
     *
     * @used-by getCustomSiteUris()
     */
    public array $customSiteUris = [];

    /**
     * The purger type to use.
     */
    public string $cachePurgerType = DummyPurger::class;

    /**
     * The purger settings.
     */
    public array $cachePurgerSettings = [];

    /**
     * The purger type classes to add to the plugin’s default purger types.
     *
     * @var string[]
     */
    public array $cachePurgerTypes = [];

    /**
     * The deployer type to use.
     */
    public string $deployerType = DummyDeployer::class;

    /**
     * The deployer settings.
     */
    public array $deployerSettings = [];

    /**
     * The deployer type classes to add to the plugin’s default deployer types.
     *
     * @var string[]
     */
    public array $deployerTypes = [];

    /**
     * With this setting enabled, Blitz will fetch cached includes using Server-Side Includes (SSI), which must be enabled on the server.
     */
    public bool $ssiEnabled = false;

    /**
     * The format to use for SSI tags, in which `{uri}` will be replaced. You can change this when using Caddy’s `httpInclude` template function, for example.
     * https://caddyserver.com/docs/modules/http.handlers.templates#httpinclude
     *
     * @since 4.9.1
     */
    public string $ssiTagFormat = '<!--#include virtual="{uri}" -->';

    /**
     * Whether SSI detection via the control panel should be enabled.
     *
     * @since 4.9.1
     */
    public bool $detectSsiEnabled = true;

    /**
     * With this setting enabled, Blitz will fetch cached includes using Edge-Side Includes (ESI), which must be enabled on the server.
     */
    public bool $esiEnabled = false;

    /**
     * The query string path parameter to use for cached includes.
     *
     * @since 5.12.1
     */
    public string $cachedIncludePathParam = 'p';

    /**
     * Whether only URIs containing lowercase characters should be cached.
     *
     * @since 5.8.0
     */
    public bool $onlyCacheLowercaseUris = false;

    /**
     * Whether action requests can be cached.
     *
     * @since 5.11.0
     */
    public bool $cacheActionRequests = false;

    /**
     * Whether URLs with query strings should be cached and how.
     *
     * - `self::QUERY_STRINGS_DO_NOT_CACHE_URLS`: Do not cache URLs with query strings
     * - `self::QUERY_STRINGS_CACHE_URLS_AS_UNIQUE_PAGES`: Cache URLs with query strings as unique pages
     * - `self::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE`: Cache URLs with query strings as the same page
     */
    public int $queryStringCaching = self::QUERY_STRINGS_DO_NOT_CACHE_URLS;

    /**
     * The query string parameters to include (retain) when caching a URL (regular expressions may be used).
     *
     * [
     *     [
     *         'enabled' => true,
     *         'siteId' => '',
     *         'queryStringParam' => '.*',
     *     ],
     * ]
     *
     * Must accept a string type so the default can be overwritten.
     */
    public array|string $includedQueryStringParams = [
        [
            'enabled' => true,
            'siteId' => '',
            'queryStringParam' => '.*',
        ],
    ];

    /**
     * The query string parameters to exclude (disregard) when caching a URL (regular expressions may be used).
     *
     * [
     *     [
     *         'enabled' => true,
     *         'siteId' => '',
     *         'queryStringParam' => 'gclid',
     *     ],
     *     [
     *         'enabled' => true,
     *         'siteId' => '',
     *         'queryStringParam' => 'fbclid',
     *     ],
     * ]
     *
     *  Must accept a string type so the default can be overwritten.
     */
    public array|string $excludedQueryStringParams = [
        [
            'enabled' => true,
            'siteId' => '',
            'queryStringParam' => 'gclid',
        ],
        [
            'enabled' => true,
            'siteId' => '',
            'queryStringParam' => 'fbclid',
        ],
    ];

    /**
     * An API key for cache utility requests (min. 16 characters).
     */
    public string $apiKey = '';

    /**
     * Whether pages containing query string parameters should be generated.
     */
    public bool $generatePagesWithQueryStringParams = true;

    /**
     * Whether asset images should be purged when changed.
     */
    public bool $purgeAssetImagesWhenChanged = true;

    /**
     * Whether the cache should automatically be refreshed after a global set is updated.
     */
    public bool $refreshCacheAutomaticallyForGlobals = true;

    /**
     * Whether the cache should be refreshed when an element is moved within a structure.
     */
    public bool $refreshCacheWhenElementMovedInStructure = true;

    /**
     * Whether the cache should be refreshed when an element is saved but unchanged.
     */
    public bool $refreshCacheWhenElementSavedUnchanged = false;

    /**
     * Whether the cache should be refreshed when an element is saved but not live.
     */
    public bool $refreshCacheWhenElementSavedNotLive = false;

    /**
     * Whether expired cached pages should be refreshed after being visited by a user.
     */
    public bool $refreshExpiredCacheAfterVisit = true;

    /**
     * Whether non-HTML responses should be cached.
     */
    public bool $cacheNonHtmlResponses = false;

    /**
     * Whether elements should be tracked in the database.
     */
    public bool $trackElements = true;

    /**
     * Whether element queries should be tracked in the database.
     */
    public bool $trackElementQueries = true;

    /**
     * The element query params to exclude when storing tracked element queries.
     *
     *  [
     *      'limit',
     *      'offset',
     *  ]
     */
    public array $excludedTrackedElementQueryParams = [];

    /**
     * The amount of time after which the cache should expire (if not 0).
     *
     * @see ConfigHelper::durationInSeconds()
     */
    public mixed $cacheDuration = null;

    /**
     * Element types that should not be cached (in addition to the defaults).
     *
     * @var string[]
     */
    public array $nonCacheableElementTypes = [];

    /**
     * Source ID attributes for element types (in addition to the defaults).
     *
     * @var string[]
     */
    public array $sourceIdAttributes = [];

    /**
     * Live statuses for element types (in addition to the defaults).
     *
     * @var string[]
     */
    public array $liveStatuses = [];

    /**
     * The integrations to initialise.
     *
     * @var string[]
     */
    public array $integrations = [];

    /**
     * The value to send in the cache control header for non-cached pages.
     *
     * https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Cache-Control#no-store
     * https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Cache-Control#preventing_storing
     *
     */
    public ?string $defaultCacheControlHeader = 'no-store';

    /**
     * The value to send in the cache control header for cached pages.
     *
     * https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Cache-Control
     * https://developers.cloudflare.com/cache/concepts/cache-control/
     *
     * @see Response::setCacheHeaders
     */
    public string $cacheControlHeader = 'public, s-maxage=31536000, max-age=0';

    /**
     * The value to send in the cache control header for expired pages.
     *
     * https://developers.cloudflare.com/cache/concepts/cache-control/#revalidation
     */
    public string $cacheControlHeaderExpired = 'public, s-maxage=5, max-age=0';

    /**
     * Whether an `X-Powered-By: Blitz` header should be added to the response.
     */
    public bool $sendPoweredByHeader = true;

    /**
     * Whether the "cached on" and "served by" timestamp comments should be appended to the cached output.
     *
     * Can be set to any of the following:
     *
     * - `false`: Do not append any comments
     * - `true`: Append all comments
     * - `self::OUTPUT_COMMENTS_CACHED`: Append "cached on" comment only
     * - `self::OUTPUT_COMMENTS_SERVED`: Append "served by" comment only
     */
    public int|bool $outputComments = true;

    /**
     * The priority to give the refresh cache job (the lower the number, the higher the priority). If set to `null`, the default job priority will be used.
     */
    public ?int $refreshCacheJobPriority = 10;

    /**
     * The batch size to use for driver jobs that support batching.
     */
    public int $driverJobBatchSize = 100;

    /**
     * The priority to give driver jobs (the lower the number, the higher the priority). If set to `null`, the default job priority will be used.
     */
    public ?int $driverJobPriority = 100;

    /**
     * The time to reserve for queue jobs in seconds.
     */
    public int $queueJobTtr = 300;

    /**
     * The maximum number of times to attempt retrying a failed queue job.
     */
    public int $maxRetryAttempts = 10;

    /**
     * The time in seconds to wait for mutex locks to be released.
     */
    public int $mutexTimeout = 1;

    /**
     * The number of records to insert in a single batch.
     */
    public int $batchInsertSize = 50;

    /**
     * The paths to executable shell commands.
     *
     * [
     *     'git' => '/usr/bin/git',
     * ]
     *
     * @var array<string, string>
     */
    public array $commands = [];

    /**
     * The name of the JavaScript event that will trigger a script inject. Note that changing this from the default value of `DOMContentLoaded` will force the script to be output inline, which requires `script-src 'unsafe-inline'` when using a Content Security Policy.
     */
    public string $injectScriptEvent = 'DOMContentLoaded';

    /**
     * The position in the HTML of the injected script.
     */
    public int $injectScriptPosition = 3;

    /**
     * @inheritdoc
     */
    #[Override]
    public function setAttributes($values): void
    {
        if (isset($values['cacheStorageType'])) {
            $values['cacheStorageType'] = match (strtolower($values['cacheStorageType'])) {
                'putyourlightson\blitz\drivers\storage\filestorage' => FileStorage::class,
                'putyourlightson\blitz\drivers\storage\dummystorage' => DummyStorage::class,
                default => $values['cacheStorageType'],
            };
        }
        if (isset($values['cachePurgerType'])) {
            $values['cachePurgerType'] = match (strtolower($values['cachePurgerType'])) {
                'putyourlightson\blitz\drivers\purgers\cloudflarepurger' => CloudflarePurger::class,
                'putyourlightson\blitz\drivers\purgers\dummypurger' => DummyPurger::class,
                default => $values['cachePurgerType'],
            };
        }
        if (isset($values['cacheGeneratorType'])) {
            $values['cacheGeneratorType'] = match (strtolower($values['cacheGeneratorType'])) {
                'putyourlightson\blitz\drivers\generators\httpgenerator' => HttpGenerator::class,
                'putyourlightson\blitz\drivers\generators\localgenerator' => LocalGenerator::class,
                default => $values['cacheGeneratorType'],
            };
        }
        if (isset($values['deployerType'])) {
            $values['deployerType'] = match (strtolower($values['deployerType'])) {
                'putyourlightson\blitz\drivers\deployers\gitdeployer' => GitDeployer::class,
                'putyourlightson\blitz\drivers\deployers\dummydeployer' => DummyDeployer::class,
                default => $values['deployerType'],
            };
        }

        parent::setAttributes($values);

        // Normalize enableable fields, ensuring that unset values default to `true`.
        $settingNames = [
            'includedUriPatterns',
            'excludedUriPatterns',
            'includedQueryStringParams',
            'excludedQueryStringParams',
        ];
        foreach ($settingNames as $settingName) {
            if (is_array($this->{$settingName})) {
                foreach ($this->{$settingName} as $key => $setting) {
                    if (is_array($setting)) {
                        $this->{$settingName}[$key]['enabled'] = $setting['enabled'] ?? true;
                    }
                }
            }
        }
    }

    /**
     * @inheritdoc
     */
    #[Override]
    public function attributeLabels(): array
    {
        $labels = parent::attributeLabels();

        // Set the field labels
        $labels['apiKey'] = t('API Key', category: 'blitz');

        return $labels;
    }

    /**
     * Returns whether the cache should be cleared on refresh.
     *
     * @since 4.14.0
     */
    public function shouldClearOnRefresh(bool $force = false): bool
    {
        if ($force) {
            return true;
        }

        return $this->refreshMode === self::REFRESH_MODE_CLEAR
            || $this->refreshMode === self::REFRESH_MODE_CLEAR_AND_GENERATE;
    }

    /**
     * Returns whether the cache should be expired on refresh.
     *
     * @since 4.14.0
     */
    public function shouldExpireOnRefresh(bool $forceClear = false, bool $forceGenerate = false): bool
    {
        if ($forceClear || $forceGenerate) {
            return false;
        }

        if (!$this->cachingEnabled) {
            return false;
        }

        return $this->refreshMode === self::REFRESH_MODE_EXPIRE
            || $this->refreshMode === self::REFRESH_MODE_EXPIRE_AND_GENERATE;
    }

    /**
     * Returns whether the cache should be generated on refresh.
     *
     * @since 4.14.0
     */
    public function shouldGenerateOnRefresh(bool $force = false): bool
    {
        if ($force) {
            return true;
        }

        if (!$this->cachingEnabled) {
            return false;
        }

        return $this->refreshMode === self::REFRESH_MODE_EXPIRE_AND_GENERATE
            || $this->refreshMode === self::REFRESH_MODE_CLEAR_AND_GENERATE;
    }

    /**
     * Returns whether the cache should be purged after being refreshed.
     * Purging after refresh should only happen when the cache is expired.
     *
     * @since 4.14.0
     */
    public function shouldPurgeAfterRefresh(bool $driverPurgesAfterRefresh, bool $forceClear = false): bool
    {
        return $driverPurgesAfterRefresh && $this->shouldExpireOnRefresh($forceClear);
    }

    /**
     * Returns whether the page should be generated based on whether a query
     * string exists in the URI.
     *
     * @since 4.14.0
     */
    public function shouldGeneratePageBasedOnQueryString(string $uri, bool $isCachedInclude): bool
    {
        if ($this->generatePagesWithQueryStringParams === true) {
            return true;
        }

        // Cached includes are always allowed
        if ($isCachedInclude) {
            return true;
        }

        return !str_contains($uri, '?');
    }

    /**
     * Returns whether the cache should be purged after being generated.
     *
     * @since 4.14.0
     */
    public function shouldPurgeAssetImages(): bool
    {
        return $this->purgeAssetImagesWhenChanged && $this->cachePurgerType !== DummyPurger::class;
    }

    /**
     * Returns the custom site URIs as site URI models.
     *
     * @return SiteUri[]
     * @since 4.3.0
     */
    public function getCustomSiteUris(?int $siteId = null): array
    {
        $customSiteUris = [];

        foreach ($this->customSiteUris as $customSiteUri) {
            if ($siteId === null || $customSiteUri['siteId'] === $siteId) {
                $customSiteUris[] = new SiteUri($customSiteUri);
            }
        }

        return $customSiteUris;
    }

    /**
     * Returns an SSI tag using the provided URI.
     *
     * @since 4.9.1
     */
    public function getSsiTag(string $uri): string
    {
        return str_replace('{uri}', $uri, $this->ssiTagFormat);
    }

    #[Override]
    public function getRules(): array
    {
        $requiresBasicAuth = $this->cacheGeneratorType === HttpGenerator::class
            && (bool)($this->cacheGeneratorSettings['useBasicAuth'] ?? false);
        $credentialRules = [new EnvValueRule([$requiresBasicAuth ? 'required' : 'nullable', 'string'])];

        return array_merge(parent::getRules(), [
            'cacheStorageType' => ['required', 'string', 'max:255'],
            'cacheStorageSettings' => ['array'],
            'cacheStorageSettings.folderPath' => ['string'],
            'cacheStorageSettings.connection' => ['nullable', 'string'],
            'cacheStorageSettings.compressCachedValues' => ['boolean'],
            'cacheGeneratorType' => ['required', 'string', 'max:255'],
            'cacheGeneratorSettings' => ['array'],
            'cacheGeneratorSettings.concurrency' => ['integer', 'min:1'],
            'cacheGeneratorSettings.timeout' => ['integer', 'min:1'],
            'cacheGeneratorSettings.useBasicAuth' => ['boolean'],
            'cacheGeneratorSettings.username' => $credentialRules,
            'cacheGeneratorSettings.password' => $credentialRules,
            'cachePurgerType' => ['string', 'max:255'],
            'cachePurgerSettings' => ['array'],
            'deployerType' => ['string', 'max:255'],
            'deployerSettings' => ['array'],
            'refreshMode' => [Rule::in([
                self::REFRESH_MODE_EXPIRE,
                self::REFRESH_MODE_CLEAR,
                self::REFRESH_MODE_EXPIRE_AND_GENERATE,
                self::REFRESH_MODE_CLEAR_AND_GENERATE,
            ])],
            'queryStringCaching' => ['required', Rule::in([
                self::QUERY_STRINGS_DO_NOT_CACHE_URLS,
                self::QUERY_STRINGS_CACHE_URLS_AS_UNIQUE_PAGES,
                self::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE,
            ])],
            'apiKey' => [new EnvValueRule(['nullable', 'string', 'size:16'])],
            'cachingEnabled' => ['boolean'],
            'trackElements' => ['boolean'],
            'trackElementQueries' => ['boolean'],
        ]);
    }
}
