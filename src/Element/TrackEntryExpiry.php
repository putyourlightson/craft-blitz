<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Element;

use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Entry\Elements\Entry;
use Illuminate\Support\Facades\DB;
use PutYourLightsOn\Blitz\Queue\ElementExpiryDates;
use PutYourLightsOn\Blitz\Settings;

readonly class TrackEntryExpiry
{
    public function __construct(private Settings $settings)
    {
    }

    public function handle(ElementSaved $event): void
    {
        $entry = $event->element;
        if ($entry instanceof Entry && $this->settings->refreshCacheEnabled) {
            DB::afterCommit(fn() => app(ElementExpiryDates::class)->save($entry));
        }
    }
}
