<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 *
 * Published to config/craft/blitz.php. Values here override saved settings.
 * Explicit entries below take precedence over BLITZ_* environment variables.
 */

use CraftCms\Cms\Support\Env;
use PutYourLightsOn\Blitz\Deploy\GitDeployer;
use PutYourLightsOn\Blitz\Generate\HttpGenerator;
use PutYourLightsOn\Blitz\Purge\CloudflarePurger;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\DatabaseStorage;
use PutYourLightsOn\Blitz\Storage\FileStorage;
use PutYourLightsOn\Blitz\Storage\RedisStorage;

return [
    ...Env::config(Settings::class, 'BLITZ_'),

    // With this setting enabled, Blitz will log detailed messages to `storage/logs/blitz.log`.
    //'debug' => false,

    // With this setting enabled, Blitz will begin caching pages according to the included/excluded URI patterns. Disable this setting to prevent Blitz from caching any new pages.
    //'cachingEnabled' => false,

    // With this setting enabled, Blitz will refresh cached pages whenever content changes or an integration triggers it. Disable this setting to prevent Blitz from refreshing cached pages.
    //'refreshCacheEnabled' => true,

    // Determines when and how the cache should be refreshed.
    //'refreshMode' => Settings::REFRESH_MODE_CLEAR_AND_GENERATE, // Clear the cache and regenerate in a queue job
    //'refreshMode' => Settings::REFRESH_MODE_EXPIRE_AND_GENERATE, // Expire the cache and regenerate in a queue job
    //'refreshMode' => Settings::REFRESH_MODE_CLEAR, // Clear the cache, regenerate manually or organically
    //'refreshMode' => Settings::REFRESH_MODE_EXPIRE, // Expire the cache, regenerate manually or organically

    // The URI patterns to include in caching. Set `siteId` to a blank string to indicate all sites.
    //'includedUriPatterns' => [
    //    [
    //        'enabled' => true,
    //        'siteId' => 1,
    //        'uriPattern' => 'pages/.*',
    //    ],
    //    [
    //        'enabled' => true,
    //        'siteId' => 2,
    //        'uriPattern' => 'articles/.*',
    //    ],
    //],

    // The URI patterns to exclude from caching (overrides any matching patterns to include). Set `siteId` to a blank string to indicate all sites.
    //'excludedUriPatterns' => [
    //    [
    //        'enabled' => true,
    //        'siteId' => 1,
    //        'uriPattern' => 'pages/contact',
    //    ],
    //],

    // The storage type to use.
    //'cacheStorageType' => FileStorage::class,
    //'cacheStorageType' => RedisStorage::class,
    //'cacheStorageType' => DatabaseStorage::class,

    // The File Storage settings.
    //'cacheStorageSettings' => [
    //    'folderPath' => '@webroot/cache/blitz',
    //    'compressCachedValues' => false,
    //    'countCachedFiles' => true,
    //],

    // Redis Storage uses a connection from config/database.php.
    //'cacheStorageSettings' => ['connection' => 'cache', 'compressCachedValues' => false],

    // Database Storage uses Craft’s database connection.
    //'cacheStorageSettings' => ['compressCachedValues' => false],

    // The storage type classes to add to the plugin’s default storage types.
    //'cacheStorageTypes' => [],

    // The generator type to use.
    //'cacheGeneratorType' => HttpGenerator::class,

    // The generator settings.
    //'cacheGeneratorSettings' => ['concurrency' => 3],

    // HTTP Basic Authentication for an origin protected by the web server or proxy.
    //'cacheGeneratorSettings' => ['useBasicAuth' => true, 'username' => '$BLITZ_BASIC_AUTH_USERNAME', 'password' => '$BLITZ_BASIC_AUTH_PASSWORD'],

    // The generator type classes to add to the plugin’s default generator types.
    //'cacheGeneratorTypes' => [],

    // Custom site URIs to generate when either a site or the entire cache is generated.
    //'customSiteUris' => [
    //    [
    //        'siteId' => 1,
    //        'uri' => 'pages/custom',
    //    ],
    //],

    // The purger type to use.
    //'cachePurgerType' => CloudflarePurger::class,

    // The purger settings (zone ID keys are site UIDs).
    //'cachePurgerSettings' => [
    //    'zoneIds' => [
    //        'f64d4923-f64d4923-f64d4923' => [
    //            'zoneId' => '',
    //        ],
    //    ],
    //    'authenticationMethod' => 'apiKey',
    //    'apiKey' => '$CLOUDFLARE_API_KEY',
    //    'email' => '',
    //],

    // The purger type classes to add to the plugin’s default purger types.
    //'cachePurgerTypes' => [
    //    'putyourlightson\blitzcloudfront\CloudFrontPurger',
    //],

    // The deployer type to use.
    //'deployerType' => GitDeployer::class,

    // The deployer settings (zone ID keys are site UIDs).
    //'deployerSettings' => [
    //    'gitRepositories' => [
    //        'f64d4923-f64d4923-f64d4923' => [
    //            'repositoryPath' => '@root/path/to/repo',
    //            'branch' => 'main',
    //            'remote' => 'origin',
    //        ],
    //    ],
    //    'commitMessage' => 'Blitz auto commit',
    //    'username' => '',
    //    'personalAccessToken' => '$GIT_PERSONAL_ACCESS_TOKEN',
    //    'name' => '',
    //    'email' => '',
    //    'commandsBefore' => '',
    //    'commandsAfter' => '',
    //],

    // The deployer type classes to add to the plugin’s default deployer types.
    //'deployerTypes' => [
    //    'putyourlightson\blitzshell\ShellDeployer',
    //],

    // With this setting enabled, Blitz will statically include templates using Server-Side Includes (SSI), which must be enabled on the web server.
    //'ssiEnabled' => false,

    // The format to use for SSI tags, in which `{uri}` will be replaced. You can change this when using Caddy’s `httpInclude` template function, for example.
    // https://caddyserver.com/docs/modules/http.handlers.templates#httpinclude
    //'ssiTagFormat' => '<!--#include virtual="{uri}" -->',

    // Whether SSI detection via the control panel should be enabled.
    //'detectSsiEnabled' => true,

    // With this setting enabled, Blitz will statically include templates using Edge-Side Includes (ESI), which must be enabled on the web server or CDN.
    //'esiEnabled' => false,

    // The query string path parameter to use for cached includes.
    //'cachedIncludePathParam' => 'p',

    // Whether only URIs containing lowercase characters should be cached.
    //'onlyCacheLowercaseUris' => false,

    // Whether action requests can be cached.
    //'cacheActionRequests' => false,

    // Whether URLs with query strings should be cached and how.
    // `Settings::QUERY_STRINGS_DO_NOT_CACHE_URLS`: Do not cache URLs with query strings
    // `Settings::QUERY_STRINGS_CACHE_URLS_AS_UNIQUE_PAGES`: Cache URLs with query strings as unique pages
    // `Settings::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE`: Cache URLs with query strings as the same page
    //'queryStringCaching' => Settings::QUERY_STRINGS_DO_NOT_CACHE_URLS,

    // The query string parameters to include (retain) when caching a URL (regular expressions may be used).
    //'includedQueryStringParams' => [
    //    [
    //        'enabled' => true,
    //        'siteId' => '',
    //        'queryStringParam' => '.*',
    //    ],
    //],

    // The query string parameters to exclude (disregard) when caching a URL (regular expressions may be used).
    //'excludedQueryStringParams' => [
    //    [
    //        'enabled' => true,
    //        'siteId' => '',
    //        'queryStringParam' => 'gclid',
    //    ],
    //    [
    //        'enabled' => true,
    //        'siteId' => '',
    //        'queryStringParam' => 'fbclid',
    //    ],
    //],

    // An API key that can be used via a URL (min. 16 characters).
    //'apiKey' => '$BLITZ_API_KEY',

    // Whether pages containing query string parameters should be generated.
    //'generatePagesWithQueryStringParams' => true,

    // Whether asset images should be purged when changed.
    //'purgeAssetImagesWhenChanged' => true,

    // Whether the cache should automatically be refreshed after a global set is updated.
    //'refreshCacheAutomaticallyForGlobals' => true,

    // Whether the cache should be refreshed when an element is moved within a structure.
    //'refreshCacheWhenElementMovedInStructure' => true,

    // Whether the cache should be refreshed when an element is saved but unchanged.
    //'refreshCacheWhenElementSavedUnchanged' => false,

    // Whether the cache should be refreshed when an element is saved but not live.
    //'refreshCacheWhenElementSavedNotLive' => false,

    // Whether expired cached pages should be refreshed after being visited by a user.
    //'refreshExpiredCacheAfterVisit' => true,

    // Whether non-HTML responses should be cached. With this setting enabled, Blitz will also cache pages that return non-HTML responses. If enabled, you should ensure that URIs that should not be cached, such as API endpoints, XML sitemaps, etc. are added as excluded URI patterns.
    //'cacheNonHtmlResponses' => false,

    // Whether elements should be tracked in the database.
    //'trackElements' => true,

    // Whether element queries should be tracked in the database.
    //'trackElementQueries' => true,

    // The element query params to exclude when storing tracked element queries.
    //'excludedTrackedElementQueryParams' => [
    //    'limit',
    //    'offset',
    //],

    // The amount of time after which the cache should expire (if not 0). See [[ConfigHelper::durationInSeconds()]] for a list of supported value types.
    //'cacheDuration' => 0,

    // Element types that should not be cached (in addition to the defaults).
    //'nonCacheableElementTypes' => [
    //    'putyourlightson\campaign\elements\ContactElement',
    //],

    // Source ID attributes for element types (in addition to the defaults).
    //'sourceIdAttributes' => [
    //    'putyourlightson\campaign\elements\CampaignElement' => 'campaignTypeId',
    //],

    // The integrations to initialise.
    //'integrations' => [
    //    'PutYourLightsOn\Blitz\Drivers\Integrations\CommerceIntegration',
    //    'PutYourLightsOn\Blitz\Drivers\Integrations\DatastarIntegration',
    //    'PutYourLightsOn\Blitz\Drivers\Integrations\SeomaticIntegration',
    //],

    // The value to send in the cache control header for non-cached pages.
    //'defaultCacheControlHeader' => 'no-store',

    // The value to send in the cache control header for cached pages.
    //'cacheControlHeader' => 'public, s-maxage=31536000, max-age=0',

    // The value to send in the cache control header for expired pages.
    //'cacheControlHeaderExpired' => 'public, s-maxage=5, max-age=0',

    // Whether an `X-Powered-By: Blitz` header should be added to the response.
    //'sendPoweredByHeader' => true,

    // Whether the "cached on" and "served by" timestamp comments should be appended to the cached output.
    // - `false`: Do not append any comments
    // - `true`: Append all comments
    // - `2`: Append "cached on" comment only
    // - `3`: Append "served by" comment only
    //'outputComments' => true,

    // The priority to give the refresh cache job (the lower the number, the higher the priority). If set to `null`, the default job priority will be used.
    //'refreshCacheJobPriority' => 10,

    //The batch size to use for driver jobs that support batching.
    //'driverJobBatchSize' => 100,

    // The priority to give driver jobs (the lower the number, the higher the priority). If set to `null`, the default job priority will be used.
    //'driverJobPriority' => 100,

    // The time to reserve for queue jobs in seconds.
    //'queueJobTtr' => 300,

    // The maximum number of times to attempt retrying a failed queue job.
    //'maxRetryAttempts' => 10,

    // The time in seconds to wait for mutex locks to be released.
    //'mutexTimeout' => 1,

    // The number of records to insert in a single batch.
    //'batchInsertSize' => 50,

    // The paths to executable shell commands.
    //'commands' => [
    //    'git' => '/usr/bin/git',
    //],

    // The name of the JavaScript event that will trigger a script inject. Note that changing this from the default value of `DOMContentLoaded` will force the script to be output inline, which requires `script-src 'unsafe-inline'` when using a Content Security Policy.
    //'injectScriptEvent' => 'DOMContentLoaded',

    // The position in the HTML of the injected script.
    //'injectScriptPosition' => 3,
];
