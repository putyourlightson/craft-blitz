<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\events\CancelableEvent;
use craft\helpers\App;
use craft\helpers\Json;
use craft\web\Application;
use craft\web\Request;
use craft\web\TemplateResponseFormatter;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\drivers\generators\BaseCacheGenerator;
use putyourlightson\blitz\drivers\purgers\CloudflarePurger;
use putyourlightson\blitz\drivers\storage\BaseCacheStorage;
use putyourlightson\blitz\enums\HeaderEnum;
use putyourlightson\blitz\events\ResponseEvent;
use putyourlightson\blitz\events\SiteUriEvent;
use putyourlightson\blitz\helpers\QueryStringHelper;
use putyourlightson\blitz\helpers\SiteUriHelper;
use putyourlightson\blitz\models\SettingsModel;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\records\IncludeRecord;
use WeakMap;
use yii\web\Response;

/**
 * @property-read bool $isCacheableRequest
 * @property-read SiteUriModel|null $requestedCacheableSiteUri
 */
class CacheRequestService extends Component
{
    /**
     * @const CancelableEvent
     */
    public const EVENT_IS_CACHEABLE_REQUEST = 'isCacheableRequest';

    /**
     * @const SiteUriEvent
     */
    public const EVENT_GET_CACHEABLE_SITE_URI = 'getCacheableSiteUri';

    /**
     * @const ResponseEvent
     */
    public const EVENT_BEFORE_GET_RESPONSE = 'beforeGetResponse';

    /**
     * @const ResponseEvent
     */
    public const EVENT_AFTER_GET_RESPONSE = 'afterGetResponse';

    /**
     * @const ResponseEvent
     */
    public const EVENT_BEFORE_SAVE_AND_PREPARE_RESPONSE = 'beforeSaveAndPrepareResponse';

    /**
     * @const ResponseEvent
     */
    public const EVENT_AFTER_SAVE_AND_PREPARE_RESPONSE = 'afterSaveAndPrepareResponse';

    public const CACHED_INCLUDE_PREFIX = '_cached_include_';
    public const DYNAMIC_INCLUDE_PREFIX = '_dynamic_include_';
    public const CACHED_INDEX_PREFIX = 'c';
    public const DYNAMIC_INDEX_PREFIX = 'd';
    public const INCLUDE_INDEX_PATTERN = '[' . self::CACHED_INDEX_PREFIX . self::DYNAMIC_INDEX_PREFIX . '][a-f0-9]{64}';

    /** @var WeakMap<Response, IncludeRecord>|null */
    private ?WeakMap $renderedIncludes = null;

    /**
     * @var string
     */
    public string $cachedIncludePathParam = 'p';

    /**
     * @var bool
     */
    public bool $shouldInlineIncludes = false;

    /**
     * @var bool|null
     */
    private ?bool $isGeneratorRequest = null;

    /**
     * @var array
     */
    private array $allowedQueryStrings = [];

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        $isCachedInclude = $this->getIsCachedInclude();
        $ssiPath = $isCachedInclude ? null : $this->getSsiSubrequestPath();

