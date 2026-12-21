<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\View\HtmlStack;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Purge\CloudflarePurger;
use PutYourLightsOn\Blitz\Queue\DriverQueue;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\CacheStorage;
use PutYourLightsOn\Blitz\Storage\DatabaseStorage;
use PutYourLightsOn\Blitz\Storage\Includes;
use PutYourLightsOn\Blitz\Storage\PageCache;
use PutYourLightsOn\Blitz\Twig\Variables\Blitz;

require_once __DIR__ . '/CraftTestCase.php';

class BlitzVariableTest extends CraftTestCase
{
    public function testAjaxCachedIncludeUsesTheConfiguredPathParamAndWrapper(): void
    {
        $this->bindRequest();
        $settings = app(Settings::class);
        $settings->ssiEnabled = true;
        $settings->cachedIncludePathParam = 'includePath';
        $markup = (string)app(Blitz::class)->includeCached('test', ['id' => 1], [
            'requestType' => 'ajax',
            'wrapperElement' => 'div',
            'wrapperClass' => 'test',
            'placeholder' => 'Loading…',
            'property' => 'test',
        ]);
        $siteId = app(Sites::class)->getCurrentSite()->id;
        $index = app(Includes::class)->remember($siteId, 'test', ['id' => 1]);
        $uri = Includes::CACHED_PREFIX . $index;

        self::assertStringStartsWith('<div', $markup);
        self::assertStringContainsString('class="test blitz-inject"', $markup);
        self::assertStringContainsString('data-blitz-property="test"', $markup);
        self::assertStringContainsString('Loading…', $markup);
        self::assertStringContainsString("/$uri?includePath=$uri", $markup);
        self::assertMatchesRegularExpression('/\bdata-blitz-params(?:=""|(?=\s|>))/', $markup);
        self::assertTrue(DB::table('blitz_includes')->where('index', $index)->exists());
    }

    public function testDynamicIncludesRegisterTheScriptOnceAndKeepSlashesInTheParameters(): void
    {
        $this->bindRequest();
        $variable = app(Blitz::class);
        $variable->includeDynamic('test');
        $markup = (string)$variable->fetchUri('test', ['action' => 'x/y/z']);
        $assets = app(HtmlStack::class)->bodyEndHtml();

        self::assertStringContainsString('data-blitz-params="action=x/y/z"', $markup);
        self::assertSame(1, substr_count($assets, 'blitzInjectScript.js'));
    }

    public function testCustomEventRegistersTheScriptInline(): void
    {
        $this->bindRequest();
        app(Settings::class)->injectScriptEvent = 'load';

        app(Blitz::class)->includeDynamic('test');

        $assets = app(HtmlStack::class)->bodyEndHtml();
        self::assertStringContainsString('<script', $assets);
        self::assertStringContainsString("const injectScriptEvent = 'load'", $assets);
    }

    public function testCsrfInputUsesAPlaceholderForPageRequestsAndANativeInputForAjax(): void
    {
        $this->bindRequest();
        self::assertStringContainsString('id="blitz-inject-1"', (string)app(Blitz::class)->csrfInput());

        $request = $this->bindRequest();
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $session = new Store('blitz-test', new ArraySessionHandler(1));
        $session->start();
        $request->setLaravelSession($session);
        $this->app->instance('session', $session);

        $markup = (string)app(Blitz::class)->csrfInput();
        self::assertStringContainsString('name="_token"', $markup);
        self::assertStringNotContainsString('blitz-inject', $markup);
    }

    public function testSsiParentsStayUncompressedAndJoinThePurgeWhenAnIncludeChanges(): void
    {
        $settings = app(Settings::class);
        $settings->cachingEnabled = true;
        $settings->ssiEnabled = true;
        $settings->cachePurgerType = CloudflarePurger::class;
        $storage = new DatabaseStorage(true);
        $this->app->instance(CacheStorage::class, $storage);
        $siteId = app(Sites::class)->getPrimarySite()->id;
        $index = app(Includes::class)->remember($siteId, 'test', []);
        $parent = new SiteUri(['siteId' => $siteId, 'uri' => 'ssi-parent']);
        $include = new SiteUri(['siteId' => $siteId, 'uri' => Includes::CACHED_PREFIX . $index]);
        Route::get($parent->uri, fn() => response((string)app(Blitz::class)->includeCached('test')))
            ->middleware(['craft', 'craft.web'])->withLazySession();

        $this->get('/' . $parent->uri)->assertOk()->assertSee($include->uri);
        self::assertNotNull($storage->get($parent));
        self::assertNull($storage->getCompressed($parent));

        app(PageCache::class)->save($include, 'Fragment', [], null, null);
        app(RefreshPages::class)->refresh([$include]);

        self::assertNull($storage->get($include));
        self::assertNotNull($storage->get($parent));
        $queue = app(DriverQueue::class);
        self::assertSame(2, $queue->process('cachePurger', 'purgeUrisWithProgress', function(array $uris) use ($include, $parent) {
            self::assertEqualsCanonicalizing([$include->uri, $parent->uri], array_column($uris, 'uri'));
        }));
    }

    private function bindRequest(): Request
    {
        $request = Request::create('https://blitz-tests.example.test/');
        $this->app->instance('request', $request);

        return $request;
    }
}
