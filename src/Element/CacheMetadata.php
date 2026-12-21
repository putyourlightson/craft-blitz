<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Element;

use CraftCms\Cms\Cp\Components\Button;
use CraftCms\Cms\Element\Events\ElementMetadataResolving;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Translation\Formatter;
use Illuminate\Support\Facades\Date;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Http\CacheRequest;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\CacheStorage;
use PutYourLightsOn\Blitz\Storage\DummyStorage;
use PutYourLightsOn\Blitz\Storage\PageCache;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

readonly class CacheMetadata
{
    public function __construct(
        private Settings $settings,
        private CacheStorage $storage,
        private CacheRequest $request,
        private PageCache $cache,
    ) {
    }

    public function handle(ElementMetadataResolving $event): void
    {
        $element = $event->element;
        $user = currentUser();
        if ($element->uri === null || !$this->settings->cachingEnabled || $this->storage instanceof DummyStorage
            || !$user?->can('blitz:view-sidebar-panel')
        ) {
            return;
        }

        $siteUri = new SiteUri(['siteId' => $element->siteId, 'uri' => $element->uri]);
        $cached = $this->cache->get($siteUri, compressed: false) !== null;
        if (!$cached) {
            $label = $this->request->isCacheable($siteUri) ? 'Uncached' : 'Not cacheable';
            $event->metadata[t('Blitz cache', category: 'blitz')] = Html::encode(t($label, category: 'blitz'));

            return;
        }

        $record = $this->cache->record($siteUri);
        $expires = isset($record->expiryDate) ? Date::parse($record->expiryDate) : null;
        $entryExpiry = $element instanceof Entry ? $element->getExpiryDate() : null;
        if ($entryExpiry !== null && ($expires === null || $entryExpiry < $expires)) {
            $expires = $entryExpiry;
        }
        $expired = $expires !== null && $expires <= now();
        $status = Html::encode(t($expired ? 'Expired' : 'Cached', category: 'blitz'));
        if ($user->can('blitz:refresh-page')) {
            $status .= ' ' . Button::make()->type('button')->label(t('Refresh', category: 'blitz'))
                ->action([
                    'type' => 'http',
                    'method' => 'POST',
                    'url' => action_url('blitz/cache/refresh-page'),
                    'body' => ['siteId' => $siteUri->siteId, 'uri' => $siteUri->uri],
                ])->toHtml();
        }
        $event->metadata[t('Blitz cache', category: 'blitz')] = $status;
        $formatter = I18N::getFormatter();
        if (isset($record->dateCached)) {
            $event->metadata[t('Cached at', category: 'blitz')] = Html::encode(
                $formatter->asDatetime(Date::parse($record->dateCached), Formatter::FORMAT_WIDTH_SHORT, true),
            );
        }
        if ($expires !== null) {
            $event->metadata[t($expired ? 'Expired at' : 'Expires at', category: 'blitz')] = Html::encode(
                $formatter->asDatetime($expires, Formatter::FORMAT_WIDTH_SHORT, true),
            );
        }
    }
}
