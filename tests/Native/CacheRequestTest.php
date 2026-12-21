<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use Illuminate\Http\Request;
use CraftCms\Cms\Cms;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Http\CacheRequest;
use PutYourLightsOn\Blitz\Http\GenerationRequest;
use PutYourLightsOn\Blitz\Settings;

require_once __DIR__ . '/CraftTestCase.php';

class CacheRequestTest extends CraftTestCase
{
    public static function uncachedPaths(): array
    {
        return [
            'request opted out' => ['/page?no-cache=1'],
            'preview token' => ['/page?token=invalid'],
            'explicit index script' => ['/index.php/page'],
            'period-only path component' => ['/page/.../next'],
            'encoded period-only component' => ['/page/%2E%2E/next'],
        ];
    }

    #[DataProvider('uncachedPaths')]
    public function testUncacheableRequests(string $path): void
    {
        self::assertNull(app(CacheRequest::class)->resolve($this->requestFor($path)));
    }

    public function testGenerationTokenKeepsTheRequestCacheableAndIsBoundToItsUrl(): void
    {
        $request = $this->requestFor('/page');
        $token = GenerationRequest::token($request->fullUrl());
        $request->headers->set(GenerationRequest::HEADER, $token);
        self::assertTrue(GenerationRequest::matches($request));
        self::assertSame('page', app(CacheRequest::class)->resolve($request)?->uri);

        $other = $this->requestFor('/other');
        $other->headers->set(GenerationRequest::HEADER, $token);
        self::assertFalse(GenerationRequest::matches($other));
    }

    public function testAllowedQueryParametersFollowTheConfiguredMode(): void
    {
        $settings = app(Settings::class);
        $settings->includedQueryStringParams = [['queryStringParam' => '.*']];
        $settings->excludedQueryStringParams = [['queryStringParam' => '^(?!sort$|search$).*']];
        $request = $this->requestFor('/page?sort=asc&search=waldo&gclid=123');
        $service = app(CacheRequest::class);

        $settings->queryStringCaching = Settings::QUERY_STRINGS_CACHE_URLS_AS_UNIQUE_PAGES;
        self::assertSame('page?sort=asc&search=waldo', $service->resolve($request)?->uri);
        $settings->queryStringCaching = Settings::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE;
        self::assertSame('page', $service->resolve($request)?->uri);
        $settings->queryStringCaching = Settings::QUERY_STRINGS_DO_NOT_CACHE_URLS;
        self::assertNull($service->resolve($request));
    }

    public function testIncludedAndExcludedUriRulesRespectTheirEnabledState(): void
    {
        $settings = app(Settings::class);
        $settings->includedUriPatterns = [['uriPattern' => '^article/']];
        $settings->excludedUriPatterns = [['uriPattern' => '/draft$', 'enabled' => false]];
        $service = app(CacheRequest::class);
        $request = $this->requestFor('/article/draft');

        self::assertSame('article/draft', $service->resolve($request)?->uri);
        $settings->excludedUriPatterns[0]['enabled'] = true;
        self::assertNull($service->resolve($request));
        $settings->excludedUriPatterns[0]['enabled'] = false;
        $settings->includedUriPatterns[0]['enabled'] = false;
        self::assertNull($service->resolve($request));
    }

    public function testUppercaseIsCacheableUnlessDisallowedAndPagePathsRemainInTheUri(): void
    {
        $settings = app(Settings::class);
        $service = app(CacheRequest::class);
        $request = $this->requestFor('/Archive/page2');

        self::assertSame('Archive/page2', $service->resolve($request)?->uri);
        $settings->onlyCacheLowercaseUris = true;
        self::assertNull($service->resolve($request));
        self::assertSame('archive/page2', $service->resolve($this->requestFor('/archive/page2'))?->uri);
    }

    public function testCraftPaginationRetainsItsOwnCacheKeyInEveryQueryStringMode(): void
    {
        Cms::config()->routing->pageTrigger('pg');
        $settings = app(Settings::class);
        $service = app(CacheRequest::class);
        $request = $this->requestFor('/archive?pg=2');

        foreach ([
            Settings::QUERY_STRINGS_DO_NOT_CACHE_URLS,
            Settings::QUERY_STRINGS_CACHE_URLS_AS_SAME_PAGE,
            Settings::QUERY_STRINGS_CACHE_URLS_AS_UNIQUE_PAGES,
        ] as $mode) {
            $settings->queryStringCaching = $mode;
            self::assertSame('archive?pg=2', $service->resolve($request)?->uri);
        }
        self::assertNull($service->resolve($this->requestFor('/archive?pg[]=2')));
    }

    private function requestFor(string $path): Request
    {
        $request = Request::create('https://blitz-tests.example.test' . $path);
        $this->app->instance('request', $request);

        return $request;
    }
}
