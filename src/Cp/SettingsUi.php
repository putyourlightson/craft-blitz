<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Cp;

use CraftCms\Cms\Cp\Html\ContentHtml;
use CraftCms\Cms\Http\Controllers\PluginsController;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Control;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Table;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Enums\FieldWidth;
use CraftCms\Cms\Ui\Nodes\Container;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\Tab;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\View\HtmlStack;
use PutYourLightsOn\Blitz\Blitz;
use PutYourLightsOn\Blitz\Deploy\DummyDeployer;
use PutYourLightsOn\Blitz\Deploy\GitDeployer;
use PutYourLightsOn\Blitz\Generate\HttpGenerator;
use PutYourLightsOn\Blitz\Generate\LocalGenerator;
use PutYourLightsOn\Blitz\Purge\CloudflarePurger;
use PutYourLightsOn\Blitz\Purge\DummyPurger;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\DatabaseStorage;
use PutYourLightsOn\Blitz\Storage\FileStorage;
use PutYourLightsOn\Blitz\Storage\RedisStorage;

use function CraftCms\Cms\t;

readonly class SettingsUi
{
    public function __construct(
        private Blitz $plugin,
        private Settings $settings,
        private Sites $sites,
        private HtmlStack $html,
        private ContentHtml $contentHtml,
    ) {
    }

    public function make(UiContext $context): Ui
    {
        $general = Tab::make('general', t('General Settings', category: 'blitz'));
        $storage = Tab::make('storage', t('Cache Storage', category: 'blitz'));
        $generation = Tab::make('generation', t('Cache Generation', category: 'blitz'));
        $purging = Tab::make('purging', t('Reverse Proxy Purging', category: 'blitz'));
        $deployment = Tab::make('deployment', t('Remote Deployment', category: 'blitz'));
        $advanced = Tab::make('advanced', t('Advanced Settings', category: 'blitz'));
        $settings = $this->settings;
        $welcome = $this->showsWelcome() && $context->mode === ControlMode::Editable;
        $overrides = config('craft.blitz', []);
        $current = static fn(string $key): mixed => array_key_exists($key, $overrides)
            ? $settings->$key
            : ($context->values['settings'][$key] ?? $settings->$key);
        $add = function(
            Container $container, string $label, string $key, Control $control, string $instructions,
            FieldWidth $width = FieldWidth::Full, bool $visible = true, ?string $info = null, ?string $docs = null,
        ) use ($overrides): void {
            $label = t($label, category: 'blitz');
            $instructions = t($instructions, category: 'blitz');
            if ($info !== null) {
                $markdown = t($info, category: 'blitz');
                if ($docs !== null) {
                    $markdown .= "\n\n[" . t('Learn more', category: 'blitz') . "](https://putyourlightson.com/plugins/blitz#$docs)";
                }
                $button = Html::tag('craft-info-icon', $this->settingsInfoHtml($markdown), [
                    'label' => t('More info about {field}', ['field' => $label], 'blitz'),
                ]);
                $instructions = Html::tag('div', Html::encode($instructions) . ' ' . $button);
            }
            $field = Field::make($label, $control)->instructions($instructions)->width($width)->visible($visible);
            if (array_key_exists($key, $overrides)) {
                $control->mode(ControlMode::ReadOnly);
                $field->warning(t('This is being overridden by the `{setting}` config setting.', ['setting' => $key], 'blitz'));
            }
            $container->add($field);
        };

        $caching = $invalidation = $patterns = $general;
        if ($welcome) {
            $this->html->cssFile($this->plugin->asset('css/welcome.css'));
            $general->add(
                $this->welcomeBanner(),
                Heading::make('blitz-welcome-steps', t('Get started in three simple steps:', category: 'blitz')),
            );
            $caching = $this->welcomeStep($general, 1, 'Enable caching');
            $invalidation = $this->welcomeStep($general, 2, 'Select an invalidation mode');
            $patterns = $this->welcomeStep($general, 3, 'Add at least one included URI pattern');
        }
        $add($caching, 'Caching Enabled', 'cachingEnabled', Lightswitch::make('cachingEnabled'),
            'Whether caching should be enabled.', FieldWidth::Half,
            info: 'With this setting enabled, Blitz will begin caching pages according to the included/excluded URI patterns. Disabling this setting will prevent Blitz from caching any new pages.');
        $add($caching, 'Refresh Cache Automatically', 'refreshCacheEnabled', Lightswitch::make('refreshCacheEnabled'),
            'Whether to refresh cached pages automatically when their content changes.', FieldWidth::Half);
        $add($invalidation, 'Refresh Mode', 'refreshMode', Choice::make('refreshMode')->withoutPlaceholder()->options([
            ['value' => Settings::REFRESH_MODE_CLEAR_AND_GENERATE, 'label' => t('Clear the cache and regenerate in a queue job', category: 'blitz')],
            ['value' => Settings::REFRESH_MODE_EXPIRE_AND_GENERATE, 'label' => t('Expire the cache and regenerate in a queue job', category: 'blitz')],
            ['value' => Settings::REFRESH_MODE_CLEAR, 'label' => t('Clear the cache, regenerate manually or organically', category: 'blitz')],
            ['value' => Settings::REFRESH_MODE_EXPIRE, 'label' => t('Expire the cache, regenerate manually or organically', category: 'blitz')],
        ]), 'Determines when and how the cache should be refreshed.', info: <<<'MARKDOWN'
            **Clear the cache and regenerate in a queue job**\
            Select this if updated content should be applied as soon as possible and if cached pages should be automatically regenerated.

            **Expire the cache and regenerate in a queue job**\
            Select this for higher traffic sites, to continue serving expired (stale) cached pages until they are automatically regenerated.

            **Clear the cache, regenerate manually or organically**\
            Select this if updated content should be applied as soon as possible but if cached pages should be regenerated manually (via a cron job) or organically (when pages are visited).

            **Expire the cache, regenerate manually or organically\***\
            Select this for higher traffic sites, to continue serving expired (stale) cached pages until they are regenerated manually (via a cron job) or organically (when pages are visited).

            *\*Organic regeneration can only work when requests reach the web server, meaning that when using server or PHP rewrites, cached pages must be regenerated manually.*
            MARKDOWN,
            docs: 'refresh-mode');

        $patternColumns = [
            'enabled' => ['heading' => t('Enabled', category: 'blitz'), 'type' => 'lightswitch'],
            'siteId' => ['heading' => t('Site ID', category: 'blitz'), 'type' => 'singleline'],
            'uriPattern' => [
                'heading' => t('URI Pattern', category: 'blitz'), 'type' => 'singleline',
                'infoHtml' => $this->settingsInfoHtml(t('The URI pattern relative to the site’s base URL. Regular expressions are used for pattern matching.', category: 'blitz') . <<<'MARKDOWN'


                    - A blank field matches the homepage.
                    - `.*` matches everything.
                    - `.` matches any character.
                    - `\d` matches any digit.
                    - `\w` matches any word character.
                    - `entries` matches anything containing “entries”.
                    - `^entries` matches anything beginning with “entries”.
                    - `^entries/entry$` matches an exact URI.
                    MARKDOWN
                    . "\n\n[" . t('Learn more', category: 'blitz') . '](https://putyourlightson.com/plugins/blitz#included-excluded-uri-patterns)'),
            ],
        ];
        $add($patterns, 'Included URI Patterns', 'includedUriPatterns', Table::make('includedUriPatterns')
            ->columns($patternColumns)->allowAdd()->allowDelete()->allowReorder(),
            'The URI patterns to include in caching.',
            info: 'Only URIs that match one or more included URI patterns will be cached.');
        $add($patterns, 'Excluded URI Patterns', 'excludedUriPatterns', Table::make('excludedUriPatterns')
            ->columns($patternColumns)->allowAdd()->allowDelete()->allowReorder(),
            'The URI patterns to exclude from caching.',
            info: 'URIs that match one or more excluded URI patterns will not be cached. Excluded URI patterns will override any matching included URI patterns.');
        if ($welcome) {
            $general->add(Group::make('blitz-welcome-next', [MarkdownContent::make('blitz-welcome-next-copy', implode("\n\n", [
                t('Save the settings and your site pages will automatically be cached when visited.', category: 'blitz'),
                t('If you like, you can generate the entire cache using the [Blitz Cache Utility]({url}).',
                    ['url' => Url::cpUrl('utilities/blitz-cache')], 'blitz'),
                t('More in the [Getting Started Guide](https://putyourlightson.com/plugins/blitz#getting-started).', category: 'blitz'),
            ]))->displayInPane(false)]));
        }

        $storageType = $current('cacheStorageType');
        $add($storage, 'Cache Storage', 'cacheStorageType', Choice::make('cacheStorageType')->reactive()->withoutPlaceholder()->options($this->driverOptions([
            FileStorage::class => 'Blitz File Storage',
            RedisStorage::class => 'Redis Storage',
            DatabaseStorage::class => 'Database Storage',
        ], $settings->cacheStorageTypes, $settings->cacheStorageType)), 'The storage type to use for storing cached pages.',
            info: 'The storage type determines how and where cached pages are stored. You can extend Blitz to add your own or third-party cache storage types.',
            docs: 'cache-storage');
        $add($storage, 'Folder Path', 'cacheStorageSettings',
            Text::make('cacheStorageSettings.folderPath')->value('@webroot/cache/blitz')->monospace(),
            'The path to your cache folder.', FieldWidth::Half, $storageType === FileStorage::class,
            info: 'The folder path should be in the site’s public webroot if the cached files should be publicly available.');
        $add($storage, 'Redis Connection', 'cacheStorageSettings',
            Text::make('cacheStorageSettings.connection')->value('cache'),
            'The Redis connection name from `config/database.php`. The default is `cache`. Use a connection to a separate Redis database or instance to keep Blitz pages out of general cache flushes.',
            FieldWidth::Half, $storageType === RedisStorage::class);
        $add($storage, 'Compress Cached Values', 'cacheStorageSettings',
            Lightswitch::make('cacheStorageSettings.compressCachedValues')->value(false),
            $storageType === FileStorage::class
                ? 'Whether compressed versions of cached files should be created using gzip.'
                : 'Whether cached values should be compressed using gzip.',
            FieldWidth::Half,
            in_array($storageType, [FileStorage::class, RedisStorage::class, DatabaseStorage::class], true),
            info: $storageType === FileStorage::class
                ? 'With this setting enabled, Blitz will compress cached files using gzip and write them to `index.html.gz` files for improved performance (requires extra code when using server rewrites).'
                : 'With this setting enabled, Blitz will compress cached values using gzip, resulting in reduced storage and improved performance. The cache should be cleared or refreshed after changing this setting.',
            docs: $storageType === FileStorage::class ? 'server-rewrites' : null);

        $generatorType = $current('cacheGeneratorType');
        $add($generation, 'Cache Generator', 'cacheGeneratorType', Choice::make('cacheGeneratorType')->reactive()->withoutPlaceholder()->options($this->driverOptions([
            HttpGenerator::class => 'HTTP Generator',
            LocalGenerator::class => 'Local Generator',
        ], $settings->cacheGeneratorTypes, $settings->cacheGeneratorType)), 'The generator type to use for generating the cache.',
            info: 'The generator determines how the cache is generated. You can extend Blitz to add your own or third-party cache generators.',
            docs: 'cache-generation');
        $hasGeneratorOptions = in_array($generatorType, [HttpGenerator::class, LocalGenerator::class], true);
        $add($generation, 'Concurrency', 'cacheGeneratorSettings',
            Text::make('cacheGeneratorSettings.concurrency')->inputType('number')->min(1)->step(1)->value(3),
            $generatorType === LocalGenerator::class
                ? 'The max number of concurrent PHP processes to use when generating the cache.'
                : 'The max number of concurrent requests to use when generating the cache.',
            FieldWidth::Half, $hasGeneratorOptions,
            info: 'The higher the number, the faster the cache will be generated but the more server processing will be required. A value between 1 and 5 is recommended.');
        $add($generation, 'Timeout (seconds)', 'cacheGeneratorSettings',
            Text::make('cacheGeneratorSettings.timeout')->inputType('number')->min(1)->step(1)->value(60),
            'The maximum time in seconds for each request or PHP process.', FieldWidth::Half, $hasGeneratorOptions);
        $showBasicAuth = $generatorType === HttpGenerator::class;
        $showCredentials = $showBasicAuth && (bool)($current('cacheGeneratorSettings')['useBasicAuth'] ?? false);
        $add($generation, 'Use Basic Authentication', 'cacheGeneratorSettings',
            Lightswitch::make('cacheGeneratorSettings.useBasicAuth')->value(false)->reactive(),
            'Whether to use basic HTTP authentication for requests.', visible: $showBasicAuth,
            info: 'A username and password are required when using [“Basic” HTTP authentication](https://developer.mozilla.org/en-US/docs/Web/HTTP/Guides/Authentication#basic_authentication_scheme).');
        $add($generation, 'Basic Authentication Username', 'cacheGeneratorSettings',
            Text::make('cacheGeneratorSettings.username'),
            'The username to use for basic authentication requests.', FieldWidth::Half, $showCredentials);
        $add($generation, 'Basic Authentication Password', 'cacheGeneratorSettings',
            Text::make('cacheGeneratorSettings.password')->inputType('password')->autocomplete('new-password'),
            'The password to use for basic authentication requests.', FieldWidth::Half, $showCredentials);
        $add($generation, 'Custom Site URIs', 'customSiteUris', Table::make('customSiteUris')->columns([
            'siteId' => ['heading' => t('Site ID', category: 'blitz'), 'type' => 'singleline'],
            'uri' => [
                'heading' => t('URI', category: 'blitz'), 'type' => 'singleline',
                'info' => t('A relative URI that belongs to the specified site.', category: 'blitz'),
            ],
        ])->allowAdd()->allowDelete()->allowReorder(), 'Custom site URIs to include when generating the cache.',
            info: 'Add any URIs that Craft doesn’t know about here and they will be generated when either a site or the entire cache is generated.');

        $purgerType = $current('cachePurgerType');
        $add($purging, 'Reverse Proxy Purger', 'cachePurgerType', Choice::make('cachePurgerType')->reactive()->withoutPlaceholder()->options($this->driverOptions([
            DummyPurger::class => 'None',
            CloudflarePurger::class => 'Cloudflare',
        ], $settings->cachePurgerTypes, $settings->cachePurgerType)), 'A purger to use for clearing cache in a reverse proxy.',
            info: 'A purger allows you to use a reverse proxy cache service and CDN such as Cloudflare to deliver cached pages. Selecting a purger will tell Blitz to automatically purge the appropriate pages whenever they are updated. You can extend Blitz to add your own or third-party reverse proxy purgers.',
            docs: 'reverse-proxy-purging');
        $deployerType = $current('deployerType');
        $add($deployment, 'Remote Deployer', 'deployerType', Choice::make('deployerType')->reactive()->withoutPlaceholder()->options($this->driverOptions([
            DummyDeployer::class => 'None',
            GitDeployer::class => 'Git',
        ], $settings->deployerTypes, $settings->deployerType)), 'A deployer to use for remotely deploying cached files.',
            info: 'A deployer allows you to deploy cached files to a remote location. Selecting a deployer will tell Blitz to automatically deploy the appropriate pages once they have been generated. You can extend Blitz to add your own or third-party deployers.',
            docs: 'remote-deployment');

        $showCloudflare = $purgerType === CloudflarePurger::class;
        $showGit = $deployerType === GitDeployer::class;
        foreach ($this->sites->getAllSites() as $site) {
            $add($purging, t('Zone ID for {site}', ['site' => $site->name], 'blitz'), 'cachePurgerSettings',
                Text::make(['cachePurgerSettings', 'zoneIds', $site->uid, 'zoneId']),
                'Choose which sites should be purged by entering their zone IDs.', visible: $showCloudflare,
                info: 'The zone ID for each site can be found on the “Overview” screen of your domains in your Cloudflare account. This can be set to an environment variable.');
            $repository = ['deployerSettings', 'gitRepositories', $site->uid];
            $add($deployment, t('Repository Path for {site}', ['site' => $site->name], 'blitz'), 'deployerSettings',
                Text::make([...$repository, 'repositoryPath'])->placeholder('@root/path/to/repo'),
                'Choose which repositories to commit and push to for each site.', visible: $showGit,
                info: "The folder path to an existing local repository. This can be set to an environment variable, or begin with an alias such as `@root`.\n\n"
                    . 'Cached files will be commited and pushed to existing Git repositories using the specified settings. Git must already be installed on the server and the repositories must already exist in the provided paths.',
                docs: 'remote-deployment');
            $add($deployment, t('Branch for {site}', ['site' => $site->name], 'blitz'), 'deployerSettings',
                Text::make([...$repository, 'branch'])->placeholder('main'),
                'The branch to push cached files to.', FieldWidth::Half, $showGit);
            $add($deployment, t('Remote for {site}', ['site' => $site->name], 'blitz'), 'deployerSettings',
                Text::make([...$repository, 'remote'])->placeholder('origin'),
                'The Git remote to push cached files to.', FieldWidth::Half, $showGit);
        }
        $authentication = $current('cachePurgerSettings')['authenticationMethod'] ?? 'apiToken';
        $add($purging, 'Purge by Site Tag', 'cachePurgerSettings',
            Lightswitch::make('cachePurgerSettings.purgeBySiteTag')->value(false),
            'Enable this if multiple sites share a Cloudflare zone and you want to purge a site’s cached pages without clearing the cache for the entire zone. Avoid using server rewrites to serve cached files directly, since they bypass Blitz’s cache tags. After enabling this setting, purge the affected zones once in Cloudflare to clear previously untagged entries.',
            visible: $showCloudflare);
        $add($purging, 'Authentication Method', 'cachePurgerSettings',
            Choice::make('cachePurgerSettings.authenticationMethod')->reactive()->withoutPlaceholder()->value('apiToken')->options([
                ['value' => 'apiToken', 'label' => t('API Token', category: 'blitz')],
                ['value' => 'apiKey', 'label' => t('API Key', category: 'blitz')],
            ]), 'The authentication method for connecting to the Cloudflare API.', visible: $showCloudflare);
        $add($purging, 'API Token', 'cachePurgerSettings',
            Text::make('cachePurgerSettings.apiToken')->inputType('password'),
            'The API token for your Cloudflare account (API tokens can be created [here](https://dash.cloudflare.com/profile/api-tokens)). The token must have the permission `Cache Purge → Purge` for at least the zone(s) above.',
            visible: $showCloudflare && $authentication !== 'apiKey');
        $add($purging, 'API Key', 'cachePurgerSettings',
            Text::make('cachePurgerSettings.apiKey')->inputType('password'),
            'The global API key for your Cloudflare account (API keys can be created [here](https://dash.cloudflare.com/profile/api-tokens)).',
            FieldWidth::Half, $showCloudflare && $authentication === 'apiKey');
        $add($purging, 'Email', 'cachePurgerSettings',
            Text::make('cachePurgerSettings.email'),
            'The email address associated with your Cloudflare account.', FieldWidth::Half, $showCloudflare && $authentication === 'apiKey');

        $add($deployment, 'Commit Message', 'deployerSettings',
            Text::make('deployerSettings.commitMessage')->value('Blitz auto commit'),
            'The commit message will be parsed for twig tags.', visible: $showGit);
        $add($deployment, 'Username', 'deployerSettings', Text::make('deployerSettings.username'),
            'The username of the Git account.', FieldWidth::Half, $showGit);
        $add($deployment, 'Personal Access Token', 'deployerSettings',
            Text::make('deployerSettings.personalAccessToken')->inputType('password'),
            'A personal access token for the Git account.', FieldWidth::Half, $showGit,
            info: 'Personal access tokens are used in place of a password when performing Git operations. They can be created through your Git service provider.',
            docs: 'remote-deployment');
        $add($deployment, 'Name', 'deployerSettings', Text::make('deployerSettings.name'),
            'The name to use when performing the commit.', FieldWidth::Half, $showGit);
        $add($deployment, 'User Email', 'deployerSettings', Text::make('deployerSettings.email'),
            'The email address to use when performing the commit.', FieldWidth::Half, $showGit);
        $add($deployment, 'Commands Before', 'deployerSettings',
            Textarea::make('deployerSettings.commandsBefore')->value(''),
            'Commands to run before the Git commit.', FieldWidth::Half, $showGit);
        $add($deployment, 'Commands After', 'deployerSettings',
            Textarea::make('deployerSettings.commandsAfter')->value(''),
            'Commands to run after the Git commit.', FieldWidth::Half, $showGit);

        $add($advanced, 'Server-Side Includes', 'ssiEnabled', Lightswitch::make('ssiEnabled'),
            'Whether SSI is enabled on the server.', FieldWidth::Half,
            info: 'With this setting enabled, Blitz will fetch cached includes using Server-Side Includes (SSI), which must be enabled on the server.');
        $add($advanced, 'Edge-Side Includes', 'esiEnabled', Lightswitch::make('esiEnabled'),
            'Whether ESI is enabled on the server.', FieldWidth::Half,
            info: 'With this setting enabled, Blitz will fetch cached includes using Edge-Side Includes (ESI), which must be enabled on the server.');
        $add($advanced, 'Only Cache Lowercase URIs', 'onlyCacheLowercaseUris', Lightswitch::make('onlyCacheLowercaseUris'),
            'Whether only URIs containing lowercase characters should be cached.', FieldWidth::Half,
            info: 'With this setting enabled, URIs containing uppercase characters will not be cached by Blitz. Redirecting uppercase URIs to lowercase URIs using server rewrites may be recommended.');
        $add($advanced, 'Cache Action Requests', 'cacheActionRequests', Lightswitch::make('cacheActionRequests'),
            'Whether action requests can be cached.', FieldWidth::Half,
            info: 'With this setting enabled, action requests will be cached according to the included/excluded URI patterns. You should be careful to only include action requests that are safe to cache.');
        $add($advanced, 'Query String Caching', 'queryStringCaching', Choice::make('queryStringCaching')->reactive()->withoutPlaceholder()->options([
            ['value' => Settings::QUERY_STRINGS_DO_NOT_CACHE_URLS, 'label' => t('Do not cache URLs with query strings', category: 'blitz')],
            ['value' => Settings::QUERY_STRINGS_CACHE_URLS_AS_UNIQUE_PAGES, 'label' => t('Cache URLs with query strings as unique pages', category: 'blitz')],
            ['value' => Settings::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE, 'label' => t('Cache URLs with query strings as the same page', category: 'blitz')],
        ]), 'Whether URLs with query strings should be cached and how. Clear or refresh the cache after changing this setting.',
            info: <<<'MARKDOWN'
                **Do not cache URLs with query strings**\
                URLs with query strings (anything following a `?` in a URL) will not be cached.

                **Cache URLs with query strings as unique pages**\
                URLs with query strings will be cached as unique pages, so `domain.com/about`, `domain.com/about?utm_source=twitter` and `domain.com/about?utm_source=facebook` will be cached separately.

                **Cache URLs with query strings as the same page**\
                URLs with query strings will be cached as the same page, so `domain.com/about`, `domain.com/about?utm_source=twitter` and `domain.com/about?utm_source=facebook` will all be cached with the same output.
                MARKDOWN,
            docs: 'query-string-caching');
        $queryStringCaching = $current('queryStringCaching');
        $showParameters = (int)$queryStringCaching !== Settings::QUERY_STRINGS_DO_NOT_CACHE_URLS;
        $parameterColumns = [
            'enabled' => $patternColumns['enabled'],
            'siteId' => $patternColumns['siteId'],
            'queryStringParam' => [
                'heading' => t('Query String Parameter', category: 'blitz'), 'type' => 'singleline',
                'info' => t('The name of the query string parameter. Regular expressions are used for pattern matching.', category: 'blitz'),
            ],
        ];
        $add($advanced, 'Included Query String Parameters', 'includedQueryStringParams', Table::make('includedQueryStringParams')
            ->columns($parameterColumns)->allowAdd()->allowDelete()->allowReorder(),
            'The query string parameters to include (retain) when caching a URL.', visible: $showParameters,
            info: 'Query string parameters to include when caching a URL. This setting does *not* determine which pages are cached based on the query string. Instead, it can be used control which query string parameters are retained in the URL.',
            docs: 'included-excluded-query-string-parameters');
        $add($advanced, 'Excluded Query String Parameters', 'excludedQueryStringParams', Table::make('excludedQueryStringParams')
            ->columns($parameterColumns)->allowAdd()->allowDelete()->allowReorder(),
            'The query string parameters to exclude (disregard) when caching a URL.', visible: $showParameters,
            info: 'Query string parameters to exclude when caching a URL. This setting does *not* determine which pages are cached based on the query string. Instead, it can be used control which query string parameters are disregarded in the URL.',
            docs: 'included-excluded-query-string-parameters');
        $add($advanced, 'API Key', 'apiKey', Text::make('apiKey'),
            "An API key that can be used to clear, flush, purge, generate, deploy and refresh cache (min. 16 characters).\nSend the key as a key parameter in the POST body or in an `Authorization: Bearer` header. Avoid including the key in the URL, as it may appear in access logs.");

        return Ui::make([$general, $storage, $generation, $purging, $deployment, $advanced]);
    }

    private function showsWelcome(): bool
    {
        $request = request();
        if ($request->route()?->getActionName() === PluginsController::class . '@renderSettingsUi') {
            parse_str((string)parse_url($request->headers->get('referer', ''), PHP_URL_QUERY), $query);

            return ($query['welcome'] ?? null) === '1';
        }

        return $request->query('welcome') === '1';
    }

    private function welcomeBanner(): TemplateContent
    {
        $logo = Html::img($this->plugin->asset('images/putyourlightson-logo.svg'), 'PutYourLightsOn', [
            'class' => 'blitz-welcome-logo',
            'width' => 120,
        ]);
        $icon = Html::img($this->plugin->asset('images/blitz.svg'), '', ['width' => 130, 'height' => 130]);
        $heading = Html::tag('h2', Html::encode(t('Thanks for using Blitz!', category: 'blitz')), ['class' => 'cp-h2']);

        return TemplateContent::make('blitz-welcome', Html::tag('div', $logo . $icon . $heading, [
            'class' => 'blitz-welcome-banner',
        ]))->trusted();
    }

    private function welcomeStep(Tab $tab, int $number, string $title): Group
    {
        $caption = Html::tag('div',
            Html::tag('span', (string)$number, ['class' => 'blitz-welcome-number'])
            . Html::tag('span', Html::encode(t($title, category: 'blitz'))),
            ['class' => 'blitz-welcome-step'],
        );
        $fields = Group::make("blitz-welcome-fields-$number");
        $tab->add(Group::make("blitz-welcome-row-$number", [
            TemplateContent::make("blitz-welcome-step-$number", $caption)->trusted(),
            $fields,
        ]));

        return $fields;
    }

    private function settingsInfoHtml(string $markdown): string
    {
        return Html::tag('div', $this->contentHtml->parseMarkdown($markdown), ['class' => 'grid gap-3']);
    }

    /**
     * @param array<string, string> $labels
     * @param string[] $customTypes
     * @return list<array{value: string, label: string}>
     */
    private function driverOptions(array $labels, array $customTypes, string $selected): array
    {
        foreach ([...$customTypes, $selected] as $type) {
            $labels[$type] ??= class_basename($type);
        }

        $options = [];
        foreach ($labels as $type => $label) {
            $options[] = ['value' => $type, 'label' => t($label, category: 'blitz')];
        }

        return $options;
    }
}