        if ($isCachedInclude || $ssiPath !== null) {
            // Use the cached include path parameter when Craft routes the request.
            Craft::$app->getConfig()->getGeneral()
                ->pathParam(Blitz::$plugin->settings->cachedIncludePathParam)
                ->usePathInfo(false);
            $config = App::webRequestConfig();
            // Forcing a web request is required for cached includes using the local generator
            // https://github.com/putyourlightson/craft-blitz/issues/932
            $config['isConsoleRequest'] = false;
            if ($ssiPath !== null) {
                $config['pathInfo'] = $ssiPath;
            }
            $request = Craft::createObject($config);
            Craft::$app->set('request', $request);
        }
    }

    /**
     * Sets the default cache control header.
     */
    public function setDefaultCacheControlHeader(): void
    {
        if (Blitz::$plugin->settings->defaultCacheControlHeader !== null) {
            Craft::$app->getResponse()->getHeaders()->set(HeaderEnum::CACHE_CONTROL->value, Blitz::$plugin->settings->defaultCacheControlHeader);
        }
    }

    /**
     * Returns whether the request is cacheable.
     */
    public function getIsCacheableRequest(): bool
    {
        $event = new CancelableEvent();
        $this->trigger(self::EVENT_IS_CACHEABLE_REQUEST, $event);
        if (!$event->isValid) {
            return false;
        }

        $request = Craft::$app->getRequest();

        // Ensure this is a site request
        if (!$request->getIsSiteRequest()
            || !$request->getIsGet()
            || $request->getIsConsoleRequest()
        ) {
            return false;
        }

        if ($this->getIsPreviewOrTokenRequest()) {
            return false;
        }

        if ($request->getIsActionRequest()
            && !$this->getIsCacheableActionRequest()
        ) {
            return false;
        }

        // Ensure the response is not an error
        if (!Craft::$app->getResponse()->getIsOk()) {
            return false;
        }

        $url = $request->getAbsoluteUrl();

        /** @var User|null $user */
        $user = Craft::$app->getUser()->getIdentity();

        if ($user !== null) {
            // Ensure that if the site is not live that the user has permission to access it
            if (!Craft::$app->getIsLive() && !$user->can('accessSiteWhenSystemIsOff')) {
                Blitz::$plugin->debug('Page not cached because the site is not live and the user does not have permission to access it.', [], $url);

                return false;
            }

            // Ensure that the debug toolbar is not enabled
            if ($user->getPreference('enableDebugToolbarForSite')) {
                Blitz::$plugin->debug('Page not cached because the debug toolbar is enabled.', [], $url);

                return false;
            }
        }

        if (!empty($request->getParam('no-cache'))) {
            Blitz::$plugin->debug('Page not cached because a `no-cache` request parameter was provided.', [], $url);

            return false;
        }

        return true;
    }

    /**
     * Returns whether the response is cacheable.
     */
    public function getIsCacheableResponse(Response $response): bool
    {
        // Prevent two-step verification pages from being cached
        // https://github.com/putyourlightson/craft-blitz/issues/853
        $totpMethod = 'data-method="craft\auth\methods\TOTP"';
        if ($response->content !== null && str_contains($response->content, $totpMethod)) {
            return false;
        }

        if ($this->getIsCachedInclude()) {
            return true;
        }

        if ($this->getIsDynamicInclude()) {
            return false;
        }

        return $this->getIsHtmlResponseFormat($response)
            || Blitz::$plugin->settings->cacheNonHtmlResponses;
    }

    /**
     * Returns whether the site URI is cacheable.
     */
    public function getIsCacheableSiteUri(?SiteUriModel $siteUri): bool
    {
        if ($siteUri === null) {
            return false;
        }

        $uri = mb_strtolower($siteUri->uri);

        if (Blitz::$plugin->settings->onlyCacheLowercaseUris
            && $uri !== $siteUri->uri
            && !$this->getIsCachedInclude($siteUri->uri)
            && !$this->getIsCacheableActionRequest()
        ) {
            Blitz::$plugin->debug('Page not cached because the URI contains uppercase characters.', [], $siteUri->uri);

            return false;
        }

        // Ignore URIs with period-only segments
        $segments = explode('/', str_replace('\\', '/', rawurldecode($uri)));
        foreach ($segments as $segment) {
            if (preg_match('/^(\.|%2e)+$/', $segment)) {
                Blitz::$plugin->debug('Page not cached because it contains period-only segments.', [], $uri);

                return false;
            }
        }

        if ($this->getIsCachedInclude($uri)) {
            return true;
        }

        if ($this->getIsDynamicInclude($uri)) {
            return false;
        }

        $url = $siteUri->getUrl();
        $generalConfig = Craft::$app->getConfig()->getGeneral();

        // Ignore URIs that are resources
        $resourceBaseUri = trim(parse_url(Craft::getAlias($generalConfig->resourceBaseUrl), PHP_URL_PATH), '/');

        if ($resourceBaseUri && str_starts_with($uri, $resourceBaseUri)) {
            return false;
        }

        // Ignore URIs that contain `index.php` but that are not action requests
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $pattern = '/index\.php(?!\?' . preg_quote($generalConfig->pathParam) . '=' . preg_quote($generalConfig->actionTrigger) . '\/)/';
        if (preg_match($pattern, $uri)) {
            Blitz::$plugin->debug('Page not cached because the URL contains `index.php`.', [], $url);

            return false;
        }

        // Excluded URI patterns take priority
        if ($this->matchesUriPatterns($siteUri, Blitz::$plugin->settings->excludedUriPatterns)) {
            Blitz::$plugin->debug('Page not cached because it matches an excluded URI pattern.', [], $url);

            return false;
        }

        if (!$this->matchesUriPatterns($siteUri, Blitz::$plugin->settings->includedUriPatterns)) {
            Blitz::$plugin->debug('Page not cached because it does not match an included URI pattern.', [], $url);

            return false;
        }

        if (Blitz::$plugin->settings->queryStringCaching === SettingsModel::QUERY_STRINGS_DO_NOT_CACHE_URLS
            && !$this->getIsCacheableActionRequest()
        ) {
            $queryStringParams = QueryStringHelper::getValidQueryStringParams($siteUri->uri);

            if (!empty($queryStringParams)) {
                Blitz::$plugin->debug('Page not cached because a query string was provided with the query string caching setting disabled.', [], $url);

                return false;
            }
        }

        // Ignore URLs that don't start with `http`
        if (!str_starts_with(strtolower($url), 'http')) {
            Blitz::$plugin->debug('Page not cached because the URL does not start with `http`.', [], $url);

            return false;
        }

        return true;
    }

    /**
     * Returns whether this is a cached include without memoizing the result,
     * which would disrupt the local cache generator.
     *
     * @since 4.3.0
     */
    public function getIsCachedInclude(string $uri = null): bool
    {
        // Includes based on the provided URI takes preference.
        if ($uri !== null) {
            $uri = trim($uri, '/');

            return str_starts_with($uri, self::CACHED_INCLUDE_PREFIX);
        }

        return $this->getRequestedCachedIncludeIndex() !== null;
    }

    /**
     * Returns whether this is a dynamic include.
     * Doesn’t memoize the result, which would disrupt the local cache generator.
     *
     * @since 4.6.0
     */
    public function getIsDynamicInclude(string $uri = null): bool
    {
        // Includes based on the URI takes preference
        if ($uri !== null) {
            $uri = trim($uri, '/');

            return str_starts_with($uri, self::DYNAMIC_INCLUDE_PREFIX);
        }

        $path = Craft::$app->getRequest()->getPathInfo();

        return str_starts_with($path, self::DYNAMIC_INCLUDE_PREFIX);
    }

    /**
     * Returns whether this is a cacheable action request.
     *
     * @since 5.11.1
     */
    public function getIsCacheableActionRequest(): bool
    {
        return Craft::$app->getRequest()->getIsActionRequest()
            && Blitz::$plugin->settings->cacheActionRequests;
    }

    /**
     * Returns whether this is a generator request.
     *
     * @since 4.0.0
     */
    public function getIsGeneratorRequest(): bool
    {
        if ($this->isGeneratorRequest !== null) {
            return $this->isGeneratorRequest;
        }

        $token = Craft::$app->getRequest()->getToken();

        if ($token === null) {
            $this->isGeneratorRequest = false;
        } else {
            // Don’t use `Tokens::getTokenRoute`, as that can result in the token being deleted.
            // https://github.com/putyourlightson/craft-blitz/issues/448
            $route = (new Query())
                ->select(['route'])
                ->from(Table::TOKENS)
                ->where(['token' => $token])
                ->column();
            $route = (array)Json::decodeIfJson($route);
            $this->isGeneratorRequest = in_array(BaseCacheGenerator::GENERATE_ACTION_ROUTE, $route);
        }

        return $this->isGeneratorRequest;
    }

    /**
     * Returns whether this is a preview or token request.
     *
     * @since 5.12.2
     */
    public function getIsPreviewOrTokenRequest(): bool
    {
        $request = Craft::$app->getRequest();

        if ($request->getIsPreview() || $request->getIsLivePreview()) {
            return true;
        }

        // Check query params explicitly to also exclude invalid values
        // https://github.com/putyourlightson/craft-blitz/issues/858
        if ($request->getQueryParam('x-craft-preview') || $request->getQueryParam('x-craft-live-preview')) {
            return true;
        }

        // Detect the presence of a token rather than a resolved one, so that
        // expired or invalid tokens are also excluded from being cached.
        // https://github.com/putyourlightson/craft-blitz/issues/898
        $tokenParam = Craft::$app->getConfig()->getGeneral()->tokenParam;
        if (
            (
                $request->getSiteToken() !== null
                || $request->getQueryParam($tokenParam) !== null
                || $request->getHeaders()->get('X-Craft-Token') !== null
            )
            && !$this->getIsGeneratorRequest()
        ) {
            return true;
        }

        return false;
    }

    /**
     * Returns an include record by index.
     *
     * @since 4.3.0
     */
    public function getIncludeByIndex(int|string|null $index, ?bool $cacheable = null): ?IncludeRecord
    {
        if (!is_string($index) || !preg_match('/\A' . self::INCLUDE_INDEX_PATTERN . '\z/', $index)) {
            return null;
        }

        if ($cacheable !== null && $this->isCachedIndex($index) !== $cacheable) {
            return null;
        }

        /** @var IncludeRecord|null $include */
        $include = IncludeRecord::find()
            ->where(['index' => $index])
            ->one();

        return $include;
    }

    /**
     * Returns the cacheable requested site URI, taking the query string into account.
     */
    public function getRequestedCacheableSiteUri(): ?SiteUriModel
    {
        $site = Craft::$app->getSites()->getCurrentSite();
        $request = Craft::$app->getRequest();
        $index = $this->getRequestedCachedIncludeIndex();
        if ($index !== null) {
            $include = $this->getIncludeByIndex($index, true);

            return $include !== null && (int)$include->siteId === $site->id
                ? $this->getCachedIncludeSiteUri($include)
                : null;
        }

        // An invalid or conflicting include URL must not fall back to a page cache lookup.
        if (
            $this->getIsCachedInclude($request->getPathInfo()) ||
            $this->getIsCachedInclude($this->getSiteRelativePath($request->getPathInfo(true)))
        ) {
            return null;
        }

        $uri = Craft::$app->getRequest()->getFullUri();

        /**
         * Build the query string from the query params, so that [[Request::getQueryString()]]
         * doesn’t get called, which is determined from the `$_SERVER` global variable
         * and which breaks our Pest tests.
         *
         * @see Request::getQueryString()
         */
        $queryParams = Craft::$app->getRequest()->getQueryParams();
        $validQueryParams = QueryStringHelper::getValidQueryParams($queryParams);
        $queryString = http_build_query($validQueryParams);

        /**
         * Remove the base site path from the full URI
         *
         * @see Request::init()
         */
        $baseSitePath = parse_url($site->getBaseUrl(), PHP_URL_PATH);

        if ($baseSitePath !== null) {
            $baseSitePath = $this->normalizePath($baseSitePath);

            if (str_starts_with($uri . '/', $baseSitePath . '/')) {
                $uri = ltrim(substr($uri, strlen($baseSitePath)), '/');
            }
        }

        $allowedQueryString = '';
        if (Blitz::$plugin->settings->queryStringCaching !== SettingsModel::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE) {
            $allowedQueryString = $this->getAllowedQueryString($site->id, '?' . $queryString);
        }
        if ($allowedQueryString) {
            $uri .= '?' . $allowedQueryString;
        }

        $siteUri = new SiteUriModel([
            'siteId' => Craft::$app->getSites()->getCurrentSite()->id,
            'uri' => $uri,
        ]);

        $event = new SiteUriEvent([
            'siteUri' => $siteUri,
        ]);
        $this->trigger(self::EVENT_GET_CACHEABLE_SITE_URI, $event);

        return $event->siteUri;
    }

    /**
     * Returns whether the request contains query parameters that the cache URI omits.
     */
    public function getHasIgnoredQueryStringParams(SiteUriModel $siteUri): bool
    {
        $requestParams = QueryStringHelper::getValidQueryParams(Craft::$app->getRequest()->getQueryParams());
        $cachedParams = QueryStringHelper::getValidQueryStringParams($siteUri->uri);

        return array_diff_key($requestParams, $cachedParams) !== [];
    }

    /**
     * Returns the cached response of a site URI.
     */
    public function getCachedResponse(SiteUriModel $siteUri): ?Response
    {
        if ($this->getIsGeneratorRequest()) {
            return null;
        }

        $response = Craft::$app->getResponse();

        $event = new ResponseEvent([
            'siteUri' => $siteUri,
            'response' => $response,
        ]);
        $this->trigger(self::EVENT_BEFORE_GET_RESPONSE, $event);

        if (!$event->isValid) {
            return null;
        }

        $cacheStorage = Blitz::$plugin->cacheStorage;
        $siteUri = $event->siteUri;
        $encoded = $this->requestAcceptsEncoding() && $cacheStorage->canCompressCachedValues();
        $content = null;

        if ($encoded) {
            $content = $cacheStorage->getCompressed($siteUri);
        }

        // Fall back to unencoded, in case of cached includes or SSI includes
        if ($content === null) {
            $encoded = false;
            $content = $cacheStorage->get($siteUri);
        }

        if ($content === null) {
            return null;
        }

        $response = $event->response;
        $response->content = $content;
        $this->addCraftHeaders($response);
        $this->prepareResponse($response, $siteUri, $encoded);

        if ($this->hasEventHandlers(self::EVENT_AFTER_GET_RESPONSE)) {
            $this->trigger(self::EVENT_AFTER_GET_RESPONSE, $event);
        }

        return $response;
    }

    /**
     * Associates an include render with its response for the cache write check.
     */
    public function registerIncludeResponse(Response $response, IncludeRecord $include): void
    {
        $this->renderedIncludes ??= new WeakMap();
        $this->renderedIncludes[$response] = $include;
    }

    /**
     * Saves and prepares the response for a given site URI.
     *
     * The “served by” comment is intentionally excluded to prevent reverse proxy caches from storing it.
     *
     * @since 3.12.0
     */
    public function saveAndPrepareResponse(?Response $response, SiteUriModel $siteUri): void
    {
        if ($response === null) {
            return;
        }

        if ($response->getIsOk() === false) {
            return;
        }

        if ($this->getIsCacheableResponse($response) === false) {
            return;
        }

        $include = $this->renderedIncludes[$response] ?? null;

        // Only the cached include controller can fill a fragment’s cache entry.
        if ($this->getIsCachedInclude($siteUri->uri)) {
            if ($include === null || !$this->isCachedIndex($include->index) || $this->getCachedIncludeSiteUri($include)->toArray() !== $siteUri->toArray()) {
                return;
            }
        } elseif ($include !== null) {
            return;
        }

        $event = new ResponseEvent([
            'siteUri' => $siteUri,
            'response' => $response,
        ]);
        $this->trigger(self::EVENT_BEFORE_SAVE_AND_PREPARE_RESPONSE, $event);

        if (!$event->isValid) {
            return;
        }

        if ($response->content !== null) {
            $content = Blitz::$plugin->generateCache->save($response->content, $siteUri);
            if ($content === null && $response->stream === null) {
                return;
            }
            $response->content = $content;
        }

        $this->prepareResponse($response, $siteUri);

        if ($this->hasEventHandlers(self::EVENT_AFTER_SAVE_AND_PREPARE_RESPONSE)) {
            $this->trigger(self::EVENT_AFTER_SAVE_AND_PREPARE_RESPONSE, $event);
        }
    }

    /**
     * Returns whether the URI matches a set of patterns.
     */
    public function matchesUriPatterns(SiteUriModel $siteUri, array|string $siteUriPatterns): bool
    {
        if (!is_array($siteUriPatterns)) {
            return false;
        }

        foreach ($siteUriPatterns as $siteUriPattern) {
            if ($this->matchesUriPattern($siteUri, $siteUriPattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns whether the site and parameter match a set of query string parameters.
     */
    public function matchesQueryStringParams(int $siteId, string $param, array|string $queryStringParams): bool
    {
        if (!is_array($queryStringParams)) {
            return false;
        }

        foreach ($queryStringParams as $queryStringParam) {
            if ($this->matchesQueryStringParam($siteId, $param, $queryStringParam)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the query string after processing the included and excluded query string params.
     */
    public function getAllowedQueryString(int $siteId, string $uri): string
    {
        if (!empty($this->allowedQueryStrings[$siteId][$uri])) {
            return $this->allowedQueryStrings[$siteId][$uri];
        }

        $queryStringParams = QueryStringHelper::getValidQueryStringParams($uri);

        if (!$this->getIsCachedInclude($uri) && !$this->getIsCacheableActionRequest()) {
            foreach ($queryStringParams as $key => $value) {
                if (!$this->getIsAllowedQueryStringParam($siteId, $key)) {
                    unset($queryStringParams[$key]);
                }
            }
        }

        $this->allowedQueryStrings[$siteId][$uri] = http_build_query($queryStringParams);

        return $this->allowedQueryStrings[$siteId][$uri];
    }

    /**
     * Returns whether the query string parameter is allowed.
     */
    public function getIsAllowedQueryStringParam(int $siteId, string $param): bool
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        if ($param == $generalConfig->pathParam || $param == $generalConfig->tokenParam) {
            return false;
        }

        $excludedQueryStringParams = is_array(Blitz::$plugin->settings->excludedQueryStringParams) ? Blitz::$plugin->settings->excludedQueryStringParams : [];
        if ($this->matchesQueryStringParams($siteId, $param, $excludedQueryStringParams)) {
            return false;
        }

        $includedQueryStringParams = is_array(Blitz::$plugin->settings->includedQueryStringParams) ? Blitz::$plugin->settings->includedQueryStringParams : [];
        if ($this->matchesQueryStringParams($siteId, $param, $includedQueryStringParams)) {
            return true;
        }

        return false;
    }

    /**
     * Returns whether the request accepts encoding.
     * https://developer.mozilla.org/en-US/docs/Glossary/Quality_values.
     */
    public function requestAcceptsEncoding(): bool
    {
        $encoding = Craft::$app->getRequest()->getHeaders()->get(HeaderEnum::ACCEPT_ENCODING->value);

        if (empty($encoding)) {
            return false;
        }

        $encodings = Craft::$app->getRequest()->parseAcceptHeader($encoding);

        return isset($encodings[BaseCacheStorage::ENCODING]);
    }

    /**
     * Returns whether includes should be inlined.
     *
     * @since 5.12.6
     */
    public function shouldInlineIncludes(): bool
    {
        return !Craft::$app->getRequest()->getIsGet()
            || $this->getIsPreviewOrTokenRequest()
            || $this->shouldInlineIncludes;
    }

    /**
     * Returns whether the request should append comments.
     */
    public function shouldAppendComments(int $type, SiteUriModel $siteUri, bool $encoded = false): bool
    {
        // Appending onto encoded content is not possible.
        if ($encoded) {
            return false;
        }

        if ($this->getIsCachedInclude()
            || !$this->getIsHtmlResponseFormat()
            || !SiteUriHelper::hasHtmlMimeType($siteUri)
        ) {
            return false;
        }

        $outputComments = Blitz::$plugin->generateCache->options->outputComments;

        if ($outputComments === null) {
            $outputComments = Blitz::$plugin->settings->outputComments;
        }

        return $outputComments === true || $outputComments === $type;
    }

    /**
     * Appends a “served by” comment.
     */
    private function appendServedByComment(?string $content, SiteUriModel $siteUri, bool $encoded = false): string
    {
        if ($content === null) {
            return '';
        }

        if ($this->shouldAppendComments(SettingsModel::OUTPUT_COMMENTS_SERVED, $siteUri, $encoded)) {
            $content .= '<!-- Served by Blitz on ' . date('c') . ' -->';
        }

        return $content;
    }

    /**
     * Adds headers that Craft normally would.
     *
     * @see Application::handleRequest()
     * @since 3.12.0
     */
    private function addCraftHeaders(Response $response): void
    {
        $headers = $response->getHeaders();
        $generalConfig = Craft::$app->getConfig()->getGeneral();

        if ($generalConfig->permissionsPolicyHeader) {
            $headers->set(HeaderEnum::PERMISSIONS_POLICY->value, $generalConfig->permissionsPolicyHeader);
        }

        // Tell bots not to index/follow CP and tokenized pages
        if ($generalConfig->disallowRobots) {
            $headers->set(HeaderEnum::X_ROBOTS_TAG->value, 'none');
        }

        // Send or remove the powered by header
        if ($generalConfig->sendPoweredByHeader) {
            $original = $headers->get(HeaderEnum::X_POWERED_BY->value);

            if (!str_contains($original, Craft::$app->name)) {
                $headers->set(HeaderEnum::X_POWERED_BY->value, $original . ($original ? ',' : '') . Craft::$app->name);
            }
        } else {
            $headers->remove(HeaderEnum::X_POWERED_BY->value);

            // In case PHP is already setting one
            header_remove(HeaderEnum::X_POWERED_BY->value);
        }
    }

    private function getIsHtmlResponseFormat(?Response $response = null): bool
    {
        $response = $response ?? Craft::$app->getResponse();

        return in_array($response->format, [
            Response::FORMAT_HTML,
            TemplateResponseFormatter::FORMAT,
        ]);
    }

    /**
     * Prepares the response for a given site URI.
     *
     * @since 3.12.0
     */
    private function prepareResponse(Response $response, SiteUriModel $siteUri, bool $encoded = false): void
    {
        $response->content = $this->appendServedByComment($response->content, $siteUri, $encoded);

        $cacheControlHeader = Blitz::$plugin->settings->cacheControlHeader;

        if (Blitz::$plugin->settings->refreshExpiredCacheAfterVisit
            && Blitz::$plugin->expireCache->getIsExpiredSiteUri($siteUri)
        ) {
            $cacheControlHeader = Blitz::$plugin->settings->cacheControlHeaderExpired;
            Blitz::$plugin->refreshCache->refreshExpiredSiteUris([$siteUri]);
            Blitz::$plugin->refreshCache->refresh();
        }

        $cookieDirective = 'no-cache="Set-Cookie"';
        if (stripos($cacheControlHeader, $cookieDirective) === false) {
            $cacheControlHeader .= ($cacheControlHeader === '' ? '' : ', ') . $cookieDirective;
        }

        $headers = $response->getHeaders();
        $headers->set(HeaderEnum::CACHE_CONTROL->value, $cacheControlHeader);

        if ($encoded) {
            $headers->set(HeaderEnum::CONTENT_ENCODING->value, BaseCacheStorage::ENCODING);
        }

        if (Blitz::$plugin->settings->sendPoweredByHeader) {
            $original = $headers->get(HeaderEnum::X_POWERED_BY->value) ?? '';

            if (!str_contains($original, 'Blitz')) {
                $headers->set(HeaderEnum::X_POWERED_BY->value, $original . ($original ? ',' : '') . 'Blitz');
            }
        }

        // Add cache tag header if set
        $purger = Blitz::$plugin->cachePurger;
        $tags = Blitz::$plugin->cacheTags->getSiteUriTags($siteUri);
        if (!empty($tags) && $purger->tagHeaderName) {
            $headers->set($purger->tagHeaderName, implode($purger->tagHeaderDelimiter, $tags));
        }

        if ($purger instanceof CloudflarePurger && $purger->purgeBySiteTag) {
            $siteTag = $purger->getSiteCacheTag((int)$siteUri->siteId);
            if ($siteTag !== null) {
                $cacheTagHeader = HeaderEnum::CACHE_TAG->value;
                $cacheTags = $headers->get($cacheTagHeader, [], false);
                $cacheTags[] = $siteTag;
                $headers->set($cacheTagHeader, implode(',', $cacheTags));
            }
        }

        // Add headers if ESI is enabled for pages only
        if (Blitz::$plugin->settings->esiEnabled && $this->getIsCachedInclude() === false) {
            $headers->add('Surrogate-Control', 'content="ESI/1.0"');
        }

        // Remove cookies as the `Set-Cookie` header can prevent edge-side caching.
        // https://developers.cloudflare.com/cache/about/default-cache-behavior
        $response->getCookies()->removeAll();

        // Get the mime type from the site URI
        $mimeType = SiteUriHelper::getMimeType($siteUri);

        if ($mimeType !== SiteUriHelper::MIME_TYPE_HTML) {
            $headers->set(HeaderEnum::CONTENT_TYPE->value, $mimeType);

            if ($response->format === Response::FORMAT_HTML) {
                $response->format = Response::FORMAT_RAW;
            }
        }
    }

    /**
     * Normalizes a URI path by trimming leading/trailing slashes and removing double slashes.
     *
     * @see Request::_normalizePath()
     * @since 3.10.6
     */
    private function normalizePath(string $path): string
    {
        return preg_replace('/\/\/+/', '/', trim($path, '/'));
    }

    /**
     * Returns whether an include index has the cached prefix.
     */
    private function isCachedIndex(string $index): bool
    {
        return str_starts_with($index, self::CACHED_INDEX_PREFIX);
    }

    /**
     * Returns an index only for a complete cached include path. SSI can pass
     * the route in the query string when there is no path after the site URL.
     */
    private function getRequestedCachedIncludeIndex(): ?string
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request) {
            return null;
        }

        $path = $this->getSiteRelativePath($request->getPathInfo(true));
        $pathParam = $request->getQueryParam(Blitz::$plugin->settings->cachedIncludePathParam);
        if ($pathParam !== null && !is_string($pathParam)) {
            return null;
        }

        if ($path !== '' && $pathParam !== null && $path !== $pathParam) {
            return null;
        }

        return $this->getCachedIncludeIndexFromPath($pathParam ?? $path);
    }

    private function getCachedIncludeIndexFromPath(string $path): ?string
    {
        $pattern = '/\A' . self::CACHED_INCLUDE_PREFIX . '(' . self::INCLUDE_INDEX_PATTERN . ')\z/';

        return preg_match($pattern, $path, $matches) ? $matches[1] : null;
    }

    /**
     * Nginx and Apache can pass the parent’s REQUEST_URI to PHP for an SSI
     * subrequest while QUERY_STRING carries the fragment’s arguments. Check that
     * the fragment path came from the subrequest, and also check Apache’s
     * internal redirect or SSI document metadata.
     */
    private function getSsiSubrequestPath(): ?string
    {
        $settings = Blitz::$plugin->settings;
        $request = Craft::$app->getRequest();
        $server = $_SERVER['SERVER_SOFTWARE'] ?? '';
        $isApache = str_starts_with($server, 'Apache/');
        if (!$settings->ssiEnabled || !$request instanceof Request || (!$isApache && !str_starts_with($server, 'nginx/'))) {
            return null;
        }

        $param = $settings->cachedIncludePathParam;
        $path = $request->getQueryParam($param);
        if (!is_string($path) || $this->getCachedIncludeIndexFromPath($path) === null) {
            return null;
        }

        // Generated SSI URLs send only the canonical path argument to the subrequest.
        $originalUrl = $_SERVER['REQUEST_URI'] ?? '';
        if ($originalUrl === '' || $request->getQueryString() !== http_build_query([$param => $path])) {
            return null;
        }

        $originalQuery = parse_url($originalUrl, PHP_URL_QUERY) ?? '';
        if (!is_string($originalQuery)) {
            return null;
        }

        parse_str($originalQuery, $originalParams);
        if (($originalParams[$param] ?? null) === $path) {
            return null;
        }

        if ($isApache && !$this->getIsApacheSsiSubrequest($path, $originalQuery)) {
            return null;
        }

        return $path;
    }

    private function getIsApacheSsiSubrequest(string $path, string $originalQuery): bool
    {
        if (isset($_SERVER['REDIRECT_URL'])) {
            $baseUrl = Craft::$app->getSites()->getCurrentSite()->getBaseUrl();
            $sitePath = rtrim(parse_url($baseUrl ?? '', PHP_URL_PATH) ?: '', '/');

            return $_SERVER['REDIRECT_URL'] === $sitePath . '/' . $path;
        }

        // FallbackResource can preserve mod_include’s document variables without a redirect URL.
        return !empty($_SERVER['DOCUMENT_URI']) && ($_SERVER['DOCUMENT_ARGS'] ?? null) === $originalQuery;
    }

    /**
     * Removes the site’s path prefix from the web-root-relative request path.
     */
    private function getSiteRelativePath(string $path): string
    {
        $baseUrl = Craft::$app->getSites()->getCurrentSite()->getBaseUrl();
        $sitePath = $this->normalizePath(parse_url($baseUrl ?? '', PHP_URL_PATH) ?: '');
        $webPath = $this->normalizePath(Craft::$app->getRequest()->getBaseUrl());

        if ($webPath !== '' && str_starts_with($sitePath . '/', $webPath . '/')) {
            $sitePath = ltrim(substr($sitePath, strlen($webPath)), '/');
        }

        $path = $this->normalizePath($path);
        if ($sitePath !== '' && str_starts_with($path . '/', $sitePath . '/')) {
            $path = ltrim(substr($path, strlen($sitePath)), '/');
        }

        return $path;
    }

    private function getCachedIncludeSiteUri(IncludeRecord $include): SiteUriModel
    {
        $path = self::CACHED_INCLUDE_PREFIX . $include->index;
        $pathParam = Blitz::$plugin->settings->cachedIncludePathParam;

        return new SiteUriModel([
            'siteId' => $include->siteId,
            'uri' => $path . '?' . $pathParam . '=' . $path,
        ]);
    }

    /**
     * Returns whether the URI matches a URI pattern.
     */
    private function matchesUriPattern(SiteUriModel $siteUri, array $siteUriPattern): bool
    {
        $enabled = $siteUriPattern['enabled'] ?? true;
        if (!$enabled) {
            return false;
        }

        if (empty($siteUriPattern['siteId']) || $siteUriPattern['siteId'] == $siteUri->siteId) {
            $uriPattern = $siteUriPattern['uriPattern'];

            // Replace a blank string with the homepage with query strings allowed
            if ($uriPattern === '') {
                $uriPattern = '^(\?.*)?$';
            }

            // Replace "*" with 0 or more characters as otherwise it'll throw an error
            if ($uriPattern === '*') {
                $uriPattern = '.*';
            }

            // Trim slashes
            $uriPattern = trim($uriPattern, '/');

            // Escape delimiters, removing already escaped delimiters first.
            // https://github.com/putyourlightson/craft-blitz/issues/261
            $uriPattern = str_replace(['\/', '/'], ['/', '\/'], $uriPattern);

            if (preg_match('/' . $uriPattern . '/', trim($siteUri->uri, '/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns whether the site and parameter match a query string parameter.
     */
    private function matchesQueryStringParam(int $siteId, string $param, array $queryStringParam): bool
    {
        $enabled = $queryStringParam['enabled'] ?? true;
        if (!$enabled) {
            return false;
        }

        if (empty($queryStringParam['siteId']) || $queryStringParam['siteId'] == $siteId) {
            if (preg_match('/' . $queryStringParam['queryStringParam'] . '/', $param)) {
                return true;
            }
        }

        return false;
    }
}
