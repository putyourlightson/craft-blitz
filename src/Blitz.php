<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz;

use CraftCms\Cms\Asset\Events\AssetFileChanged;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\Events\ElementDeleting;
use CraftCms\Cms\Element\Events\ElementMetadataResolving;
use CraftCms\Cms\Element\Events\ElementMovedInStructure;
use CraftCms\Cms\Element\Events\ElementPersisted;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Events\ElementSlugAndUriUpdated;
use CraftCms\Cms\Element\Events\ElementSlugAndUriUpdating;
use CraftCms\Cms\Element\Queries\Events\ElementQueryCacheTagsResolving;
use CraftCms\Cms\Element\Queries\Events\ElementsHydrated;
use CraftCms\Cms\Http\Controllers\PluginsController;
use CraftCms\Cms\Http\Controllers\PluginStore\InstallController;
use CraftCms\Cms\Http\Middleware\CollectCacheDependencies;
use CraftCms\Cms\Http\Middleware\HandleTemplateRequest;
use CraftCms\Cms\Image\Events\AssetTransformsInvalidated;
use CraftCms\Cms\Image\Events\AssetTransformsInvalidating;
use CraftCms\Cms\Mcp\CapabilityRegistry;
use CraftCms\Cms\Plugin\Events\PluginInstalled;
use CraftCms\Cms\Plugin\Plugin;
use CraftCms\Cms\Structure\Events\ElementUpdated;
use CraftCms\Cms\Structure\Events\StructureElementUpdating;
use CraftCms\Cms\Twig\Variables\CraftVariable;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Data\Permission;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Override;
use PutYourLightsOn\Blitz\Console\Commands\CacheCommand;
use PutYourLightsOn\Blitz\Cp\SettingsUi;
use PutYourLightsOn\Blitz\Dashboard\Widgets\CacheWidget;
use PutYourLightsOn\Blitz\Data\CacheOptions;
use PutYourLightsOn\Blitz\Deploy\Deployer;
use PutYourLightsOn\Blitz\Element\CacheMetadata;
use PutYourLightsOn\Blitz\Element\PurgeAssetFiles;
use PutYourLightsOn\Blitz\Element\QueryDependencies;
use PutYourLightsOn\Blitz\Element\RefreshElements;
use PutYourLightsOn\Blitz\Element\RefreshStructures;
use PutYourLightsOn\Blitz\Element\TrackEntryExpiry;
use PutYourLightsOn\Blitz\Element\TrackHydratedElements;
use PutYourLightsOn\Blitz\Generate\CacheGenerator;
use PutYourLightsOn\Blitz\Http\Middleware\ReadPageCache;
use PutYourLightsOn\Blitz\Http\Middleware\RedirectToWelcome;
use PutYourLightsOn\Blitz\Http\Middleware\WritePageCache;
use PutYourLightsOn\Blitz\Http\Requests\SaveSettingsRequest;
use PutYourLightsOn\Blitz\Mcp\Capabilities\CacheTools;
use PutYourLightsOn\Blitz\Purge\CachePurger;
use PutYourLightsOn\Blitz\Storage\CacheStorage;
use PutYourLightsOn\Blitz\Storage\PageCache;
use PutYourLightsOn\Blitz\Twig\Variables\Blitz as TwigVariable;
use PutYourLightsOn\Blitz\Utility\Utilities\CacheUtility;

use function CraftCms\Cms\t;

/**
 * @method Settings getSettings()
 */
class Blitz extends Plugin
{
    public bool $hasCpSettings = true;
    public bool $hasReadOnlyCpSettings = true;
    public string $schemaVersion = '6.0.0.0';
    public string $minVersionRequired = '5.17.1';

    protected array $commands = [CacheCommand::class];
    protected array $utilities = [CacheUtility::class];
    protected array $widgets = [CacheWidget::class];
    protected array $events = [
        AssetFileChanged::class => PurgeAssetFiles::class,
        CacheTagsInvalidated::class => RefreshElements::class,
        ElementQueryCacheTagsResolving::class => QueryDependencies::class,
        ElementsHydrated::class => TrackHydratedElements::class,
        ElementMetadataResolving::class => CacheMetadata::class,
        ElementSaved::class => TrackEntryExpiry::class,
    ];

    protected array $publishables = [
        __DIR__ . '/../resources/css/cp.css' => 'css/cp.css',
        __DIR__ . '/../resources/css/welcome.css' => 'css/welcome.css',
        __DIR__ . '/../resources/images/putyourlightson-logo.svg' => 'images/putyourlightson-logo.svg',
        __DIR__ . '/../resources/js/blitzInjectScript.js' => 'js/blitzInjectScript.js',
        __DIR__ . '/icon.svg' => 'images/blitz.svg',
    ];

