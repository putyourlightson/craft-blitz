<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Plugin\PluginSettingsUi;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Enums\FieldWidth;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\Nodes\Tab;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiPayload;
use CraftCms\Cms\User\Users;
use PutYourLightsOn\Blitz\Deploy\GitDeployer;
use PutYourLightsOn\Blitz\Generate\LocalGenerator;
use PutYourLightsOn\Blitz\Purge\CloudflarePurger;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\DatabaseStorage;
use PutYourLightsOn\Blitz\Storage\RedisStorage;

require_once __DIR__ . '/CraftTestCase.php';

class SettingsUiTest extends CraftTestCase
{
    public function testSettingsUseTabsAndHalfWidthFields(): void
    {
        config()->set('craft.blitz.ssiEnabled', true);
        $plugin = app(Plugins::class)->getPlugin('blitz');
        self::assertNotNull($plugin);
        $payload = app(PluginSettingsUi::class)->render($plugin);

        self::assertSame(['general', 'storage', 'generation', 'purging', 'deployment', 'advanced'], array_column($payload->nodes, 'uid'));
        foreach ($payload->nodes as $tab) {
            self::assertSame(Tab::class, $tab->type);
            foreach ($tab->children ?? [] as $field) {
                self::assertNotEmpty($field->props['instructions'], $field->props['label']);
            }
        }

        $advanced = $payload->nodes[5]->children;
        self::assertNotNull($advanced);
        foreach (['ssiEnabled', 'esiEnabled', 'onlyCacheLowercaseUris', 'cacheActionRequests'] as $index => $key) {
            self::assertSame(['settings', $key], $advanced[$index]->control?->path);
            self::assertSame(FieldWidth::Half->value, $advanced[$index]->props['width']);
        }
        self::assertSame(ControlMode::ReadOnly, $advanced[0]->control?->mode);
        self::assertSame(['settings', 'queryStringCaching'], $advanced[4]->control?->path);
        self::assertSame(FieldWidth::Full->value, $advanced[4]->props['width']);

        $renderer = app(UiHtmlRenderer::class);
        self::assertSame([
            'General Settings', 'Cache Storage', 'Cache Generation',
            'Reverse Proxy Purging', 'Remote Deployment', 'Advanced Settings',
        ], array_column($renderer->tabMenu($payload), 'label'));
        $html = $renderer->render($payload);
        self::assertStringContainsString('width-50', $html);
        self::assertStringContainsString('The path to your cache folder.', $html);
        self::assertStringContainsString('<code>Authorization: Bearer</code>', $html);

        $caching = $this->field($payload, 'cachingEnabled');
        self::assertArrayNotHasKey('headingSuffix', $caching->props);
        self::assertStringContainsString('Whether caching should be enabled. <craft-info-icon', $caching->props['instructionsHtml']);
        self::assertStringContainsString('class="grid gap-', $caching->props['instructionsHtml']);
        self::assertStringContainsString('Disabling this setting will prevent Blitz from caching any new pages.', $caching->props['instructionsHtml']);
        self::assertStringContainsString('Whether caching should be enabled. <craft-info-icon', $html);
    }

    public function testSettingsSelectsDoNotOfferAnEmptyChoice(): void
    {
        $plugin = app(Plugins::class)->getPlugin('blitz');
        self::assertNotNull($plugin);
        $payload = app(PluginSettingsUi::class)->render($plugin);
        $selects = [];
        foreach ($payload->nodes as $tab) {
            foreach ($tab->children ?? [] as $field) {
                if ($field->control?->type === Choice::class) {
                    $selects[] = $field->control;
                }
            }
        }

        self::assertCount(7, $selects);
        foreach ($selects as $select) {
            self::assertFalse($select->props['placeholder']);
            self::assertContains(
                data_get($payload->values, $select->path),
                array_column($select->props['options'], 'value'),
            );
        }
    }

