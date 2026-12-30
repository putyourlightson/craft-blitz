<?php

use craft\helpers\FileHelper;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\drivers\generators\LocalGenerator;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\records\CacheRecord;
use putyourlightson\blitz\records\IncludeRecord;
use putyourlightson\blitz\services\CacheRequestService;

test('A cached include is only saved when the request has no ignored query parameters', function() {
    $site = Craft::$app->getSites()->getPrimarySite();
    $template = '_blitz-cache-write-' . bin2hex(random_bytes(8));
    $templatePath = Craft::$app->getPath()->getSiteTemplatesPath() . '/' . $template . '.twig';
    FileHelper::writeToFile($templatePath, '{{ marker }}');
    $siteUri = null;
    $includeId = null;

    try {
        [$includeId, $index] = Blitz::$plugin->generateCache->saveInclude($site->id, $template, [
            'marker' => 'Cached include content',
        ]);
        $siteUri = new SiteUriModel([
            'siteId' => $site->id,
            'uri' => CacheRequestService::CACHED_INCLUDE_PATH . '?' . http_build_query([
                'action' => CacheRequestService::CACHED_INCLUDE_ACTION,
                'index' => $index,
            ]),
        ]);
        $requestUri = new SiteUriModel([
            'siteId' => $site->id,
            'uri' => $siteUri->uri . '&extra=1',
        ]);
        $generator = new LocalGenerator();

        $generator->generateUris([$requestUri], queue: false);

        expect($generator->generated)->toBe(1)
            ->and(Blitz::$plugin->cacheStorage->get($siteUri))->toBeNull()
            ->and(CacheRecord::find()->where($siteUri->toArray())->exists())->toBeFalse();

        $generator->generateUris([$siteUri], queue: false);

        expect(Blitz::$plugin->cacheStorage->get($siteUri))->toContain('Cached include content')
            ->and(CacheRecord::find()->where($siteUri->toArray())->exists())->toBeTrue();
    } finally {
        if ($siteUri !== null) {
            Blitz::$plugin->cacheStorage->deleteUris([$siteUri]);
            CacheRecord::deleteAll($siteUri->toArray());
        }
        if ($includeId !== null) {
            IncludeRecord::deleteAll(['id' => $includeId]);
        }
        unlink($templatePath);
    }
});
