<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Element;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Element\Queries\Events\ElementsHydrated;
use PutYourLightsOn\Blitz\Http\Middleware\ReadPageCache;

readonly class TrackHydratedElements
{
    public function __construct(private CacheDependencyCollector $dependencies)
    {
    }

    public function handle(ElementsHydrated $event): void
    {
        if (!request()->attributes->has(ReadPageCache::URI_ATTRIBUTE) || !$this->dependencies->isCollecting()) {
            return;
        }

        $this->dependencies->addTags(array_values(array_unique(array_map(
            fn($element) => 'element::' . $element->id,
            $event->elements,
        ))));
    }
}
