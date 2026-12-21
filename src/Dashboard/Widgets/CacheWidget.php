<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Dashboard\Widgets;

use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use Override;
use PutYourLightsOn\Blitz\Utility\Utilities\CacheUtility;

class CacheWidget extends Widget
{
    #[Override]
    public static function displayName(): string
    {
        return CacheUtility::displayName();
    }

    #[Override]
    public static function icon(): ?string
    {
        return CacheUtility::icon();
    }

    #[Override]
    public function component(): ?string
    {
        return 'craft:html-widget';
    }

    #[Override]
    public function props(): array
    {
        $ui = CacheUtility::actionUi(['refresh-urls', 'refresh-site', 'refresh']);

        return ['html' => app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve($ui, new UiContext()))];
    }

    #[Override]
    public static function maxColspan(): ?int
    {
        return 1;
    }

    #[Override]
    protected static function allowMultipleInstances(): bool
    {
        return false;
    }
}
