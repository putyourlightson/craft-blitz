<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Element;

use CraftCms\Cms\Asset\Enums\AssetFileChange;
use CraftCms\Cms\Asset\Events\AssetFileChanged;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Image\Events\AssetTransformsInvalidated;
use CraftCms\Cms\Image\Events\AssetTransformsInvalidating;
use CraftCms\Cms\Image\ImageTransformer;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\DB;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Queue\SiteUris;
use PutYourLightsOn\Blitz\Settings;
use WeakMap;

#[Scoped]
class PurgeAssetFiles
{
    private WeakMap $transformUrls;

    public function __construct(private readonly Settings $settings, private readonly SiteUris $uris)
    {
        $this->transformUrls = new WeakMap();
    }

    public function handle(AssetFileChanged $event): void
    {
        if (!$this->enabled()) {
            return;
        }

        $urls = $event->urls();
        if ($event->change !== AssetFileChange::Deleted && ($url = $event->asset->getUrl()) !== null) {
            $urls[] = $url;
        }
        $this->purge($urls);
    }

    public function transformsInvalidating(AssetTransformsInvalidating $event): void
    {
        unset($this->transformUrls[$event->asset]);
        if (!$this->enabled() || !$event->asset->id) {
            return;
        }

        $asset = $event->asset;
        $indexes = DB::table(Table::IMAGETRANSFORMINDEX)->where(['assetId' => $asset->id, 'fileExists' => true])
            ->get(['filename', 'transformString']);
        if ($indexes->isEmpty() || ($folder = app(ImageTransformer::class)->getTransformFolderUrl($asset->getVolume(), $asset->folderPath)) === null) {
            return;
        }

        // Capture generated paths before Craft removes the indexes. Resolving the transform URLs
        // through the usual template API here could enqueue new transforms during invalidation.
        $original = $asset->getFilename();
        $this->transformUrls[$asset] = $indexes->map(function(object $index) use ($asset, $folder, $original): string {
            $path = $index->transformString;
            $filename = $index->filename ?: $original;
            if ($filename !== $original) {
                $path .= '/' . $asset->id;
            }

            return rtrim($folder, '/') . '/' . $path . '/' . rawurlencode($filename);
        })->all();
    }

    public function transformsInvalidated(AssetTransformsInvalidated $event): void
    {
        $urls = $this->transformUrls[$event->asset] ?? [];
        unset($this->transformUrls[$event->asset]);
        if ($urls !== []) {
            DB::afterCommit(fn() => $this->purge($urls));
        }
    }

    private function enabled(): bool
    {
        return $this->settings->refreshCacheEnabled && $this->settings->shouldPurgeAssetImages();
    }

    /** @param list<string> $urls */
    private function purge(array $urls): void
    {
        if ($urls !== []) {
            app(RefreshPages::class)->purge($this->uris->fromUrls(array_values(array_unique($urls))));
        }
    }
}
