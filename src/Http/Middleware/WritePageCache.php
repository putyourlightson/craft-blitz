<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\CacheControlInspector;
use CraftCms\Cms\Http\ResponseCacheability;
use Illuminate\Http\Request;
use PutYourLightsOn\Blitz\Data\CacheOptions;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Element\QueryDependencies;
use PutYourLightsOn\Blitz\Events\PageCached;
use PutYourLightsOn\Blitz\Events\PageCaching;
use PutYourLightsOn\Blitz\Http\PageCacheHeaders;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\Includes;
use PutYourLightsOn\Blitz\Storage\PageCache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

readonly class WritePageCache
{
    public function __construct(
        private Settings $settings,
        private CacheOptions $options,
        private ResponseCacheability $cacheability,
        private PageCache $cache,
        private QueryDependencies $queries,
        private PageCacheHeaders $pageHeaders,
    ) {
    }

    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);
        if (!$response instanceof Response) {
            return $response;
        }

        $siteUri = $request->attributes->get(ReadPageCache::URI_ATTRIBUTE);
        if (!$siteUri instanceof SiteUri || !$this->options->cachingEnabled) {
            return $this->fallback($request, $response);
        }

        $body = $response->getContent();
        $type = $response->headers->get('Content-Type', 'text/html');
        if ($body === false
            || $response->getStatusCode() !== 200
            || $response->headers->getCookies() !== []
            || array_diff(array_map('strtolower', $response->getVary()), ['accept-encoding']) !== []
            || (!$this->settings->cacheNonHtmlResponses && !str_starts_with($type, 'text/html'))
        ) {
            return $this->fallback($request, $response);
        }

        // Only apply Blitz’s default to responses that haven’t set a cache policy.
        $addPolicy = !CacheControlInspector::isSet($response->headers) && !$response->headers->has('Expires');
        if ($addPolicy) {
            $response->headers->set('Cache-Control', $this->settings->cacheControlHeader);
        }

        if (!$this->cacheability->isCacheable($response)) {
            return $this->fallback($request, $response, $addPolicy);
        }

        $expiry = $this->options->expiryDate;
        $dependencyExpiry = $this->cacheability->getExpiryDate();
        if ($dependencyExpiry !== null && ($expiry === null || $dependencyExpiry < $expiry)) {
            $expiry = $dependencyExpiry;
        }
        $duration = $this->options->getCacheDuration();
        if ($expiry !== null) {
            $remaining = $expiry->getTimestamp() - now()->getTimestamp();
            if ($remaining <= 0) {
                return $this->fallback($request, $response, $addPolicy);
            }
            $duration = $duration === null ? $remaining : min($duration, $remaining);
        } elseif ($duration !== null) {
            $expiry = now()->addSeconds($duration);
        }

        $tags = is_array($this->options->tags) ? $this->options->tags : explode(',', $this->options->tags ?? '');
        $tags = array_values(array_filter(array_map('trim', $tags)));
        [$dependencyTags, $trackedQueries] = $this->queries->resolve($this->cacheability->getTags());
        foreach ($dependencyTags as $tag) {
            if (preg_match('/^element::\d+$/D', $tag) ? $this->options->trackElements : (
                !str_starts_with($tag, 'element::') || $this->options->trackElementQueries
            )) {
                $tags[] = $tag;
            }
        }
        event($event = new PageCaching($siteUri, $body, $tags, $expiry, $duration));
        if (!$event->isValid) {
            return $this->fallback($request, $response, $addPolicy);
        }

        $output = $event->output;
        $comments = $this->options->outputComments ?? $this->settings->outputComments;
        $isInclude = str_starts_with($event->siteUri->uri, Includes::CACHED_PREFIX);
        if (!$isInclude && str_starts_with($type, 'text/html')
            && ($comments === true || $comments === Settings::OUTPUT_COMMENTS_CACHED)
        ) {
            $output .= '<!-- Cached by Blitz on ' . now()->toAtomString() . ' -->';
        }
        try {
            $this->cache->save(
                $event->siteUri,
                $output,
                $event->tags,
                $event->expiry,
                $event->duration,
                $trackedQueries,
                $event->siteUri->isPaginated() ? null : $this->options->paginate,
                !$isInclude && !array_any($event->tags, fn(string $tag) => str_starts_with($tag, Includes::TAG_PREFIX)),
            );
        } catch (Throwable $exception) {
            report($exception);
            return $this->fallback($request, $response, $addPolicy);
        }
        $response->setContent($output);
        if ($this->settings->sendPoweredByHeader) {
            $response->headers->set('X-Powered-By', 'Blitz');
        }
        $this->pageHeaders->apply($response->headers, $event->siteUri);
        event(new PageCached($event->siteUri));

        return $response;
    }

    private function fallback(Request $request, Response $response, bool $removeBlitzPolicy = false): Response
    {
        if ($removeBlitzPolicy) {
            $response->headers->remove('Cache-Control');
        }
        if ($request->isSiteRequest()
            && $this->settings->defaultCacheControlHeader !== null
            && !CacheControlInspector::isSet($response->headers)
            && !$response->headers->has('Expires')
        ) {
            $response->headers->set('Cache-Control', $this->settings->defaultCacheControlHeader);
        }

        return $response;
    }
}
