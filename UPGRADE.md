# Upgrading to Blitz 6

Start from a Craft 5 installation running Blitz 5.17.1. Let all pending Blitz jobs finish before upgrading Craft and Blitz.

The migration updates saved class references. After upgrading, clear the generated pages before flushing the cache records that describe them.

```sh
php artisan blitz:cache clear
php artisan blitz:cache flush
```

To warm the cache, run `php artisan blitz:cache generate` and make sure a worker is listening on Craft’s configured low-priority queue. If a CDN or reverse proxy has cached copies, purge those after the upgrade as well.

Blitz uses Laravel’s default cache store for driver queue locks. On multi-server installs, configure a common lock-capable store for web servers and queue workers, regardless of the page storage driver selected in Blitz.

Use `--site=1`, `--url='https://example.com/news/*'`, or `--tag=news` to scope a `clear`, `flush`, `generate`, `purge`, or `refresh` operation.

## Configuration

Move the contents of the active Craft 5 environment block into a flat array in `config/craft/blitz.php`. The published stub supports prefixed environment variables such as `BLITZ_CACHING_ENABLED`. Explicit entries after the spread take precedence.

Update and export Project Config from a writable environment before deploying it. Blitz accepts the old built-in driver class names at runtime when the deployed YAML still uses them.

File Storage remains the default. If you use `YiiCacheStorage`, select File, Redis, or Database Storage before upgrading. The old `cacheComponent` setting can refer to any Yii cache backend, so choose the replacement explicitly.

For Redis Storage, configure the connection in `config/database.php` and reference it from `config/craft/blitz.php`.

```php
use PutYourLightsOn\Blitz\Storage\RedisStorage;

return [
    'cacheStorageType' => RedisStorage::class,
    'cacheStorageSettings' => [
        'connection' => 'cache',
    ],
];
```

Redis Storage uses the `cache` connection by default. It can share Redis with the rest of the site because Blitz clears only its tagged pages. Database Storage uses Craft’s database connection and a separate table for cached page bodies. Neither driver requires a store in `config/cache.php`.

If you tested an earlier Blitz 6 build with `LaravelCacheStorage`, clear that cache with the earlier build and replace the driver and its `store` setting before updating.

For sites protected by Basic Authentication at the web server or reverse proxy, the HTTP generator still accepts `useBasicAuth`, `username`, and `password` in `cacheGeneratorSettings`. Use environment variable references for credentials to keep them out of Project Config.

Craft 6 puts the page trigger in the query string. Blitz keeps URLs such as `/news?page=2` in separate cache entries even when other query parameters share a cache entry. Update any URI patterns or web server rewrite rules that used the Craft 5 page path.

## PHP entry points

The plugin namespace is now `PutYourLightsOn\Blitz`. Resolve effective settings from the Laravel container.

```php
// Blitz 5
$settings = \putyourlightson\blitz\Blitz::$plugin->settings;

// Blitz 6
$settings = app(\PutYourLightsOn\Blitz\Settings::class);
```

Custom storage drivers implement `PutYourLightsOn\Blitz\Storage\CacheStorage` and receive `PutYourLightsOn\Blitz\Data\SiteUri` values. Register the class in your Blitz configuration and use Laravel constructor injection for its dependencies.

Register cache listeners with Laravel’s event dispatcher. Use `PutYourLightsOn\Blitz\Events\PageCaching` to inspect or change the output and tags before Blitz writes a page. Set `$event->isValid = false` to skip the write. Listen for `PageCached` after the write.

Use `PutYourLightsOn\Blitz\Events\PagesRefreshing` to veto a refresh or change which pages it affects. `PagesRefreshed` fires once the local cache operation completes and any driver work has been queued.

Use `PutYourLightsOn\Blitz\Events\PagesFlushing` to veto a flush or change the URLs in a scoped flush. `PagesFlushed` fires after the flush completes.
