<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Http;

use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Purge\CachePurger;
use PutYourLightsOn\Blitz\Purge\CloudflarePurger;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\Includes;
use PutYourLightsOn\Blitz\Storage\PageCache;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

readonly class PageCacheHeaders
{
    public function __construct(private Settings $settings, private PageCache $cache)
    {
    }

    public function apply(ResponseHeaderBag $headers, SiteUri $siteUri): void
    {
        if ($this->settings->esiEnabled && !str_starts_with($siteUri->uri, Includes::CACHED_PREFIX)) {
            $headers->set('Surrogate-Control', 'content="ESI/1.0"', replace: false);
        }

        if (!is_a($this->settings->cachePurgerType, CloudflarePurger::class, true)) {
            return;
        }

        /** @var CloudflarePurger $purger */
        $purger = app(CachePurger::class);
        $tags = $this->cache->publicTags($siteUri);
        $siteTag = $purger->purgeBySiteTag ? $purger->siteCacheTag((int)$siteUri->siteId) : null;
        if ($siteTag !== null) {
            $tags[] = $siteTag;
        }
        $tags = array_filter($tags, static fn(string $tag) => !str_contains($tag, ',')
            && preg_match('/^[\x21-\x7E]+$/D', $tag) === 1);
        if ($tags !== []) {
            $headers->set('Cache-Tag', implode(',', array_unique($tags)), replace: false);
        }
    }
}