    #[Override]
    public function register(): void
    {
        parent::register();
        $this->app->singleton(Settings::class, fn() => $this->getSettings());
        $this->app->scoped(CacheOptions::class, function(): CacheOptions {
            $settings = $this->getSettings();
            $options = new CacheOptions([
                'cachingEnabled' => $settings->cachingEnabled,
                'trackElements' => $settings->trackElements,
                'trackElementQueries' => $settings->trackElementQueries,
                'outputComments' => $settings->outputComments,
            ]);

            return $options->cacheDuration($settings->cacheDuration);
        });
        $this->app->scoped(TwigVariable::class);
        $this->app->scoped(CacheStorage::class, function(): CacheStorage {
            $settings = $this->getSettings();
            if (in_array(strtolower($settings->cacheStorageType), [
                'putyourlightson\\blitz\\drivers\\storage\\yiicachestorage',
                'putyourlightson\\blitz\\storage\\laravelcachestorage',
            ], true)) {
                throw new InvalidArgumentException('Choose File, Redis, or Database Storage when upgrading Blitz from Yii or Laravel Cache Storage.');
            }

            return $this->app->make($settings->cacheStorageType, $settings->cacheStorageSettings);
        });
        $this->app->scoped(CachePurger::class, function(): CachePurger {
            $settings = $this->getSettings();

            return $this->app->make($settings->cachePurgerType, $settings->cachePurgerSettings);
        });
        $this->app->scoped(CacheGenerator::class, function(): CacheGenerator {
            $settings = $this->getSettings();

            return $this->app->make($settings->cacheGeneratorType, $settings->cacheGeneratorSettings);
        });
        $this->app->scoped(Deployer::class, function(): Deployer {
            $settings = $this->getSettings();

            return $this->app->make($settings->deployerType, $settings->deployerSettings);
        });
    }

    public function boot(CapabilityRegistry $capabilities): void
    {
        CraftVariable::macro('blitz', fn() => app(TwigVariable::class));
        $capabilities->register(CacheTools::class);
        Event::listen(ElementDeleting::class, RefreshElements::class . '@deleting');
        Event::listen(ElementSaving::class, RefreshElements::class . '@saving');
        Event::listen(ElementPersisted::class, RefreshElements::class . '@persisted');
        Event::listen(ElementSlugAndUriUpdating::class, RefreshElements::class . '@uriUpdating');
        Event::listen(ElementSlugAndUriUpdated::class, RefreshElements::class . '@uriUpdated');
        Event::listen(StructureElementUpdating::class, RefreshStructures::class . '@updating');
        Event::listen(ElementMovedInStructure::class, RefreshStructures::class . '@moved');
        Event::listen(ElementUpdated::class, RefreshStructures::class . '@updated');
        Event::listen(AssetTransformsInvalidating::class, PurgeAssetFiles::class . '@transformsInvalidating');
        Event::listen(AssetTransformsInvalidated::class, PurgeAssetFiles::class . '@transformsInvalidated');

        $this->app->booted(function(): void {
            $router = $this->app['router'];
            $router->pushMiddlewareToGroup('craft.cp', RedirectToWelcome::class);
            $group = $router->getMiddlewareGroups()['craft.web'];
            $index = array_search(HandleTemplateRequest::class, $group, true);
            array_splice($group, $index === false ? count($group) : $index, 0, [ReadPageCache::class]);
            $router->middlewareGroup('craft.web', $group);
            $router->prependMiddlewareToGroup('craft', WritePageCache::class);
            $kernel = $this->app->make(KernelContract::class);
            if ($kernel instanceof Kernel) {
                $kernel->addToMiddlewarePriorityBefore(CollectCacheDependencies::class, WritePageCache::class);
            }
        });
    }

    #[Override]
    public function getSettingsRequestClass(): string
    {
        return SaveSettingsRequest::class;
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext()): ?Ui
    {
        return $this->app->make(SettingsUi::class)->make($context);
    }

    public function log(string $message, array $params = [], string $level = 'info'): void
    {
        Log::build([
            'driver' => 'single',
            'path' => storage_path('logs/blitz.log'),
            'level' => 'info',
        ])->log($level, t($message, $params, 'blitz'));
    }

    #[Override]
    protected static function createSettings(): Settings
    {
        return new Settings();
    }

    #[Override]
    protected function afterInstall(): void
    {
        $request = request();
        $action = $request->route()?->getActionName();
        if (!in_array($action, [PluginsController::class . '@install', InstallController::class . '@craftInstall'], true)) {
            return;
        }

        Event::listen(PluginInstalled::class, function(PluginInstalled $event) use ($request, $action): void {
            if ($event->plugin !== $this) {
                return;
            }

            if ($action === PluginsController::class . '@install') {
                // Craft’s installer uses its usual signed redirect for both JSON and form responses.
                $request->merge(['redirect' => Crypt::encrypt(RedirectToWelcome::url())]);
            } elseif ($request->hasSession()) {
                // Let the Plugin Store finish its license step before navigating to settings.
                $request->session()->put(RedirectToWelcome::SESSION_KEY, true);
            }
        });
    }

    #[Override]
    protected function getCacheOptions(): array
    {
        return [
            'blitz' => [
                'label' => t('Blitz cache', category: 'blitz'),
                'action' => fn() => $this->app->make(PageCache::class)->clearAll(),
            ],
        ];
    }

    #[Override]
    protected function getPermissions(): array
    {
        $labels = [
            'clear' => 'Clear cache',
            'flush' => 'Flush cache',
            'purge' => 'Purge cache',
            'generate' => 'Generate cache',
            'generate-site' => 'Generate site cache',
            'generate-urls' => 'Generate cached URLs',
            'generate-tagged' => 'Generate tagged cache',
            'deploy' => 'Remote deploy',
            'refresh' => 'Refresh cache',
            'refresh-expired' => 'Refresh expired cache',
            'refresh-site' => 'Refresh site cache',
            'refresh-urls' => 'Refresh cached URLs',
            'refresh-tagged' => 'Refresh tagged cache',
            'refresh-page' => 'Refresh pages via the sidebar panel',
            'view-sidebar-panel' => 'View sidebar panel on element edit pages',
        ];

        $permissions = [];
        foreach ($labels as $key => $label) {
            $permissions[] = new Permission('blitz:' . $key, t($label, category: 'blitz'));
        }

        return $permissions;
    }
}