    public function testChangingDriversRefreshesOptionsAndKeepsValues(): void
    {
        $plugin = app(Plugins::class)->getPlugin('blitz');
        self::assertNotNull($plugin);
        $renderer = app(PluginSettingsUi::class);
        $initial = $renderer->render($plugin);
        self::assertTrue($this->field($initial, 'cacheStorageType')->control?->reactive);
        self::assertArrayNotHasKey('hidden', $this->field($initial, 'cacheStorageSettings.folderPath')->props);
        self::assertTrue($this->field($initial, 'cacheStorageSettings.connection')->props['hidden']);
        self::assertTrue($this->field($initial, 'cachePurgerSettings.apiKey')->props['hidden']);
        self::assertTrue($this->field($initial, 'deployerSettings.commitMessage')->props['hidden']);

        $values = $initial->values['settings'];
        $values['cacheStorageType'] = RedisStorage::class;
        $values['cacheStorageSettings']['folderPath'] = '@webroot/test-cache';
        $values['cachePurgerType'] = CloudflarePurger::class;
        $values['cachePurgerSettings']['authenticationMethod'] = 'apiKey';
        $values['deployerType'] = GitDeployer::class;
        $values['queryStringCaching'] = Settings::QUERY_STRINGS_CACHE_URLS_AS_UNIQUE_PAGES;
        $updated = $renderer->refresh($plugin, $values, ['settings']);

        self::assertTrue($this->field($updated, 'cacheStorageSettings.folderPath')->props['hidden']);
        self::assertArrayNotHasKey('hidden', $this->field($updated, 'cacheStorageSettings.connection')->props);
        self::assertSame('@webroot/test-cache', $updated->values['settings']['cacheStorageSettings']['folderPath']);
        self::assertArrayNotHasKey('hidden', $this->field($updated, 'cachePurgerSettings.apiKey')->props);
        self::assertTrue($this->field($updated, 'cachePurgerSettings.apiToken')->props['hidden']);
        self::assertArrayNotHasKey('hidden', $this->field($updated, 'deployerSettings.commitMessage')->props);
        self::assertArrayNotHasKey('hidden', $this->field($updated, 'includedQueryStringParams')->props);

        $values['cacheStorageType'] = DatabaseStorage::class;
        $database = $renderer->refresh($plugin, $values, ['settings']);
        self::assertTrue($this->field($database, 'cacheStorageSettings.folderPath')->props['hidden']);
        self::assertTrue($this->field($database, 'cacheStorageSettings.connection')->props['hidden']);
        self::assertArrayNotHasKey('hidden', $this->field($database, 'cacheStorageSettings.compressCachedValues')->props);
    }

    public function testBasicAuthFieldsFollowTheHttpGeneratorAndItsToggle(): void
    {
        $plugin = app(Plugins::class)->getPlugin('blitz');
        self::assertNotNull($plugin);
        $renderer = app(PluginSettingsUi::class);
        $initial = $renderer->render($plugin);
        self::assertTrue($this->field($initial, 'cacheGeneratorSettings.useBasicAuth')->control?->reactive);
        self::assertTrue($this->field($initial, 'cacheGeneratorSettings.password')->props['hidden']);

        $values = $initial->values['settings'];
        $values['cacheGeneratorSettings']['useBasicAuth'] = true;
        $http = $renderer->refresh($plugin, $values, ['settings']);
        self::assertArrayNotHasKey('hidden', $this->field($http, 'cacheGeneratorSettings.username')->props);
        self::assertSame('password', $this->field($http, 'cacheGeneratorSettings.password')->control?->props['inputType']);

        $values['cacheGeneratorType'] = LocalGenerator::class;
        $local = $renderer->refresh($plugin, $values, ['settings']);
        self::assertTrue($this->field($local, 'cacheGeneratorSettings.useBasicAuth')->props['hidden']);
        self::assertTrue($this->field($local, 'cacheGeneratorSettings.password')->props['hidden']);
    }

    public function testSavingDriverOptionsPreservesOtherStoredOptions(): void
    {
        $user = app(Users::class)->getUserByUsernameOrEmail('blitz-tests');
        self::assertNotNull($user);
        $this->actingAs($user, Cms::config()->security->getAuthGuard());
        $settings = app(Settings::class);
        $settings->cacheStorageSettings = ['countCachedFiles' => false, 'folderPath' => '@webroot/cache/custom'];
        $projectConfig = app(ProjectConfig::class);
        $path = 'plugins.blitz.settings';
        $original = $projectConfig->get($path);

        try {
            $this->postJson('/admin/settings/plugins/blitz', [
                'settings' => ['cacheStorageSettings' => ['compressCachedValues' => true]],
            ])->assertSuccessful();
            self::assertSame([
                'countCachedFiles' => false,
                'folderPath' => '@webroot/cache/custom',
                'compressCachedValues' => true,
            ], $settings->cacheStorageSettings);
        } finally {
            $projectConfig->set($path, $original);
        }
    }

    private function field(UiPayload $payload, string $path): NodePayload
    {
        $segments = ['settings', ...explode('.', $path)];
        foreach ($payload->nodes as $tab) {
            foreach ($tab->children ?? [] as $field) {
                if ($field->control?->path === $segments) {
                    return $field;
                }
            }
        }

        self::fail("Missing field {$path}");
    }
}
