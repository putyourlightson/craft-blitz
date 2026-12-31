<?php

use craft\web\Response;
use markhuot\craftpest\http\requests\GetRequest;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\controllers\IncludeController;
use putyourlightson\blitz\records\IncludeRecord;
use putyourlightson\blitz\services\CacheRequestService;
use yii\web\BadRequestHttpException;

test('Cached and dynamic includes have distinct identities and can only be rendered by the matching action', function() {
    $siteId = Craft::$app->getSites()->getCurrentSite()->id;
    $generator = Blitz::$plugin->generateCache;
    [$cachedId, $cachedIndex] = $generator->saveInclude($siteId, 'test', [], true);
    [$dynamicId, $dynamicIndex] = $generator->saveInclude($siteId, 'test', [], false);

    $controller = new IncludeController('include', Blitz::$plugin);

    expect($cachedIndex)->toStartWith(CacheRequestService::CACHED_INDEX_PREFIX)
        ->and($dynamicIndex)->toStartWith(CacheRequestService::DYNAMIC_INDEX_PREFIX)
        ->and($generator->saveInclude($siteId, 'test', [], true))->toBe([$cachedId, $cachedIndex])
        ->and($generator->saveInclude($siteId, 'test', [], false))->toBe([$dynamicId, $dynamicIndex])
        ->and(fn() => $controller->actionCached($dynamicIndex))->toThrow(BadRequestHttpException::class)
        ->and(fn() => $controller->actionDynamic($cachedIndex))->toThrow(BadRequestHttpException::class)
        ->and(Blitz::$plugin->cacheRequest->getIncludeByIndex($dynamicIndex, true))->toBeNull();

    $response = $controller->actionDynamic($dynamicIndex);
    expect($response->getHeaders()->get('Cache-Control'))->toBe('no-store');
});

test('A fragment cache write requires a response rendered for that cached include', function() {
    $siteId = Craft::$app->getSites()->getCurrentSite()->id;
    [$includeId, $index] = Blitz::$plugin->generateCache->saveInclude($siteId, 'test', ['include' => 'primary']);
    [, $otherIndex] = Blitz::$plugin->generateCache->saveInclude($siteId, 'test', ['include' => 'secondary']);
    $path = CacheRequestService::CACHED_INCLUDE_PREFIX . $index;
    $siteUri = createSiteUri($siteId, $path . '?' . Blitz::$plugin->settings->cachedIncludePathParam . '=' . $path);
    $cacheRequest = Blitz::$plugin->cacheRequest;
    $storage = Blitz::$plugin->cacheStorage;
    $storage->deleteUris([$siteUri]);

    // Simulate the cache save hook receiving a response from outside the include controller.
    $response = new Response(['content' => '<p>Page content</p>']);
    $cacheRequest->saveAndPrepareResponse($response, $siteUri);
    expect($storage->get($siteUri))->toBeNull();

    $otherInclude = $cacheRequest->getIncludeByIndex($otherIndex, true);
    $cacheRequest->registerIncludeResponse($response, $otherInclude);
    $cacheRequest->saveAndPrepareResponse($response, $siteUri);
    expect($storage->get($siteUri))->toBeNull();

    $include = $cacheRequest->getIncludeByIndex($index, true);
    expect($include->id)->toEqual($includeId);
    $cacheRequest->registerIncludeResponse($response, $include);
    $cacheRequest->saveAndPrepareResponse($response, $siteUri);
    expect($storage->get($siteUri))->toContain('Page content');
});

test('An include index must match the complete stored identifier', function() {
    $siteId = Craft::$app->getSites()->getCurrentSite()->id;
    [, $index] = Blitz::$plugin->generateCache->saveInclude($siteId, 'test', []);

    expect(Blitz::$plugin->cacheRequest->getIncludeByIndex($index))->toBeInstanceOf(IncludeRecord::class)
        ->and(Blitz::$plugin->cacheRequest->getIncludeByIndex($index . '-suffix'))->toBeNull();
});

