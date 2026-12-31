# Release Notes for Blitz

## 5.17.4 - 2026-12-31

> [!NOTE]
> Refresh the Blitz cache after updating. If your refresh mode expires the cache, clear it first.

- Fixed a bug that could prevent server-side includes (SSI) from rendering on a cache miss.
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) information disclosure vulnerability. (GHSA-9f36-hrgm-2pqm)
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) cache poisoning vulnerability. (GHSA-68xh-wpq9-q9wr)

## 5.17.3 - 2026-12-30

> [!NOTE]
> Refresh the Blitz cache after updating. If your refresh mode expires the cache, clear it first.

- Fixed a [low-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) cache poisoning vulnerability affecting cache writes. (GHSA-5frv-8q2m-74pv)

## 5.17.2 - 2026-12-28

- Fixed a [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) vulnerability in the Blitz Diagnostics utility. (GHSA-2xf8-v37q-8xpx)

## 5.17.1 - 2026-12-17

- Fixed a dependency issue that could cause warnings in composer. ([#943](https://github.com/putyourlightson/craft-blitz/issues/943))

## 5.17.0 - 2026-12-15

> [!NOTE]
> Refresh the Blitz cache after updating for fixes to take effect.

- Added “Generate Site Cache”, “Generate Cached URLs”, and “Generate Tagged Cache” actions to the Blitz Cache utility. ([#888](https://github.com/putyourlightson/craft-blitz/issues/888))
- Added a searchable tag picker to the “Refresh Tagged Cache” action to the Blitz Cache utility. ([#888](https://github.com/putyourlightson/craft-blitz/issues/888))
- Added the “Purge by Site Tag” setting to the Cloudflare purger so each Craft site can be purged independently in a shared zone. When using this setting, avoid server rewrites that serve cached files directly, since they bypass Blitz’s cache tags. ([#935](https://github.com/putyourlightson/craft-blitz/issues/935)).
- Improved cache generation performance for pages that eager-load fields using `with()` ([#942](https://github.com/putyourlightson/craft-blitz/pull/942)).
- Improved cache refresh performance when tracked element queries are shared by many cached pages.
- Cache refresh jobs now skip element queries when all of their cached pages are already scheduled for refresh.
- Cache refresh jobs now update progress less frequently to reduce database writes.
- Fixed a bug in which cached includes requested via AJAX were rendered on every request.
- Fixed incorrect CSRF URLs being generated on subdirectory installs.
- Fixed file rewrites missing cached includes when URLs with query strings are cached as the same page.
- Fixed a bug in which refreshing the cache for many elements could generate an excessively large database query.
- Fixed a bug in which duplicate cache tags could prevent tags from being saved for a page.

## 5.16.2 - 2026-12-07

- Refreshing the cache now clears and purges cached pages that are excluded, and removes their records from the database.
- Cache records are now flushed in smaller batches to reduce database lock contention on large sites ([#939](https://github.com/putyourlightson/craft-blitz/issues/939)).
- Git deployments now keep existing files when the local cache is missing.
- Fixed a security issue that could cause CloudFront to replay Craft session cookies from cached pages. If you use CloudFront, invalidate its cache after updating.

## 5.16.1 - 2026-12-02

- Improved cache generation performance for pages with eager-loaded Matrix entries ([#937](https://github.com/putyourlightson/craft-blitz/issues/937)).
- Fixed a bug in which overlapping Blitz jobs could fail when multiple queue workers were running ([#936](https://github.com/putyourlightson/craft-blitz/issues/936)).
- Removed batch numbers from cache generation job descriptions.

## 5.16.0 - 2026-11-25

> [!WARNING]
> All pending Blitz queue jobs must complete before updating, as their previous payload format is no longer supported.
> Clear the entire Blitz cache after the update completes.

- Blitz now requires Craft CMS 5.9.0.
- Added shared database tables to avoid generating, purging and deploying the same pending URLs more than once ([#864](https://github.com/putyourlightson/craft-blitz/issues/864)).
- Added the `blitz/flush-tagged` console command and `blitz.flush-tagged` MCP tool.
- Improved element query matching performance.
- Changed cache refreshes to clear and immediately purge updated elements’ own pages before checking dependencies and element queries when no `beforeRefreshCache` listeners are registered.
- Changed cache refreshes to generate updated elements’ own pages first.
- Changed queued driver methods to receive `SiteUriModel` objects instead of arrays. Custom drivers may need updating.
- Removed the `maxUriLength` and `maxUriIndexLength` settings. File Storage and Git deployment skip URIs whose paths exceed filesystem limits.
- Fixed a bug in which releasing Blitz queue jobs could remove unrelated jobs.
- Fixed a bug in which moving an entry to a different parent in a structure could require two cache refreshes.

## 5.15.0 - 2026-11-16

- Added MCP tools for Blitz.
- Added the `blitz/flush-site` and `blitz/flush-urls` cache console commands.
- Fixed a bug in which deploying all cached pages could omit custom site URIs.
- Fixed a bug in which changing a parent entry’s slug or URI could require two cache refresh and deployment passes.

## 5.14.6 - 2026-11-12

- Fixed a bug in which the Local Generator could fail to regenerate cached includes ([#932](https://github.com/putyourlightson/craft-blitz/issues/932)).

## 5.14.5 - 2026-11-09

- Fixed a security issue in which encoded URIs could access files outside the site’s cache directory when using file storage.
- Fixed a security issue in which URIs could write or delete files outside the repository directory when using the Git deployer.
- Fixed a security issue in which diagnostics paths could resolve files outside the diagnostics templates directory.

## 5.14.4 - 2026-11-01

- Fixed a bug in which descendant pages could fail to refresh when a parent entry’s slug or URI changed.
- Restored immediate cache purging when the cache is cleared during a refresh.

## 5.14.3 - 2026-10-31

- Fixed a bug in which Cloudflare could be purged before cache generation completed, allowing stale pages to be cached again ([#931](https://github.com/putyourlightson/craft-blitz/issues/931)).

## 5.14.2 - 2026-10-27

- Fixed a bug in which refresh cache jobs could exhaust memory when tracked element queries were shared by many cached pages ([#930](https://github.com/putyourlightson/craft-blitz/issues/930)).

## 5.14.1 - 2026-10-15

- Fixed a migration error that could occur when updating to Blitz 5.14.0 on PostgreSQL ([#927](https://github.com/putyourlightson/craft-blitz/issues/927)).

## 5.14.0 - 2026-10-14

> [!NOTE]
> The cache should be cleared after this update completes to remove any previously orphaned cache files.

- Added support for cache API keys in Bearer authorization headers ([#923](https://github.com/putyourlightson/craft-blitz/issues/923)).
- Fixed a security issue in which cache API authentication was not enforcing strings ([#923](https://github.com/putyourlightson/craft-blitz/issues/923)).
- Fixed a bug in which database collations could cause URLs differing in case or accents to overwrite each other’s cache tracking records, leaving stale cache files ([#895](https://github.com/putyourlightson/craft-blitz/issues/895)).
- Fixed a bug in which failed cache API requests returned status code 200 instead of 400 ([#922](https://github.com/putyourlightson/craft-blitz/issues/922)).
- Fixed a bug in which the HTTP and local generators generated pages sequentially regardless of the configured concurrency ([#924](https://github.com/putyourlightson/craft-blitz/issues/924)).
- Fixed a bug in which cached pages were not refreshed when custom field changes caused entries to stop matching a tracked element query ([#925](https://github.com/putyourlightson/craft-blitz/issues/925)).
- Fixed a bug in which saving globals refreshed the entire cache twice, which could queue duplicate cache generation jobs ([#926](https://github.com/putyourlightson/craft-blitz/issues/926)).

## 5.13.4 - 2026-09-25

- Fixed a migration error that could occur when using MySQL with generated invisible primary keys enabled ([#920](https://github.com/putyourlightson/craft-blitz/issues/920)).

## 5.13.3 - 2026-09-21

- Fixed an error that could occur when saving elements on versions of Craft earlier than 5.9 ([#919](https://github.com/putyourlightson/craft-blitz/issues/919)).

## 5.13.2 - 2026-09-15

- Fixed a bug in which pages containing cached SSI includes were not being purged when the includes were refreshed ([#918](https://github.com/putyourlightson/craft-blitz/issues/918)).

## 5.13.1 - 2026-09-15

- Fixed a bug in which cancelling a generate cache job could result in the next batch being spawned ([#870](https://github.com/putyourlightson/craft-blitz/issues/870)).

## 5.13.0 - 2026-09-14

> [!NOTE]
> The cache should be cleared or refreshed after this update completes.

- Added site-aware element, field and element query dependency tracking.
- Improved cache refreshes for translated content so that only affected site variants and pages depending on them are refreshed ([#803](https://github.com/putyourlightson/craft-blitz/issues/803)).
- Fixed an infinite cache refresh loop that could occur when page generation failed in multi-site setups with overlapping site URI prefixes ([#917](https://github.com/putyourlightson/craft-blitz/issues/917)).

## 5.12.16 - 2026-09-11

- Fixed a bug in which POST requests could be processed multiple times when responses contained cached includes ([#849](https://github.com/putyourlightson/craft-blitz/issues/849)).

## 5.12.15 - 2026-09-02

- Fixed a bug that could prevent cached pages from being refreshed when a batch contained both attribute or field changes and other types of element changes.

## 5.12.14 - 2026-08-21

- Added a config setting `batchInsertSize` that determines the number of records to insert in a single batch ([#903](https://github.com/putyourlightson/craft-blitz/issues/903)).
- Fixed an error that could occur when tracking indexed element queries used as relation parameters ([#914](https://github.com/putyourlightson/craft-blitz/issues/914)).

## 5.12.13 - 2026-08-18

- Reverted the disabling of foreign key checks when inserting element caches, which was causing issues with database clusters.
- Fixed a bug in which generate cache jobs were not being released when they should have been ([#910](https://github.com/putyourlightson/craft-blitz/issues/910)).

## 5.12.12 - 2026-07-23

- Fixed a bug with setting cache option tags via Twig in some scenarios ([#909](https://github.com/putyourlightson/craft-blitz/issues/909)).

## 5.12.11 - 2026-07-16

- Disabled foreign key checks when inserting element caches to help prevent deadlocks when elements are saved ([#903](https://github.com/putyourlightson/craft-blitz/issues/903)).
- Fixed a bug in which the configured token param name was not being respected when generating URLs ([#902](https://github.com/putyourlightson/craft-blitz/issues/902)).
- Fixed a bug in which Blitz user permissions were not available when using Craft’s Team edition ([#907](https://github.com/putyourlightson/craft-blitz/issues/907)).

## 5.12.10 - 2026-06-30

- Added a helper method `addTags()` to `CacheOptionsModel` ([#900](https://github.com/putyourlightson/craft-blitz/issues/900)).
- Improved the catching of errors when element query params are applied ([#896](https://github.com/putyourlightson/craft-blitz/issues/896)).
- Fixed a bug in which invalid options could be set on a `CacheOptionsModel` instance ([#900](https://github.com/putyourlightson/craft-blitz/issues/900)).
- Fixed a bug in which URLs with expired/invalid tokens were being cached ([#898](https://github.com/putyourlightson/craft-blitz/issues/898)).

## 5.12.9 - 2026-04-11

- Fixed a bug in which the cached include path in a multi-site setup using subfolders was not being served by server redirects ([#875](https://github.com/putyourlightson/craft-blitz/issues/875)).
- Fixed a bug in which the page count was inaccurate in the tracked tags page of the Blitz Diagnostics utility ([#887](https://github.com/putyourlightson/craft-blitz/issues/887)).
- Fixed an error on the nested elements page of the Blitz Diagnostics utility ([#885](https://github.com/putyourlightson/craft-blitz/issues/885)).

## 5.12.8 - 2026-03-20

- The Cloudflare purger now sends requests sequentially rather than in parallel, and can make up to 3 attempts, to help prevent rate limiting when purging a large number of URLs ([#880](https://github.com/putyourlightson/craft-blitz/issues/880)).
- Modifying site URIs via the `EVENT_BEFORE_PURGE_CACHE` event now affects what is purged ([#879](https://github.com/putyourlightson/craft-blitz/issues/879)).

## 5.12.7 - 2026-02-15

- Fixed a bug in which reordering structure entries was not triggering cache refreshes in Craft 5.9.0 and above due to deprecated events ([#869](https://github.com/putyourlightson/craft-blitz/issues/869)).

## 5.12.6 - 2026-01-06

- Added a `shouldInlineIncludes` property to the `CacheRequestService` class that makes it possible to force inline includes programmatically ([#845](https://github.com/putyourlightson/craft-blitz/issues/845)).
- Fixed a bug in which front-end two-factor verification pages were being cached ([#853](https://github.com/putyourlightson/craft-blitz/issues/853)).
- Fixed a bug in which pagination was not working in some sections of the Blitz Diagnostics utility ([#850](https://github.com/putyourlightson/craft-blitz/issues/850)).
- Fixed a bug in which URLs with invalid `x-craft-preview` and `x-craft-live-preview` query string params could be cached ([#858](https://github.com/putyourlightson/craft-blitz/issues/858)).

## 5.12.5 - 2025-09-15

- The inject script is now loaded statically for better compatibility with Content Security Policies, unless the `injectScriptEvent` config setting has been set to a value other than the default `DOMContentLoaded`.

## 5.12.4 - 2025-09-04

- Fixed an issue in which disabled features resulted in error output when running certain console commands ([#642](https://github.com/putyourlightson/craft-blitz/issues/642)).
- Fixed an issue in which Codeception tests could fail due to the request URL being read too early ([#835](https://github.com/putyourlightson/craft-blitz/issues/835)).

## 5.12.3 - 2025-08-14

- Fixed a bug in which the cached include file count was not being correctly calculated ([#833](https://github.com/putyourlightson/craft-blitz/issues/833)).
- Fixed a bug in which cached includes were not being cached in a multi-site setup using subfolders.

## 5.12.2 - 2025-08-11

- Improved the handling of cacheable action requests.
- Improved the tracked actions view in the Blitz Diagnostics utility.
- Fixed a bug in which an error could be thrown when viewing nested content block elements in the Blitz diagnostics utility ([#828](https://github.com/putyourlightson/craft-blitz/issues/828)).
- Fixed a bug in which cached includes were not being cached when included in non-cacheable pages ([#829](https://github.com/putyourlightson/craft-blitz/issues/829)).
- Fixed a bug in which the CSRF variables could result in CORS errors when used in a multi-site setup in which sites use different domains ([#831](https://github.com/putyourlightson/craft-blitz/issues/831)).
- Fixed a bug in which basic authentication credentials using environment variables were not being correctly parsed by the HTTP Generator ([#821](https://github.com/putyourlightson/craft-blitz/issues/821)).
- Fixed a bug in which cached includes were not being cached in a multi-site setup using subfolders.
- Fixed a bug in which image transform URLs containing URL encoded characters were not purged.

## 5.12.1 - 2025-08-02

- Added a `cachedIncludePathParam` config setting that determines the query string path parameter to use for cached includes.

## 5.12.0 - 2025-08-01

> [!NOTE]
> The cache must be cleared _and_ flushed after this update completes.

- Added “Basic” HTTP authentication support to the HTTP Generator ([#821](https://github.com/putyourlightson/craft-blitz/issues/821)).
- Added template, code and backtrace info to tracked element queries in the Blitz diagnostics utility.
- Refactored how cached include URIs are generated to help prevent issues with encoded slashes in URLs ([#823](https://github.com/putyourlightson/craft-blitz/issues/823)).
- Cached includes are no longer cached when the debug toolbar is enabled ([#822](https://github.com/putyourlightson/craft-blitz/issues/822)).
- Cached includes are no longer cached when called via a preview URL ([#804](https://github.com/putyourlightson/craft-blitz/issues/804)).
- Eager-loaded relation field queries are now explicitly excluded from tracking ([#812](https://github.com/putyourlightson/craft-blitz/issues/812), [#817](https://github.com/putyourlightson/craft-blitz/issues/817)).
- Fixed a bug in which assets in local filesystems without public URLs were causing refresh cache jobs to fail ([#819](https://github.com/putyourlightson/craft-blitz/issues/819)).
- Fixed a bug in which URLs with site tokens could be cached.

## 5.11.5 - 2025-06-16

- URIs with period-only segments are no longer cached.
- Fixed a bug in which “cached by Blitz” comments were not being output.
- Fixed a bug in which allowed query string params were not being applied when query string caching was set to `Do not cache URLs with query strings` ([#815](https://github.com/putyourlightson/craft-blitz/issues/815)).

## 5.11.4 - 2025-06-03

- Nested element queries are now distinguished in the Blitz diagnostics report.
- Duplicate foreign keys and indexes are now removed before performing database migrations.

## 5.11.3 - 2025-05-21

- Fixed a bug in which the response content could be empty when disabling caching using page specific options ([#808](https://github.com/putyourlightson/craft-blitz/issues/808)).

## 5.11.2 - 2025-05-20

- Fixed the resetting of auto increment values when using Postgres ([#805](https://github.com/putyourlightson/craft-blitz/issues/805)).

## 5.11.1 - 2025-05-19

- Improved checks for cacheable action requests.

## 5.11.0 - 2025-05-19

- Added a [Datastar](https://putyourlightson.com/plugins/datastar) integration that makes it possible to cache and serve streamed responses.
- Added a `cacheActionRequests` setting that determines whether action requests can be cached.
- Added tracked actions to the Blitz Diagnostics utility.
- Fixed a bug in which an exception could be thrown after Craft Commerce checkout when the order contained one or more custom line items ([#799](https://github.com/putyourlightson/craft-blitz/issues/799)).

## 5.10.5 - 2025-04-28

> [!NOTE]
> The cache should be cleared or refreshed after this update completes.

- Increased the Cloudflare API limit on purge requests to 100 URLs per request.
- Fixed triggering cache refreshes after moving assets between folders ([#784](https://github.com/putyourlightson/craft-blitz/issues/784)).
- Fixed a rendering issue in the tracked query string params section of the Blitz Diagnostics utility ([#790](https://github.com/putyourlightson/craft-blitz/issues/790)).
- Fixed an issue in which relation fields were resulting in element queries being inadvertently tracked.

## 5.10.4 - 2025-04-16

- Fixed a bug in which an exception could be thrown when tracking eager-loaded element queries ([#789](https://github.com/putyourlightson/craft-blitz/issues/789)).

## 5.10.3 - 2025-04-13

- Moving assets between folders now triggers a cache refresh ([#784](https://github.com/putyourlightson/craft-blitz/issues/784)).
- Reverted the minimum plugin version requirement back to 4.x to help ease upgrading.

## 5.10.2 - 2025-04-09

### Added

- Added a `refreshExpiredCacheAfterVisit` config setting that determines whether expired cached pages should be refreshed after being visited by a user.

## 5.10.1 - 2025-04-08

### Added

- Added a `getCacheableSiteUri` event that makes it possible to modify the site URI that Blitz reads from the request.

### Fixed

- Fixed a bug in which the tracking of eager-loaded elements was causing an infinite loop ([#785](https://github.com/putyourlightson/craft-blitz/issues/785)).

## 5.10.0 - 2025-04-07

### Added

- Added support for viewing plugin settings when `allowAdminChanges` is disabled ([#770](https://github.com/putyourlightson/craft-blitz/issues/770)).

### Changed

- Blitz now requires Craft CMS 5.6.0.
- Improved the tracking of eager-loaded fields.
- Improved the tracking of disabled entries in nested and relation field queries.
- Eager-loading params are now explicitly excluded from element query params ([#772](https://github.com/putyourlightson/craft-blitz/issues/772)).

### Removed

- Removed the Blitz Hints utility.

## 5.9.12 - 2025-03-12

### Fixed

- Fixed a bug in which the homepage was not being refreshed when only a Neo field was modified ([#754](https://github.com/putyourlightson/craft-blitz/issues/754)).

## 5.9.11 - 2025-03-06

### Changed

- The sidebar panel is now only visible to users with explicit permission to view it.

### Fixed

- Fixed a bug in which cache files with decoded characters were not being saved ([#767](https://github.com/putyourlightson/craft-blitz/issues/767)).

## 5.9.10 - 2025-01-30

### Changed

- Failed cache generated pages are now more explicitly logged when verbose mode is used.

### Fixed

- Fixed a bug that was throwing an exception when the Redis queue driver was being used ([#752](https://github.com/putyourlightson/craft-blitz/issues/752)).

## 5.9.9 - 2024-12-31

### Changed

- Slashes in inject script params are now decoded to prevent errors when the `AllowEncodedSlashes` directive is disabled.

## 5.9.8 - 2024-12-10

### Changed

- The reasons why pages failed to be generated using the Local Generator are now logged when debug mode is enabled ([#737](https://github.com/putyourlightson/craft-blitz/issues/737)).

## 5.9.7 - 2024-12-06

### Changed

- More deployer settings are now redacted when generating a diagnostics report.
- The existence of cached files is now checked before deletion, to prevent unnecessarily logged warnings ([#741](https://github.com/putyourlightson/craft-blitz/issues/741)).
- The `injectScriptEvent` variable is no longer defined in the global scope, for better compatibility with JavaScript libraries ([#747](https://github.com/putyourlightson/craft-blitz/issues/747)).

## 5.9.6 - 2024-11-15

### Fixed

- Fixed a bug that was preventing cache generation when “Do not cache URLs with query strings” was selected ([#733](https://github.com/putyourlightson/craft-blitz/issues/733)).

## 5.9.5 - 2024-11-13

### Fixed

- Fixed a bug that was preventing cache generation when the “Only Cache Lowercase URIs” setting was enabled.

## 5.9.4 - 2024-11-13

### Fixed

- Fixed a bug introduced in version 5.9.3 that broke cache generation when “Do not cache URLs with query strings” was selected ([#733](https://github.com/putyourlightson/craft-blitz/issues/733)).

## 5.9.3 - 2024-11-07

### Fixed

- Fixed a bug in which pages with query strings in their URLs could be cached even when “Do not cache URLs with query strings” was selected ([#729](https://github.com/putyourlightson/craft-blitz/issues/729)).

## 5.9.2 - 2024-11-04

### Fixed

- Fixed an error that could occur when generating tagged caches in some cases ([#728](https://github.com/putyourlightson/craft-blitz/issues/728)).
- Fixed a bug in which refresh jobs were not being created immediately in some console commands.

## 5.9.1 - 2024-10-22

### Changed

- The element sidebar panel is no longer displayed when no storage driver is selected ([#718](https://github.com/putyourlightson/craft-blitz/issues/718)).
- All inject script events are now called on the `document` element except for `load`, which is called on the `window` element ([#721](https://github.com/putyourlightson/craft-blitz/issues/721)).

### Fixed

- Fixed a bug on the Tracked Element Queries page in the Blitz Diagnostics utility ([#716](https://github.com/putyourlightson/craft-blitz/issues/716)).
- Fixed a bug in the Blitz Diagnostics utility that could throw an error if a custom field existed with the handle `displayName` ([#723](https://github.com/putyourlightson/craft-blitz/issues/723)).
- Fixed a bug in the Blitz Diagnostics utility when using a Postgres database ([#724](https://github.com/putyourlightson/craft-blitz/issues/724)).

## 5.9.0 - 2024-10-04

### Added

- Added the ability to ignore hints in the Blitz Hints utility ([#714](https://github.com/putyourlightson/craft-blitz/issues/714)).

### Changed

- CSRF tokens are now only loaded via a script in non-Sprig requests.

### Fixed

- Fixed a bug that was preventing the organic regeneration of expired cached pages.

## 5.8.1 - 2024-10-01

### Fixed

- Fixed an error that could occur when updating to 5.8.0.

## 5.8.0 - 2024-10-01

### Added

- Added the `onlyCacheLowercaseUris` plugin setting.
- Added `enabled` lightswitches to the URI pattern and query string parameter settings.

### Changed

- The `injectScriptEvent` event is now called on the `window` element instead of `document`.
- Increased the batch size used when flushing the entire cache.

### Fixed

- Fixed some styling issues in the Blitz Diagnostics utility.
- Fixed false positives from appearing in the Blitz Hints utility when querying entry authors ([#710](https://github.com/putyourlightson/craft-blitz/issues/710)).

## 5.7.1 - 2024-08-26

### Fixed

- Fixed a bug in which installing the plugin via the CLI could cause an error ([#705](https://github.com/putyourlightson/craft-blitz/issues/705)).

## 5.7.0 - 2024-08-26 [CRITICAL]

> [!WARNING]
> This update includes a fix for an issue in which Blitz could send incorrect Cache-Control headers. Please [read this article](https://putyourlightson.com/articles/critical-update-for-a-blitz-blunder) to find out whether the issue affects your site, and what you should do. To ensure the changes in this update are applied, the cache should be refreshed after this update completes.

### Added

- Added a check for whether the cache should be refreshed after every request has ended, meaning that setting the `RefreshCacheService::batchMode` property no longer serves a purposes and can be safely removed.
- Added compatibility with Craft 5.3.0 for detecting eager-loading opportunities in the Blitz Hints utility.

### Changed

- The expiry date displayed in the element sidebar panel now reflects the entry’s expiry date, if set and sooner than the cached page’s expiry date ([#698](https://github.com/putyourlightson/craft-blitz/issues/698)).
- The `refreshCacheEnabled` config setting is now actually respected.

### Fixed

- Fixed the default cache control header values that were inadvertently set to incorrect values ([learn more](https://putyourlightson.com/articles/critical-update-for-a-blitz-blunder)).
- Fixed the nested element type count displayed in the Blitz Diagnostics utility.
- Fixed a bug in which the date cached and expiry dates were not being displayed in the correct timezone in the element sidebar panel ([#698](https://github.com/putyourlightson/craft-blitz/issues/698)).
- Fixed a bug in which the homepage was not being displayed as cached in the element sidebar panel.
- Fixed a bug that was causing integrity constraint violation errors to be logged ([#699](https://github.com/putyourlightson/craft-blitz/issues/699)).

### Deprecated

- Deprecated the `RefreshCacheService::batchMode` property.

## 5.6.4 - 2024-08-15

> [!NOTE]
> The cache should be cleared or refreshed after this update completes.

### Changed

- Recreated some database tables to ensure that composite primary keys are correctly created.

## 5.6.3 - 2024-08-15

### Fixed

- Fixed an exception that could be thrown during database migrations when using MariaDB ([#693](https://github.com/putyourlightson/craft-blitz/issues/693)).

## 5.6.2 - 2024-08-05

### Fixed

- Fixed a bug that could throw an exception when viewing tracked entries in the Blitz Diagnostics utility when the database tables have a prefix.
- Fixed the dropping of a foreign key in a database migration ([#693](https://github.com/putyourlightson/craft-blitz/issues/693)).

## 5.6.1 - 2024-08-05

### Fixed

- Fixed a bug that could throw an exception when viewing tracked entries in the Blitz Diagnostics utility when the database tables have a prefix.

## 5.6.0 - 2024-08-05

> [!NOTE]
> For the cache and expiry dates to appear in the new sidebar panel, the cache should be cleared or refreshed after this update completes.

### Added

- Added a sidebar panel to element edit pages ([#690](https://github.com/putyourlightson/craft-blitz/issues/690)).
- Added a `dateCached` column to cache records which is output in the sidebar panel and the Blitz Diagnostics utility.
- Added the ability to track eager-loaded relation fields nested inside matrix blocks ([#657](https://github.com/putyourlightson/craft-blitz/issues/657)).
- Added a structure view to tracked nested element pages in the Blitz Diagnostics utility.

### Changed

- The `craft.blitz.csrfInput()`, `craft.blitz.csrfParam()` and `craft.blitz.csrfToken()` functions now output inline values rather than inject scripts when called via AJAX requests.
- The Commerce integration now only refreshes product variants if their inventory is tracked.

## 5.5.1 - 2024-07-23

### Changed

- Nested element types are now differentiated in the Blitz Diagnostics utility.

### Fixed

- Fixed a bug in which the plugin install migration could throw an exception in version 5.5.0 ([#688](https://github.com/putyourlightson/craft-blitz/issues/688)).

## 5.5.0 - 2024-07-22

> [!IMPORTANT]
> To ensure the changes are applied, the cache should be cleared or refreshed after this update completes.

### Added

- Added the ability for Blitz to track custom field instances with renamed handles ([#682](https://github.com/putyourlightson/craft-blitz/issues/682)).
- Added the ability to view which tags are being tracked by each page in the Blitz Diagnostics utility.
- Added the ability to view which pages/includes are tracking each element in the Blitz Diagnostics utility.

### Changed

- The “Served by Blitz” comment is now also output when the cached output is initially created and served.
- Batch mode is now enabled whenever elements are resaved via a queue job.
- Archived and deleted elements are no longer tracked when populated via eager-loaded element queries.
- Criteria defined in eager-loaded element query mappings are now respected when tracking elements.
- Updated links to Craft documentation to use the 5.x version.

### Fixed

- Fixed a bug in which the presence of legacy File Storage settings in project config was throwing errors when upgrading from Blitz 4 ([#668](https://github.com/putyourlightson/craft-blitz/issues/668)).
- Fixed a bug in which the failed site count was not being correctly displayed in the Blitz Diagnostics recommendations.

## 5.4.0 - 2024-07-04

### Added

- Added the ability for element site status changes to be tracked while not refreshing propagating elements ([#631](https://github.com/putyourlightson/craft-blitz/issues/631)).

## 5.3.4 - 2024-07-03

### Fixed

- Fixed a bug in which the cached page count of sites that contained the paths of other sites could be inaccurately displayed in the Blitz Cache utility.

## 5.3.3 - 2024-06-27

### Fixed

- Fixed a bug in which the priority of refresh cache and driver jobs was interpreted as `0` when set to `null` ([#655](https://github.com/putyourlightson/craft-blitz/issues/655)).
- Fixed an issue in which the priority of batch jobs could be a negative number and therefore jobs would never complete.

## 5.3.2 - 2024-06-18

### Fixed

- Fixed a bug in which modules that were not bootstrapped were throwing an error when generating a report in the Blitz Diagnostics utility ([#668](https://github.com/putyourlightson/craft-blitz/issues/668)).
- Fixed a bug in which incorrect purge requests were being sent to CloudFront for the homepage ([#673](https://github.com/putyourlightson/craft-blitz/issues/673)).

## 5.3.1 - 2024-05-16

### Added

- Added a tracked fields column to the tracked elements page in the Blitz Diagnostics utility.

### Changed

- Sites in the Blitz diagnostics report are now sorted by ID in ascending order.

### Fixed

- Fixed a bug in the Git Deployer that was throwing an error when a cached page no longer existed ([#664](https://github.com/putyourlightson/craft-blitz/issues/664)).

## 5.3.0 - 2024-05-07

### Added

- Added anonymised site names to the Blitz diagnostics report.
- Added a detailed breakdown of element types to the Blitz diagnostics report.
- Added the ability to download the Blitz diagnostics report as a markdown file.

### Changed

- Optimised the refresh cache process by excluding redundantly tracked element queries based on their limit and offset values.

### Fixed

- Fixed the check for whether the `blitz/cache/refresh-expired` console command was executed within the past 24 hours.
- Fixed diagnostics notifications in the control panel.
- Fixed the detection of lazy eager-loaded queries.
- Fixed tracking of some element query attributes.

## 5.2.0 - 2024-04-27

### Added

- Added the ability to generate a diagnostics report in the Blitz Diagnostics utility, that can be shared when requesting support.

## 5.1.6 - 2024-04-26

### Fixed

- Fixed bug in the SQL statement introduced in 5.1.5 when using a Postgres database.

## 5.1.5 - 2024-04-26

### Changed

- Improved the deletion of cache records during the refresh cache process to help avoid database memory issues.

## 5.1.4 - 2024-04-22

### Changed

The `blitz/cache/refresh-cache-tags` and
`blitz/cache/refresh-expired-elements` no longer forcibly generate the cache.

## 5.1.3 - 2024-04-13

### Changed

- Reverted back to listening for resave and propagate element events.

## 5.1.2 - 2024-04-12

### Changed

- Dynamic includes in preview requests are now also sent via AJAX, passing through the token param ([#653](https://github.com/putyourlightson/craft-blitz/issues/653)).

### Fixed

- Fixed a bug in which propagated saves were not triggering refresh cache jobs ([#654](https://github.com/putyourlightson/craft-blitz/issues/654)).

## 5.1.1 - 2024-04-12

### Fixed

- Fixed a bug in which the Blitz Diagnostic utility could throw an error when viewing tracked includes and when using Postgres ([#653](https://github.com/putyourlightson/craft-blitz/issues/653)).
- Fixed an edge-case bug in which cached includes were not being refreshed when expired in a multi-site setup using subfolders.

## 5.1.0 - 2024-04-10

### Added

- Added tracked includes to the Blitz Diagnostics utility.

### Fixed

- Fixed a bug in which cached includes were not being refreshed when a URL was provided.
- Fixed an edge-case bug in which cached includes were not being refreshed when expired.

## 5.0.0 - 2024-04-07

### Added

- Added compatibility with Craft 5.
- Added suggesting the use of the `eagerly()` function to lazy-loaded element queries in the Blitz Hints utility.

### Changed

- The Blitz Hints utility is now powered by Sprig, no longer tracks route variable hints and no longer requires an external package.

### Removed

- Removed the `craft.blitz.getTemplate()` template variable. Use `craft.blitz.includeCached()` or `craft.blitz.includeDynamic()` instead.
- Removed the `craft.blitz.getUri()` template variable. Use `craft.blitz.fetchUri()` instead.
- Removed the `blitz/templates/get` controller action.
- Removed the `cacheElements` config setting. Use `trackElements` instead.
- Removed the `cacheElementQueries` config setting. Use `trackElementQueries` instead.
- Removed the `craft.blitz.options.cacheElements()` template variable. Use `craft.blitz.options.trackElements()` instead.
- Removed the `craft.blitz.options.cacheElementQueries()` template variable. Use `craft.blitz.options.trackElementQueries()` instead.
- Removed the `createGzipFiles` setting.
- Removed the `createBrotliFiles` setting.
- Removed the `BlitzVariable::CACHED_INCLUDE_ACTION` constant. Use `CacheRequestService::CACHED_INCLUDE_ACTION` instead.
- Removed the `BlitzVariable::DYNAMIC_INCLUDE_ACTION` constant. Use `CacheRequestService::DYNAMIC_INCLUDE_ACTION` instead.
- Removed the `ElementTypeHelper::LIVE_STATUSES` constant.
- Removed the `SettingsModel::clearOnRefresh` method. Use `SettingsModel::shouldClearOnRefresh` instead.
- Removed the `SettingsModel::expireOnRefresh` method. Use `SettingsModel::shouldExpireOnRefresh` instead.
- Removed the `SettingsModel::generateOnRefresh` method. Use `SettingsModel::shouldGenerateOnRefresh` instead.
- Removed the `SettingsModel::purgeAfterRefresh` method. Use `SettingsModel::shouldPurgeAfterRefresh` instead.
- Removed the `SettingsModel::generatePageBasedOnQueryString` method. Use `SettingsModel::shouldGeneratePageBasedOnQueryString` instead.
- Removed the `SettingsModel::purgeAssetImages` method. Use `SettingsModel::shouldPurgeAssetImages` instead.
