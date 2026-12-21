<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Element;

use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Events\ElementMovedInStructure;
use CraftCms\Cms\Structure\Events\ElementUpdated;
use CraftCms\Cms\Structure\Events\StructureElementUpdating;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\DB;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Settings;
use WeakMap;

#[Scoped]
class RefreshStructures
{
    private WeakMap $updates;

    public function __construct(private readonly Settings $settings, private readonly TrackedQueries $queries)
    {
        $this->updates = new WeakMap();
    }

    public function updating(StructureElementUpdating $event): void
    {
        if ($this->settings->refreshCacheEnabled) {
            $element = $event->element;
            $this->updates[$element] = ['position' => [$element->root, $element->lft, $element->level], 'moved' => false];
        }
    }

    public function moved(ElementMovedInStructure $event): void
    {
        if (isset($this->updates[$event->element])) {
            $this->updates[$event->element]['moved'] = true;
            DB::afterRollBack(function() use ($event): void {
                unset($this->updates[$event->element]);
            });
        }
    }

    public function handles(CacheTagsInvalidated $event): bool
    {
        if ($event->element !== null) {
            return $this->updates[$event->element]['moved'] ?? false;
        }

        foreach ($this->updates as $element => $update) {
            if ($update['moved'] && $event->tags === ['element::' . $element::class]) {
                return true;
            }
        }

        return false;
    }

    public function updated(ElementUpdated $event): void
    {
        $element = $event->element;
        $update = $this->updates[$element] ?? null;
        unset($this->updates[$element]);

        if ($update === null
            || !$this->settings->refreshCacheWhenElementMovedInStructure
            || ElementHelper::isDraftOrRevision($element)
            || in_array($element::class, $this->settings->nonCacheableElementTypes, true)
            || $update['position'] === [$element->root, $element->lft, $element->level]
        ) {
            return;
        }

        // Craft emits both element and element-type invalidations for a move.
        // Refresh the affected pages together after the structure write commits.
        DB::afterCommit(function() use ($element): void {
            $tags = ['element::' . $element->id, 'element::' . $element::class];
            app(RefreshPages::class)->refresh($this->queries->affectedUris($element, $tags, includeLocalized: true));
        });
    }
}
