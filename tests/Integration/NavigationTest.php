<?php

/**
 * Tests that pages with menus served from the Navigation plugin's cache are tagged and refreshed.
 */

use craft\web\View;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\drivers\integrations\NavigationIntegration;
use putyourlightson\blitz\services\RefreshCacheService;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\Navigation;
use verbb\navigation\services\Menus;

beforeEach(function() {
    if (!integrationIsActive(NavigationIntegration::class)) {
        $this->markTestSkipped('Navigation integration not found in active integrations.');
    }

    $this->originalRefreshCache = Blitz::$plugin->refreshCache;
    $this->originalMenus = Navigation::$plugin->getMenus();
    Blitz::$plugin->set('refreshCache', Mockery::mock(RefreshCacheService::class . '[refreshCacheTags]'));
    Blitz::$plugin->refreshCache->reset();
    Blitz::$plugin->generateCache->reset();
});

afterEach(function() {
    if (isset($this->originalRefreshCache, $this->originalMenus)) {
        Blitz::$plugin->set('refreshCache', $this->originalRefreshCache);
        Navigation::$plugin->set('menus', $this->originalMenus);
    }
});

function mockMenu(string $propagationMethod): void
{
    $menus = Mockery::mock(Menus::class . '[getMenuByUid]');
    $menus->shouldReceive('getMenuByUid')->andReturn(new MenuSettings(['propagationMethod' => $propagationMethod]));
    Navigation::$plugin->set('menus', $menus);
}

test('Menu tags collected while rendering a page are added to the page', function() {
    $view = Craft::$app->getView();
    $template = 'page';
    $variables = [];
    $templateMode = View::TEMPLATE_MODE_SITE;
    $output = '';

    $view->beforeRenderPageTemplate($template, $variables, $templateMode);
    Craft::$app->getElements()->collectCacheTags(['element::1', 'navigation:menu:abc:site:1']);
    $view->afterRenderPageTemplate($template, $variables, $templateMode, $output);

    expect(Blitz::$plugin->generateCache->options->tags)
        ->toContain('navigation:menu:abc:site:1')
        ->not->toContain('element::1');
});

test('Invalidating a menu on one site refreshes the menu on all sites if its nodes propagate', function() {
    mockMenu(MenuSettings::PROPAGATION_METHOD_ALL);
    Blitz::$plugin->refreshCache->shouldReceive('refreshCacheTags')
        ->once()
        ->withArgs(fn(array $tags) => in_array('navigation:menu:abc', $tags));

    Navigation::$plugin->getNavigationCache()->invalidateMenuSite('abc', 1);
});

test('Invalidating a menu on one site refreshes the menu on that site only if its nodes don’t propagate', function() {
    mockMenu(MenuSettings::PROPAGATION_METHOD_NONE);
    Blitz::$plugin->refreshCache->shouldReceive('refreshCacheTags')
        ->once()
        ->with(['navigation:menu:abc:site:1']);

    Navigation::$plugin->getNavigationCache()->invalidateMenuSite('abc', 1);
});

test('Invalidating a menu refreshes the menu on all sites', function() {
    Blitz::$plugin->refreshCache->shouldReceive('refreshCacheTags')
        ->once()
        ->withArgs(fn(array $tags) => in_array('navigation:menu:abc', $tags));

    Navigation::$plugin->getNavigationCache()->invalidateMenu('abc');
});
