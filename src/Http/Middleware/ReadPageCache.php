<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Http\Middleware;

use Closure;
use CraftCms\Cms\Cache\CacheDependencyCollector;
use Illuminate\Http\Request;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Events\SiteUriResolving;
use PutYourLightsOn\Blitz\Http\CacheRequest;
use PutYourLightsOn\Blitz\Http\GenerationRequest;
use PutYourLightsOn\Blitz\Http\PageCacheHeaders;
use PutYourLightsOn\Blitz\Http\PageContentType;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\PageCache;
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

readonly class ReadPageCache
{
    public const string URI_ATTRIBUTE = 'blitz.siteUri';

    public function __construct(
        private Settings $settings,
        private CacheRequest $cacheRequest,
        private PageCache $cache,
        private RefreshPages $refresh,
        private CacheDependencyCollector $dependencies,
        private PageCacheHeaders $pageHeaders,
    ) {
    }

    public function handle(Request $request, Closure $next): mixed
    {
        $siteUri = $this->cacheRequest->resolve($request);
        if ($siteUri !== null) {
            event($event = new SiteUriResolving($request, $siteUri));
            $siteUri = $event->siteUri;
        }
        if ($siteUri === null) {
            return $next($request);
        }

        if (GenerationRequest::matches($request)) {
            return $this->render($request, $next, $siteUri);
        }

        $accept = AcceptHeader::fromString($request->headers->get('Accept-Encoding', ''));
        $gzip = ($accept->get('gzip')?->getQuality() ?? 0) > 0;
        try {
            $body = $gzip ? $this->cache->get($siteUri, compressed: true) : null;
            $encoded = $body !== null;
            $body ??= $this->cache->get($siteUri, compressed: false);
        } catch (Throwable $exception) {
            report($exception);

            return $next($request);
        }

        if ($body === null) {
            return $this->render($request, $next, $siteUri);
        }

        $type = PageContentType::forUri($siteUri->uri);
        $comments = $this->settings->outputComments;
        if (!$encoded && !$request->routeIs('blitz.include.cached') && str_starts_with($type, 'text/html')
            && ($comments === true || $comments === Settings::OUTPUT_COMMENTS_SERVED)
        ) {
            $body .= '<!-- Served by Blitz on ' . now()->toAtomString() . ' -->';
        }

        $headers = [
            'Cache-Control' => $this->settings->cacheControlHeader,
            'Content-Type' => $type,
            'Vary' => 'Accept-Encoding',
        ];
        if ($encoded) {
            $headers['Content-Encoding'] = 'gzip';
        }
        if ($this->settings->sendPoweredByHeader) {
            $headers['X-Powered-By'] = 'Blitz';
        }
        if ($this->settings->refreshExpiredCacheAfterVisit && $this->cache->isExpired($siteUri)) {
            $headers['Cache-Control'] = $this->settings->cacheControlHeaderExpired;
            app()->terminating(fn() => $this->refresh->refresh([$siteUri], forceGenerate: !$this->settings->shouldClearOnRefresh()));
        }

        $response = new Response($body, 200, $headers);
        $this->pageHeaders->apply($response->headers, $siteUri);

        return $response;
    }

    private function render(Request $request, Closure $next, SiteUri $siteUri): mixed
    {
        $request->attributes->set(self::URI_ATTRIBUTE, $siteUri);
        if (!$this->settings->cachingEnabled) {
            return $next($request);
        }

        // Track entries that will enter or leave cached query results without a save.
        $dependencies = $this->dependencies->start(withNextStatusChange: true);
        try {
            return $next($request);
        } finally {
            $this->dependencies->stop($dependencies);
        }
    }
}
