<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Data\CacheOptions;
use PutYourLightsOn\Blitz\Http\GenerationRequest;
use PutYourLightsOn\Blitz\Purge\CloudflarePurger;
use PutYourLightsOn\Blitz\Queue\SiteUris;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\CacheStorage;
use PutYourLightsOn\Blitz\Storage\DatabaseStorage;

require_once __DIR__ . '/CraftTestCase.php';

class WebResponseTest extends CraftTestCase
{
    public static function comments(): array
    {
        return [
            'both' => [true, true, true],
            'disabled' => [false, false, false],
            'cache write only' => [Settings::OUTPUT_COMMENTS_CACHED, true, false],
            'hit only' => [Settings::OUTPUT_COMMENTS_SERVED, false, true],
        ];
    }

    #[DataProvider('comments')]
    public function testResponseCommentsFollowTheConfiguredMode(bool|int $comments, bool $cached, bool $served): void
    {
        $settings = app(Settings::class);
        $settings->outputComments = $comments;
        $settings->cachingEnabled = true;
        $path = 'response-comments-' . bin2hex(random_bytes(4));
        $this->registerPage($path, fn() => response('Page'));

        $first = $this->get("/$path")->assertOk();
        $hit = $this->get("/$path")->assertOk();

        self::assertSame($cached, str_contains($first->getContent(), 'Cached by Blitz'));
        self::assertSame($cached, str_contains($hit->getContent(), 'Cached by Blitz'));
        self::assertSame($served, str_contains($hit->getContent(), 'Served by Blitz'));
        self::assertTrue(DB::table('blitz_caches')->where('uri', $path)->exists());
    }

    public function testJsonAndGzipSurviveACacheHitWithoutHtmlComments(): void
    {
        app(Settings::class)->cachingEnabled = true;
        app(Settings::class)->cacheNonHtmlResponses = true;
        app(Settings::class)->outputComments = true;
        app(Settings::class)->sendPoweredByHeader = true;
        $this->app->instance(CacheStorage::class, new DatabaseStorage(true));
        $path = 'response-gzip.json';
        $this->registerPage($path, fn() => response()->json(['html' => false]));
        $first = $this->get("/$path")->assertOk()->assertExactJson(['html' => false]);

        $hit = $this->get("/$path", ['Accept-Encoding' => 'deflate, gzip'])
            ->assertOk()
            ->assertHeader('Content-Encoding', 'gzip')
            ->assertHeader('Content-Type', 'application/json');
        self::assertStringContainsString('Blitz', $hit->headers->get('X-Powered-By'));
        self::assertSame($first->getContent(), gzdecode($hit->getContent()));
    }

    public function testAnExplicitNoStoreResponseDoesNotGetCached(): void
    {
        app(Settings::class)->cachingEnabled = true;
        $path = 'response-no-store';
        $this->registerPage($path, fn() => response('private', 200, ['Cache-Control' => 'no-store']));

        $response = $this->get("/$path")->assertOk();
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertFalse(DB::table('blitz_caches')->where('uri', $path)->exists());
    }

    public function testOnlySignedGenerationWithTheConfiguredBasicCredentialsRebuildsThePage(): void
    {
        $settings = app(Settings::class);
        $settings->cachingEnabled = true;
        $settings->cacheGeneratorSettings = [
            'useBasicAuth' => true, 'username' => 'fixture', 'password' => 'fixture-password',
        ];
        $path = '/response-basic-auth';
        $this->registerPage(ltrim($path, '/'), fn() => response('Generated page'));
        $uri = DB::table('blitz_caches')->where('uri', ltrim($path, '/'));
        $credentials = 'Basic ' . base64_encode('fixture:fixture-password');

        $this->get($path, ['Authorization' => $credentials])->assertOk();
        self::assertFalse($uri->exists());

        $token = GenerationRequest::token(request()->fullUrl());
        $this->get($path, [GenerationRequest::HEADER => $token, 'Authorization' => 'Bearer fixture'])->assertOk();
        self::assertFalse($uri->exists());
        $this->get($path, [GenerationRequest::HEADER => $token, 'Authorization' => 'Basic ' . base64_encode('fixture:incorrect')])->assertOk();
        self::assertFalse($uri->exists());

        $this->get($path, [GenerationRequest::HEADER => $token, 'Authorization' => $credentials])->assertOk();
        self::assertTrue($uri->exists());
    }

    public function testUncachedPagesUseTheConfiguredDefaultPolicy(): void
    {
        app(Settings::class)->cachingEnabled = false;
        app(Settings::class)->defaultCacheControlHeader = 'no-store, private';
        $this->registerPage('response-uncached', fn() => response('Page'));

        $this->get('/response-uncached')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function testCloudflareAndEsiHeadersSurviveACacheHit(): void
    {
        $settings = app(Settings::class);
        $settings->cachingEnabled = true;
        $settings->esiEnabled = true;
        $settings->cachePurgerType = CloudflarePurger::class;
        $settings->cachePurgerSettings = ['purgeBySiteTag' => true];
        $siteTag = 'blitz-site-' . app(Sites::class)->getPrimarySite()->uid;
        $path = 'response-cloudflare';
        $renders = 0;
        $this->registerPage($path, function() use (&$renders) {
            $renders++;
            app(CacheOptions::class)->tags(['element::12', 'news', "invalid\r\ntag"]);

            return response('Page');
        });

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->get("/$path")->assertOk()
                ->assertHeader('Cache-Tag', "news,$siteTag")
                ->assertHeader('Surrogate-Control', 'content="ESI/1.0"');
        }
        self::assertSame(1, $renders);
    }

    public function testPaginatedPagesKeepSeparateBodiesAndOnlyTheListingRegistersPagesToWarm(): void
    {
        app(Settings::class)->cachingEnabled = true;
        $this->registerPage('response-paginated', function() {
            app(CacheOptions::class)->paginate(3);

            return response('Page ' . request()->integer('page', 1));
        });

        $this->get('/response-paginated')->assertOk()->assertSee('Page 1');
        $this->get('/response-paginated?page=2')->assertOk()->assertSee('Page 2');
        $this->get('/response-paginated')->assertOk()->assertSee('Page 1');

        $registered = array_column(app(SiteUris::class)->all(), 'uri');
        self::assertContains('response-paginated?page=3', $registered);
        self::assertNull(DB::table('blitz_caches')->where('uri', 'response-paginated?page=2')->value('paginate'));
        self::assertSame(3, DB::table('blitz_caches')->where('uri', 'response-paginated')->value('paginate'));
    }

    private function registerPage(string $path, callable $response): void
    {
        Route::get($path, $response)->middleware(['craft', 'craft.web'])->withLazySession();
    }
}