test('The cached include request must resolve to the same complete fragment path', function(string $pathPrefix, bool $expectInclude) {
    $site = Craft::$app->getSites()->getCurrentSite();
    $baseUrl = $site->getBaseUrl(false);
    $request = Craft::$app->getRequest();
    $settings = Blitz::$plugin->settings;
    $pathParam = $settings->cachedIncludePathParam;

    try {
        $site->setBaseUrl('https://example.test/subsite/');
        $settings->cachedIncludePathParam = 'includePath';
        [, $index] = Blitz::$plugin->generateCache->saveInclude($site->id, 'test', []);
        $path = CacheRequestService::CACHED_INCLUDE_PREFIX . $index;
        $includeRequest = GetRequest::make($pathPrefix . $path . '?includePath=' . $path);
        Craft::$app->set('request', $includeRequest);

        $cacheRequest = Blitz::$plugin->cacheRequest;
        $siteUri = $cacheRequest->getRequestedCacheableSiteUri();
        expect($cacheRequest->getIsCachedInclude())->toBe($expectInclude);

        if ($expectInclude) {
            expect($siteUri?->uri)->toBe($path . '?includePath=' . $path);
        } else {
            expect($siteUri?->uri)->not()->toBe($path . '?includePath=' . $path);
        }
    } finally {
        Craft::$app->set('request', $request);
        Craft::$app->getSites()->setCurrentSite($site);
        $settings->cachedIncludePathParam = $pathParam;
        $site->setBaseUrl($baseUrl);
    }
})->with([
    'the site path followed by a fragment' => ['/subsite/', true],
    'an unrelated route' => ['/subsite/other/', false],
]);

test('Only server-routed SSI subrequests can replace an SSI parent path', function(
    string $serverSoftware,
    bool $clientSuppliedPath,
    ?bool $redirectMatches,
    bool $expectInclude,
    bool $hasDocumentMetadata = false,
) {
    $app = Craft::$app;
    $request = $app->getRequest();
    $site = $app->getSites()->getCurrentSite();
    $general = $app->getConfig()->getGeneral();
    $settings = Blitz::$plugin->settings;
    $originalGeneral = [$general->pathParam, $general->usePathInfo];
    $originalSettings = [$settings->cachedIncludePathParam, $settings->ssiEnabled];
    $server = $_SERVER;
    $query = $_GET;

    try {
        $settings->cachedIncludePathParam = 'includePath';
        $settings->ssiEnabled = true;

        [, $index] = Blitz::$plugin->generateCache->saveInclude($site->id, 'test', []);
        $path = CacheRequestService::CACHED_INCLUDE_PREFIX . $index;
        $queryString = 'includePath=' . $path;
        $parent = '/ssi-parent';
        $originalUrl = $clientSuppliedPath ? $parent . '?' . $queryString : $parent;

        $_GET = ['includePath' => $path];
        $_SERVER['SERVER_SOFTWARE'] = $serverSoftware;
        $_SERVER['REQUEST_URI'] = $originalUrl;
        $_SERVER['QUERY_STRING'] = $queryString;
        unset($_SERVER['REDIRECT_URL'], $_SERVER['DOCUMENT_URI'], $_SERVER['DOCUMENT_ARGS']);
        if ($hasDocumentMetadata) {
            $_SERVER['DOCUMENT_URI'] = $parent;
            $_SERVER['DOCUMENT_ARGS'] = $clientSuppliedPath ? $queryString : '';
        }
        if ($redirectMatches !== null) {
            $sitePath = rtrim(parse_url($site->getBaseUrl() ?? '', PHP_URL_PATH) ?: '', '/');
            $_SERVER['REDIRECT_URL'] = $sitePath . '/' . ($redirectMatches ? $path : 'ssi-other');
        }

        $includeRequest = GetRequest::make($originalUrl);
        $includeRequest->setQueryParams($_GET);
        $app->set('request', $includeRequest);

        // Initialising the service applies the same request normalisation as a web request.
        $cacheRequest = new CacheRequestService();

        expect($cacheRequest->getIsCachedInclude())->toBe($expectInclude);
        if ($expectInclude) {
            expect($app->getRequest()->getPathInfo(true))->toBe($path)
                ->and($cacheRequest->getRequestedCacheableSiteUri()?->uri)->toBe($path . '?' . $queryString);
        }
    } finally {
        $_SERVER = $server;
        $_GET = $query;
        [$general->pathParam, $general->usePathInfo] = $originalGeneral;
        [$settings->cachedIncludePathParam, $settings->ssiEnabled] = $originalSettings;
        $app->set('request', $request);
        $app->getSites()->setCurrentSite($site);
    }
})->with([
    'nginx SSI subrequest' => ['nginx/1.26.3', false, null, true],
    'nginx conflicting client path parameter' => ['nginx/1.26.3', true, null, false],
    'Apache SSI subrequest' => ['Apache/2.4.71', false, true, true],
    'Apache conflicting client path parameter' => ['Apache/2.4.71', true, true, false],
    'Apache FallbackResource SSI subrequest' => ['Apache/2.4.71', false, null, true, true],
    'Apache FallbackResource conflicting client path parameter' => ['Apache/2.4.71', true, null, false, true],
    'Apache missing subrequest metadata' => ['Apache/2.4.71', false, null, false],
    'Apache conflicting redirect path' => ['Apache/2.4.71', false, false, false, true],
]);
