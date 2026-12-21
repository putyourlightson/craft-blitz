<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Site\Sites;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Http\Controllers\CacheController;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\PageCache;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require_once __DIR__ . '/CraftTestCase.php';

class CacheApiTest extends CraftTestCase
{
    private const string KEY = 'blitz-fixture-key';

    public static function keys(): array
    {
        return [
            'form key' => [['key' => self::KEY], [], true],
            'Authorization bearer' => [[], ['HTTP_AUTHORIZATION' => 'Bearer ' . self::KEY], true],
            'Craft Authorization bearer' => [[], ['HTTP_X_CRAFT_AUTHORIZATION' => 'Bearer ' . self::KEY], true],
            'Craft header takes precedence' => [[], ['HTTP_AUTHORIZATION' => 'Bearer wrong', 'HTTP_X_CRAFT_AUTHORIZATION' => 'Bearer ' . self::KEY], true],
            'incorrect key' => [['key' => 'wrong'], [], false],
            'missing key' => [[], [], false],
            'array key' => [['key' => [self::KEY]], [], false],
            'boolean key' => [['key' => true], [], false],
        ];
    }

    #[DataProvider('keys')]
    public function testCacheApiAuthenticatesKeys(array $params, array $headers, bool $accepted): void
    {
        app(Settings::class)->apiKey = self::KEY;
        $request = Request::create('https://blitz-tests.example.test/actions/blitz/cache/clear', 'POST', $params, server: $headers);
        $response = $this->authorizationStatus($request, 'clear');

        self::assertSame($accepted ? 200 : 403, $response);
    }

    public function testControlPanelActionRequiresPermissionEvenWithAnApiKey(): void
    {
        app(Settings::class)->apiKey = self::KEY;
        $request = Request::create('https://blitz-tests.example.test/admin/actions/blitz/cache/clear', 'POST', [
            'key' => self::KEY,
        ]);
        $request->setUserResolver(fn() => new class {
            public function can(string $permission): bool
            {
                TestCase::assertSame('blitz:clear', $permission);

                return false;
            }
        });

        self::assertSame(403, $this->authorizationStatus($request, 'clear'));
    }

    public function testTheRegisteredActionRouteAcceptsTheQueryStringKey(): void
    {
        app(Settings::class)->apiKey = self::KEY;

        $this->getJson('/actions/blitz/cache/clear?key=' . self::KEY)->assertOk()->assertJson(['success' => true]);
    }

    public function testRefreshingAnExcludedUriClearsThePageAndFlushesItsRecord(): void
    {
        $settings = app(Settings::class);
        $settings->apiKey = self::KEY;
        $settings->excludedUriPatterns = [['uriPattern' => '^excluded-page$']];
        $siteId = app(Sites::class)->getPrimarySite()->id;
        $siteUri = new SiteUri(['siteId' => $siteId, 'uri' => 'excluded-page']);
        $cache = app(PageCache::class);
        $cache->save($siteUri, 'page', [], null, null);

        $request = Request::create('https://blitz-tests.example.test/actions/blitz/cache/refresh-page', 'POST', [
            'key' => self::KEY,
            'siteId' => $siteId,
            'uri' => $siteUri->uri,
        ]);

        self::assertSame(200, $this->authorizationStatus($request, 'refresh-page'));
        self::assertNull($cache->get($siteUri, false));
        self::assertFalse(DB::table('blitz_caches')->where('uri', $siteUri->uri)->exists());
    }

    public function testScopedUtilityFormsRefreshMultilineUrlsAndTypedTags(): void
    {
        app(Settings::class)->apiKey = self::KEY;
        $site = app(Sites::class)->getPrimarySite();
        $cache = app(PageCache::class);
        $paths = ['scoped-utility-first', 'scoped-utility-second', 'scoped-utility-tagged'];
        $uris = array_map(fn(string $path) => new SiteUri(['siteId' => $site->id, 'uri' => $path]), $paths);
        foreach ($uris as $uri) {
            $cache->save($uri, 'Page', $uri->uri === $paths[2] ? ['utility,typed'] : [], null, null);
        }
        $base = rtrim($site->getBaseUrl(), '/');

        $this->postJson('/actions/blitz/cache/refresh-urls', [
            'key' => self::KEY,
            'refresh-urls' => ['urls' => "$base/{$paths[0]}\n$base/{$paths[1]}"],
        ])->assertOk();
        self::assertNull($cache->get($uris[0], false));
        self::assertNull($cache->get($uris[1], false));
        self::assertSame('Page', $cache->get($uris[2], false));

        $this->postJson('/actions/blitz/cache/refresh-tagged', [
            'key' => self::KEY,
            'refresh-tagged' => ['tags' => ['utility,typed']],
        ])->assertOk();
        self::assertNull($cache->get($uris[2], false));
    }

    private function authorizationStatus(Request $request, string $operation): int
    {
        try {
            return app(CacheController::class)($request, $operation)->getStatusCode();
        } catch (HttpExceptionInterface $exception) {
            return $exception->getStatusCode();
        }
    }
}
