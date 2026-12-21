<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Element;

use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Events\ElementDeleting;
use CraftCms\Cms\Element\Events\ElementPersisted;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Events\ElementSlugAndUriUpdated;
use CraftCms\Cms\Element\Events\ElementSlugAndUriUpdating;
use CraftCms\Cms\Entry\Elements\Entry;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\DB;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Queue\SiteUris;
use PutYourLightsOn\Blitz\Settings;
use WeakMap;

#[Scoped]
class RefreshElements
{
    private WeakMap $saves;
    private WeakMap $deletions;
    private WeakMap $previousUris;
    private WeakMap $previousSlugs;

    public function __construct(
        private readonly Settings $settings,
        private readonly TrackedQueries $queries,
        private readonly SiteUris $uris,
        private readonly RefreshStructures $structures,
    ) {
        $this->saves = new WeakMap();
        $this->deletions = new WeakMap();
        $this->previousUris = new WeakMap();
        $this->previousSlugs = new WeakMap();
    }

    public function saving(ElementSaving $event): void
    {
        $element = $event->element;
        if (!$this->shouldTrack($element) || $element->propagating) {
            return;
        }

        $this->saves[$element] = [
            'previous' => $event->isNew ? [] : $this->siteVariants($element),
            'new' => $event->isNew,
            'persisted' => false,
        ];
    }

    public function persisted(ElementPersisted $event): void
    {
        if (isset($this->saves[$event->element])) {
            $this->saves[$event->element]['persisted'] = true;
            DB::afterRollBack(function() use ($event): void {
                unset($this->saves[$event->element]);
            });
        }
    }

    public function deleting(ElementDeleting $event): void
    {
        if ($this->shouldTrack($event->element)) {
            $this->deletions[$event->element] = $this->siteVariants($event->element);
        }
    }

    public function uriUpdating(ElementSlugAndUriUpdating $event): void
    {
        if ($this->shouldTrack($event->element)) {
            $previous = DB::table(Table::ELEMENTS_SITES)
                ->where(['elementId' => $event->element->id, 'siteId' => $event->element->siteId])
                ->first(['slug', 'uri']);
            if ($previous !== null) {
                $this->previousSlugs[$event->element] = $previous->slug;
            }
        }
    }

    public function uriUpdated(ElementSlugAndUriUpdated $event): void
    {
        $element = $event->element;
        if (!$this->shouldTrack($element)) {
            return;
        }
        if ($event->oldUri !== null && $event->oldUri !== $element->uri) {
            $this->previousUris[$element] = new SiteUri(['siteId' => $element->siteId, 'uri' => $event->oldUri]);
        } elseif ($event->oldUri === $element->uri
            && $this->previousSlugs->offsetExists($element)
            && $this->previousSlugs[$element] === $element->slug
        ) {
            // The native URI job can revisit a descendant whose URI is already current.
            $this->previousUris[$element] = false;
        }
        unset($this->previousSlugs[$element]);
    }

    public function handle(CacheTagsInvalidated $event): void
    {
        if (!$this->settings->refreshCacheEnabled || $this->structures->handles($event)) {
            return;
        }

        $element = $event->element;
        if ($element === null) {
            DB::afterCommit(fn() => app(RefreshPages::class)->tags($event->tags));

            return;
        }
        if (!$this->shouldTrack($element)) {
            return;
        }

        $previousUri = $this->previousUris[$element] ?? null;
        unset($this->previousUris[$element]);
        if ($previousUri === false) {
            return;
        }
        $save = $this->saves[$element] ?? null;
        if ($save !== null && !$save['persisted']) {
            $save = null;
        }
        if ($save !== null) {
            unset($this->saves[$element]);
        }

        $previousUris = $previousUri === null ? [] : [$previousUri];
        $currentUris = [];
        if ($element->dateDeleted !== null && isset($this->deletions[$element])) {
            foreach ($this->deletions[$element] as $siteId => $variant) {
                if ($variant['uri'] !== null) {
                    $previousUris[] = new SiteUri(['siteId' => $siteId, 'uri' => $variant['uri']]);
                }
            }
            unset($this->deletions[$element]);
        }
        if ($save !== null) {
            $current = $this->siteVariants($element);
            if (!$this->saveNeedsRefresh($element, $save['previous'], $current, $save['new'])) {
                return;
            }

            foreach ($save['previous'] as $siteId => $previous) {
                if ($previous['uri'] !== null && $previous['uri'] !== ($current[$siteId]['uri'] ?? null)) {
                    $previousUris[] = new SiteUri(['siteId' => $siteId, 'uri' => $previous['uri']]);
                }
            }
            foreach ($current as $siteId => $variant) {
                if ($variant['uri'] !== null) {
                    $currentUris[] = new SiteUri(['siteId' => $siteId, 'uri' => $variant['uri']]);
                }
            }
        } elseif ($previousUri !== null && $element->uri !== null) {
            $currentUris[] = new SiteUri(['siteId' => $element->siteId, 'uri' => $element->uri]);
        }

        DB::afterCommit(function() use ($element, $event, $currentUris, $previousUris): void {
            // Craft emits a single invalidation for a save that may have propagated to other sites.
            $affected = $this->queries->affectedUris($element, $event->tags, includeLocalized: true);
            $retired = array_merge(...array_map($this->uris->retired(...), $previousUris));
            $unique = [];
            foreach ([...$affected, ...$currentUris] as $uri) {
                $unique[$uri->siteId . ':' . $uri->uri] = $uri;
            }
            app(RefreshPages::class)->refresh(array_values($unique), retiredUris: $retired);
        });
    }

    private function shouldTrack(ElementInterface $element): bool
    {
        return $this->settings->refreshCacheEnabled
            && !ElementHelper::isDraftOrRevision($element)
            && !in_array($element::class, $this->settings->nonCacheableElementTypes, true);
    }

    private function saveNeedsRefresh(ElementInterface $element, array $previous, array $current, bool $new): bool
    {
        $availability = array_column($current, 'available', 'siteId');
        $statusChanged = array_any(
            $previous,
            fn(array $variant, int $siteId) => $variant['available'] !== ($availability[$siteId] ?? false),
        );
        $hasLiveVariant = in_array(true, $availability, true);
        if (!$statusChanged && !$hasLiveVariant && !$this->settings->refreshCacheWhenElementSavedNotLive) {
            return false;
        }

        return $new
            || $this->settings->refreshCacheWhenElementSavedUnchanged
            || $previous !== $current
            || !ElementHelper::shouldTrackChanges($element)
            || $element->getDirtyAttributes() !== []
            || $element->getDirtyFields() !== [];
    }

    private function siteVariants(ElementInterface $element): array
    {
        $query = DB::table(Table::ELEMENTS_SITES . ' as site')
            ->join(Table::ELEMENTS . ' as element', 'element.id', '=', 'site.elementId')
            ->where('site.elementId', $element->id)
            ->orderBy('site.siteId')
            ->select([
                'site.siteId', 'site.slug', 'site.uri', 'site.title',
                'site.enabled as siteEnabled', 'element.enabled', 'element.archived',
            ]);

        if ($element instanceof Entry) {
            $query->join(Table::ENTRIES . ' as entry', 'entry.id', '=', 'element.id')
                ->addSelect(['entry.postDate', 'entry.expiryDate']);
        }

        return $query->get()->mapWithKeys(function(object $row) {
            $variant = (array)$row;
            $variant['available'] = $row->enabled && $row->siteEnabled && !$row->archived;

            return [(int)$row->siteId => $variant];
        })->all();
    }
}
