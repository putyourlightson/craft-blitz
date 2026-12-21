<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Events\ElementMetadataResolving;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\User\Users;
use PutYourLightsOn\Blitz\Dashboard\Widgets\CacheWidget;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Deploy\GitDeployer;
use PutYourLightsOn\Blitz\Purge\CloudflarePurger;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\PageCache;
use PutYourLightsOn\Blitz\Utility\Utilities\CacheUtility;

require_once __DIR__ . '/CraftTestCase.php';

class CacheUtilityTest extends CraftTestCase
{
    public function testWidgetRendersSpacedRefreshFormsWithPrimarySubmitButtons(): void
    {
        $user = app(Users::class)->getUserByUsernameOrEmail('blitz-tests');
        self::assertNotNull($user);
        $this->actingAs($user, Cms::config()->security->getAuthGuard());

        $html = (new CacheWidget())->props()['html'];

        self::assertStringContainsString('--ui-layout-gap: var(--c-spacing-md)', $html);
        self::assertStringContainsString('name="refresh-urls[urls]"', $html);
        self::assertStringContainsString('/actions/blitz/cache/refresh-urls', $html);
        self::assertMatchesRegularExpression(
            '/<craft-button\b(?=[^>]*type="submit")(?=[^>]*variant="primary")(?=[^>]*class="[^"]*w-full")[^>]*>Refresh cached URLs<\/craft-button>/',
            $html,
        );
    }

    public function testMainActionsAreVisibleAndScopedActionsAreGroupedUnderClosedDisclosures(): void
    {
        $user = app(Users::class)->getUserByUsernameOrEmail('blitz-tests');
        self::assertNotNull($user);
        $this->actingAs($user, Cms::config()->security->getAuthGuard());
        app(Settings::class)->cachePurgerType = CloudflarePurger::class;
        app(Settings::class)->deployerType = GitDeployer::class;
        app(PageCache::class)->save(
            new SiteUri(['siteId' => app(Sites::class)->getPrimarySite()->id, 'uri' => 'utility-tag-fixture']),
            'Page',
            ['utility-tag'],
            null,
            null,
        );

        $html = CacheUtility::contentHtml();

        self::assertStringNotContainsString('<table', $html);
        self::assertStringNotContainsString('Blitz Actions', $html);
        self::assertStringContainsString('data-ui-node="blitz-separator-generate"', $html);
        self::assertStringContainsString('data-ui-node="blitz-separator-refresh"', $html);
        self::assertStringContainsString('Deletes all cache records from the database.', $html);
        self::assertStringContainsString('Refreshes pages that have expired since they were cached.', $html);
        self::assertMatchesRegularExpression('/<craft-disclosure\b(?=[^>]*data-ui-node="blitz-generate-options")(?![^>]*\bopen\b)[^>]*>/',
            $html);
        self::assertMatchesRegularExpression('/<craft-disclosure\b(?=[^>]*data-ui-node="blitz-refresh-options")(?![^>]*\bopen\b)[^>]*>/',
            $html);
        self::assertLessThan(strpos($html, 'blitz-generate-options'), strpos($html, 'data-ui-node="blitz-generate"'));
        self::assertLessThan(strpos($html, 'blitz-refresh-options'), strpos($html, 'data-ui-node="blitz-refresh"'));
        self::assertMatchesRegularExpression(
            '/<craft-disclosure[^>]*data-ui-node="blitz-refresh-options"[^>]*>.*?data-ui-node="blitz-refresh-expired".*?<hr.*?<\/craft-disclosure>/s',
            $html,
        );
        self::assertStringContainsString('name="generate-urls[urls]"', $html);
        self::assertStringContainsString('name="refresh-urls[urls]"', $html);
        self::assertStringContainsString('utility-tag', $html);
        self::assertStringContainsString('data-ui-node="blitz-purge"', $html);
        self::assertStringContainsString('data-ui-node="blitz-deploy"', $html);
    }

    public function testElementMetadataShowsCacheStateAndRefreshForAnAuthorizedUser(): void
    {
        $user = app(Users::class)->getUserByUsernameOrEmail('blitz-tests');
        self::assertNotNull($user);
        $siteId = app(Sites::class)->getPrimarySite()->id;
        $uri = 'sidebar-cache-fixture';
        $entry = new Entry(['siteId' => $siteId, 'uri' => $uri]);
        app(Settings::class)->cachingEnabled = true;
        app(PageCache::class)->save(new SiteUri(['siteId' => $siteId, 'uri' => $uri]), 'Page', [], now()->subMinute(), null);

        event($anonymous = new ElementMetadataResolving($entry));
        self::assertSame([], $anonymous->metadata);

        $this->actingAs($user, Cms::config()->security->getAuthGuard());
        event($expired = new ElementMetadataResolving($entry));
        self::assertStringContainsString('Expired', $expired->metadata['Blitz cache']);
        self::assertStringContainsString('blitz/cache/refresh-page', $expired->metadata['Blitz cache']);
        self::assertStringContainsString($uri, $expired->metadata['Blitz cache']);
        self::assertArrayHasKey('Cached at', $expired->metadata);
        self::assertArrayHasKey('Expired at', $expired->metadata);
    }
}
