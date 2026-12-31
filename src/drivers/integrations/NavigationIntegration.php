<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\drivers\integrations;

use Craft;
use craft\events\TemplateEvent;
use craft\web\View;
use putyourlightson\blitz\Blitz;
use verbb\navigation\events\NavigationCacheInvalidationEvent;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\Navigation;
use verbb\navigation\services\NavigationCache;
use yii\base\Event;

/**
 * Navigation 4 serves menus from its own cache without executing an element query,
 * so pages rendered from that cache are linked to their menus using cache tags.
 */
class NavigationIntegration extends BaseIntegration
{
    /**
     * @inheritdoc
     */
    public static function getRequiredPlugins(): array
    {
        // Navigation registers the tags of menus that come from its own cache as of version 4.3.0.
        return [
            ['handle' => 'navigation', 'version' => '4.3.0'],
        ];
    }

    /**
     * @inheritdoc
     */
    public static function registerEvents(): void
    {
        // Collect cache info while a page renders, since that is when Navigation registers the tags of the menus it outputs.
        Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE,
            function(TemplateEvent $event) {
                if ($event->templateMode === View::TEMPLATE_MODE_SITE) {
                    Craft::$app->getElements()->startCollectingCacheInfo();
                }
            }
        );

        Event::on(View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE,
            function(TemplateEvent $event) {
                if ($event->templateMode === View::TEMPLATE_MODE_SITE) {
                    [$dependency] = Craft::$app->getElements()->stopCollectingCacheInfo();
                    $tags = self::getNavigationTags($dependency->tags ?? []);

                    if (!empty($tags)) {
                        Blitz::$plugin->generateCache->options->addTags($tags);
                    }
                }
            }
        );

        Event::on(NavigationCache::class, NavigationCache::EVENT_INVALIDATE,
            function(NavigationCacheInvalidationEvent $event) {
                $tags = self::getTagsToRefresh($event);

                if (!empty($tags)) {
                    Blitz::$plugin->refreshCache->refreshCacheTags($tags);
                }
            }
        );
    }

    /**
     * Returns the tags to refresh when Navigation invalidates its cache.
     *
     * @return string[]
     */
    private static function getTagsToRefresh(NavigationCacheInvalidationEvent $event): array
    {
        if ($event->menuUid !== null && $event->siteId !== null) {
            $menu = Navigation::$plugin->getMenus()->getMenuByUid($event->menuUid);

            // Moving a node only reports one site, even though its position is shared by all sites it propagates to. So only limit the refresh to that site if the menu’s nodes don’t propagate.
            if ($menu?->propagationMethod === MenuSettings::PROPAGATION_METHOD_NONE) {
                return [Navigation::$plugin->getNavigationCache()->menuSiteTag($event->menuUid, $event->siteId)];
            }
        }

        return self::getNavigationTags($event->tags);
    }

    /**
     * Returns the tags that belong to the Navigation plugin.
     *
     * @param string[] $tags
     * @return string[]
     */
    private static function getNavigationTags(array $tags): array
    {
        return array_values(preg_grep('/^navigation(:|$)/', $tags));
    }
}
