<?php

use craft\web\Response;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\controllers\IncludeController;
use putyourlightson\blitz\records\IncludeRecord;
use putyourlightson\blitz\services\CacheRequestService;
use yii\web\BadRequestHttpException;

test('Include actions only render records with the matching type', function() {
    $siteId = Craft::$app->getSites()->getCurrentSite()->id;
    $request = Craft::$app->getRequest();
    $queryParams = $request->getQueryParams();
    $generator = Blitz::$plugin->generateCache;
    [$cachedId, $cachedIndex] = $generator->saveInclude($siteId, 'test/_include', [], true);
    [$dynamicId, $dynamicIndex] = $generator->saveInclude($siteId, 'test/_include', [], false);
    $controller = new IncludeController('include', Blitz::$plugin);

    try {
        expect($cachedIndex)->toStartWith(CacheRequestService::CACHED_INDEX_PREFIX)
            ->and($dynamicIndex)->toStartWith(CacheRequestService::DYNAMIC_INDEX_PREFIX)
            ->and($generator->saveInclude($siteId, 'test/_include', [], true))->toBe([$cachedId, $cachedIndex])
            ->and($generator->saveInclude($siteId, 'test/_include', [], false))->toBe([$dynamicId, $dynamicIndex])
            ->and(Blitz::$plugin->cacheRequest->getIncludeByIndex($dynamicIndex, true))->toBeNull();

        $request->setQueryParams(['index' => $cachedIndex]);
        expect(fn() => $controller->actionDynamic())->toThrow(BadRequestHttpException::class);

        $request->setQueryParams(['index' => $dynamicIndex]);
        expect(fn() => $controller->actionCached())->toThrow(BadRequestHttpException::class)
            ->and($controller->actionDynamic()->getHeaders()->get('Cache-Control'))->toBe('no-store');
    } finally {
        $request->setQueryParams($queryParams);
    }
});

test('A fragment cache write requires the response from the matching include', function() {
    $siteId = Craft::$app->getSites()->getCurrentSite()->id;
    [, $index] = Blitz::$plugin->generateCache->saveInclude($siteId, 'test/_include', ['include' => 'primary']);
    [, $otherIndex] = Blitz::$plugin->generateCache->saveInclude($siteId, 'test/_include', ['include' => 'secondary']);
    $siteUri = createSiteUri($siteId, CacheRequestService::CACHED_INCLUDE_PATH . '?' . http_build_query([
        'action' => CacheRequestService::CACHED_INCLUDE_ACTION,
        'index' => $index,
    ]));
    $cacheRequest = Blitz::$plugin->cacheRequest;
    $storage = Blitz::$plugin->cacheStorage;
    $storage->deleteUris([$siteUri]);

    $response = new Response(['content' => '<p>Page content</p>']);
    $cacheRequest->saveAndPrepareResponse($response, $siteUri);
    expect($storage->get($siteUri))->toBeNull();

    $cacheRequest->registerIncludeResponse($response, $cacheRequest->getIncludeByIndex($otherIndex, true));
    $cacheRequest->saveAndPrepareResponse($response, $siteUri);
    expect($storage->get($siteUri))->toBeNull();

    $cacheRequest->registerIncludeResponse($response, $cacheRequest->getIncludeByIndex($index, true));
    $cacheRequest->saveAndPrepareResponse($response, $siteUri);
    expect($storage->get($siteUri))->toContain('Page content');
});

test('Include lookups require the complete index', function() {
    $siteId = Craft::$app->getSites()->getCurrentSite()->id;
    [, $index] = Blitz::$plugin->generateCache->saveInclude($siteId, 'test/_include', []);

    expect(Blitz::$plugin->cacheRequest->getIncludeByIndex($index))->toBeInstanceOf(IncludeRecord::class)
        ->and(Blitz::$plugin->cacheRequest->getIncludeByIndex($index . '-suffix'))->toBeNull()
        ->and(Blitz::$plugin->cacheRequest->getIncludeByIndex(123))->toBeNull();
});
