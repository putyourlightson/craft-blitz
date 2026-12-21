<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Http;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Site\Sites;
use Illuminate\Http\Request;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Generate\CacheGenerator;
use PutYourLightsOn\Blitz\Generate\HttpGenerator;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\Includes;

readonly class CacheRequest
{
    public function __construct(
        private Settings $settings,
        private Sites $sites,
        private Includes $includes,
    ) {
    }

    public function resolve(Request $request): ?SiteUri
    {
        $routing = Cms::config()->routing;
        if (!$request->isMethod('GET')
            || !$request->isSiteRequest()
            || ($request->isActionRequest() && !$this->settings->cacheActionRequests)
            || $request->getHadToken()
            || $request->getHadSiteToken()
            || $request->query->has($routing->tokenParam)
            || $request->query->has($routing->siteToken)
            || $request->isPreview()
            || $request->headers->has('X-Craft-Authorization')
            || $request->user() !== null
            || !empty($request->input('no-cache'))
        ) {
            return null;
        }

        $authorization = $request->headers->get('Authorization');
        if ($authorization !== null && !$this->isBasicAuthGeneration($request, $authorization)) {
            return null;
        }

        $site = $this->sites->getCurrentSite();
        if ($request->routeIs('blitz.include.dynamic')) {
            return null;
        }
        if ($request->routeIs('blitz.include.cached')) {
            $index = (string)$request->route('index');
            if ($this->includes->find($index, $site->id) === null) {
                return null;
            }
            $path = Includes::CACHED_PREFIX . $index;

            return new SiteUri([
                'siteId' => $site->id,
                'uri' => $path . '?' . http_build_query([$this->settings->cachedIncludePathParam => $path]),
            ]);
        }
        // The route has already resolved the site and removed its base path.
        $uri = trim($request->path(), '/');
        $query = $request->query->all();
        $pageParam = $routing->getPageTriggerParam();
        $pagination = $request->isActionRequest() ? [] : array_intersect_key($query, [$pageParam => true]);
        $query = array_diff_key($query, $pagination);
        if (!$request->isActionRequest()) {
            $query = array_filter(
                $query,
                fn(string|int $key) => $this->acceptsParameter($site->id, (string)$key),
                ARRAY_FILTER_USE_KEY,
            );
        }

        if ($this->settings->queryStringCaching === Settings::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE) {
            $query = [];
        }

        // Craft 6’s page trigger identifies a distinct page even though it lives in the query string.
        $query = $pagination + $query;
        if ($query !== []) {
            $uri .= '?' . http_build_query($query);
        }

        $siteUri = new SiteUri(['siteId' => $site->id, 'uri' => $uri]);

        return $this->isCacheable($siteUri, $request->isActionRequest()) ? $siteUri : null;
    }

    public function isCacheable(SiteUri $siteUri, bool $action = false): bool
    {
        [$path, $query] = array_pad(explode('?', $siteUri->uri, 2), 2, '');
        parse_str($query, $params);
        $pageParam = Cms::config()->routing->getPageTriggerParam();
        if (!$action && array_key_exists($pageParam, $params)) {
            if (!filter_var($params[$pageParam], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                return false;
            }
            unset($params[$pageParam]);
        }
        if (array_any(explode('/', rawurldecode($path)), fn(string $segment) => preg_match('/^\.+$/D', $segment) === 1)) {
            return false;
        }
        if (str_starts_with($path, Includes::CACHED_PREFIX)) {
            return true;
        }
        if (str_starts_with($path, Includes::DYNAMIC_PREFIX)
            || (!$action && preg_match('~(?:^|/)index\.php(?:/|$)~i', $path))
            || ($this->settings->onlyCacheLowercaseUris && strtolower($siteUri->uri) !== $siteUri->uri)
            || (!$action && $this->settings->queryStringCaching === Settings::QUERY_STRINGS_DO_NOT_CACHE_URLS && $params !== [])
        ) {
            return false;
        }

        return !$this->matchesUriPatterns($this->settings->excludedUriPatterns, (int)$siteUri->siteId, $siteUri->uri)
            && $this->matchesUriPatterns($this->settings->includedUriPatterns, (int)$siteUri->siteId, $siteUri->uri);
    }

    private function isBasicAuthGeneration(Request $request, #[\SensitiveParameter] string $authorization): bool
    {
        // Require Blitz’s generation token as well as the configured origin credentials.
        if ($this->settings->cacheGeneratorType !== HttpGenerator::class || !GenerationRequest::matches($request)) {
            return false;
        }

        $generator = app(CacheGenerator::class);

        return $generator instanceof HttpGenerator && $generator->matchesBasicAuth($authorization);
    }

    private function acceptsParameter(int $siteId, string $param): bool
    {
        return !$this->matchesParameterPatterns($this->settings->excludedQueryStringParams, $siteId, $param)
            && $this->matchesParameterPatterns($this->settings->includedQueryStringParams, $siteId, $param);
    }

    private function matchesUriPatterns(array $patterns, int $siteId, string $uri): bool
    {
        foreach ($patterns as $pattern) {
            if (!$this->matchesSite($pattern, $siteId)) {
                continue;
            }

            $expression = match ($pattern['uriPattern'] ?? '') {
                '' => '^(\?.*)?$',
                '*' => '.*',
                default => trim($pattern['uriPattern'], '/'),
            };
            $expression = str_replace(['\/', '/'], ['/', '\/'], $expression);
            if (preg_match('/' . $expression . '/', $uri) === 1) {
                return true;
            }
        }

        return false;
    }

    private function matchesParameterPatterns(array|string $patterns, int $siteId, string $param): bool
    {
        if (!is_array($patterns)) {
            return false;
        }
        foreach ($patterns as $pattern) {
            if ($this->matchesSite($pattern, $siteId) && preg_match('/' . $pattern['queryStringParam'] . '/', $param) === 1) {
                return true;
            }
        }

        return false;
    }

    private function matchesSite(array $pattern, int $siteId): bool
    {
        return ($pattern['enabled'] ?? true) && (empty($pattern['siteId']) || (int)$pattern['siteId'] === $siteId);
    }
}
