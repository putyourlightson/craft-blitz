<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Jobs\UpdateElementSlugsAndUris;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Structure\Structures;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Element\QueryDependencies;
use PutYourLightsOn\Blitz\Element\TrackedQueries;
use PutYourLightsOn\Blitz\Events\PagesRefreshing;
use PutYourLightsOn\Blitz\Http\Middleware\ReadPageCache;
use PutYourLightsOn\Blitz\Queue\ElementExpiryDates;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\PageCache;

require_once __DIR__ . '/CraftTestCase.php';

class TrackedQueryTest extends CraftTestCase
{
    private Section $section;
    private EntryType $entryType;
    private int $siteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siteId = app(Sites::class)->getPrimarySite()->id;
        $suffix = bin2hex(random_bytes(4));
        $this->entryType = new EntryType(['name' => "Blitz $suffix", 'handle' => "blitz$suffix"]);
        self::assertTrue(app(EntryTypes::class)->saveEntryType($this->entryType));

        $this->section = new Section([
            'name' => "Blitz $suffix",
            'handle' => "blitz$suffix",
            'type' => SectionType::Channel,
            'entryTypes' => [$this->entryType],
            'siteSettings' => [
                new SectionSiteSettings(['siteId' => $this->siteId, 'hasUrls' => false]),
            ],
        ]);
        self::assertTrue(app(Sections::class)->saveSection($this->section));
    }

    public function testElementEnteringTheWindowBeforeAPaginatedPageInvalidatesTheCachedPage(): void
    {
        $new = $this->entry('inactive');
        $this->entry('match-one');
        $this->entry('match-two');
        $listing = new SiteUri(['siteId' => $this->siteId, 'uri' => 'tracked-query-page']);
        $this->cachePage($listing, Entry::find()->sectionId($this->section->id)
            ->slug('match-*')->orderBy('id', 'asc')->limit(1)->offset(1));

        $new->slug = 'match-earliest';
        self::assertTrue(app(Elements::class)->saveElement($new));

        $affected = app(TrackedQueries::class)->affectedUris($new, []);
        self::assertContains($listing->uri, array_column($affected, 'uri'));
    }

    public function testElementOutsideTheOriginalWindowDoesNotInvalidateTheCachedPage(): void
    {
        $this->entry('match-one');
        $this->entry('match-two');
        $outside = $this->entry('match-three');
        $listing = new SiteUri(['siteId' => $this->siteId, 'uri' => 'bounded-query-page']);
        $this->cachePage($listing, Entry::find()->sectionId($this->section->id)
            ->slug('match-*')->orderBy('id', 'asc')->limit(1)->offset(1));

        self::assertSame([], app(TrackedQueries::class)->affectedUris($outside, []));
    }

    public function testSavedElementLeavingTheQueryClearsThePageThroughTheNativeListener(): void
    {
        $entry = $this->entry('match-one');
        $listing = new SiteUri(['siteId' => $this->siteId, 'uri' => 'changed-query-page']);
        $this->cachePage($listing, Entry::find()->sectionId($this->section->id)->slug('match-*'));

        app(Settings::class)->refreshCacheEnabled = true;
        $entry->slug = 'no-longer-matches';
        self::assertTrue(app(Elements::class)->saveElement($entry));
        self::assertNull(app(PageCache::class)->get($listing, compressed: false));
    }

    public static function saveRefreshModes(): array
    {
        return [
            'unchanged' => [true, false, false],
            'refresh unchanged' => [true, true, true],
            'non-live changes' => [false, false, false],
            'refresh non-live changes' => [false, true, true],
        ];
    }

    #[DataProvider('saveRefreshModes')]
    public function testAutomaticRefreshRespectsTheSaveSettings(bool $enabled, bool $refresh, bool $cleared): void
    {
        $entry = $this->entry('save-settings');
        $entry->enabled = $enabled;
        self::assertTrue(app(Elements::class)->saveElement($entry));
        $entry = Entry::find()->id($entry->id)->siteId($this->siteId)->status(null)->one();
        self::assertInstanceOf(Entry::class, $entry);
        $cache = app(PageCache::class);
        $listing = new SiteUri(['siteId' => $this->siteId, 'uri' => 'save-settings-cache']);
        $cache->save($listing, 'Page', ['element::' . $entry->id], null, null);
        $settings = app(Settings::class);
        $settings->refreshCacheEnabled = true;
        $settings->refreshCacheWhenElementSavedUnchanged = $enabled && $refresh;
        $settings->refreshCacheWhenElementSavedNotLive = !$enabled && $refresh;

        if (!$enabled) {
            $entry->slug = 'changed-disabled-slug';
        }
        self::assertTrue(app(Elements::class)->saveElement($entry));
        self::assertSame($cleared ? null : 'Page', $cache->get($listing, false));
    }

    public function testRolledBackElementSaveLeavesTheCachedPageIntact(): void
    {
        $entry = $this->entry('before-rollback');
        $listing = new SiteUri(['siteId' => $this->siteId, 'uri' => 'rollback-listing']);
        $cache = app(PageCache::class);
        $cache->save($listing, 'Page', ['element::' . $entry->id], null, null);
        app(Settings::class)->refreshCacheEnabled = true;

        DB::beginTransaction();
        try {
            $entry->slug = 'after-rollback';
            self::assertTrue(app(Elements::class)->saveElement($entry));
            self::assertSame('Page', $cache->get($listing, false));
        } finally {
            DB::rollBack();
        }

        self::assertSame('Page', $cache->get($listing, false));
        $entry->slug = 'after-commit';
        self::assertTrue(app(Elements::class)->saveElement($entry));
        self::assertNull($cache->get($listing, false));
    }

    public function testTheCraftHttpPipelineWritesServesAndInvalidatesAQueryPage(): void
    {
        $entry = $this->entry('before-update');
        $path = 'blitz-query-fixture';
        $renders = 0;
        Route::get($path, function() use (&$renders) {
            $renders++;
            $entries = Entry::find()->sectionId($this->section->id)->slug('before-*')->all();

            return response(count($entries) . ' matches');
        })->middleware(['craft', 'craft.web'])->withLazySession();

        $settings = app(Settings::class);
        $settings->cachingEnabled = true;
        $settings->refreshCacheEnabled = true;
        $settings->outputComments = false;

        $this->get('/' . $path)->assertOk()->assertSee('1 matches');
        self::assertSame(1, $renders);
        self::assertTrue(DB::table('blitz_caches')->where('uri', $path)->exists());
        $this->get('/' . $path)->assertOk()->assertSee('1 matches');
        self::assertSame(1, $renders);

        $entry->slug = 'after-update';
        self::assertTrue(app(Elements::class)->saveElement($entry));
        $this->get('/' . $path)->assertOk()->assertSee('0 matches');
        self::assertSame(2, $renders);

        $entry->slug = 'before-again';
        self::assertTrue(app(Elements::class)->saveElement($entry));
        $this->get('/' . $path)->assertOk()->assertSee('1 matches');
        self::assertSame(3, $renders);
    }

    public static function structureRefreshModes(): array
    {
        return [
            'reorder with refresh' => [true, false],
            'reorder without refresh' => [false, false],
            'reparent with refresh' => [true, true],
            'reparent without refresh' => [false, true],
        ];
    }

    #[DataProvider('structureRefreshModes')]
    public function testStructureMovesRespectTheRefreshSettingAndRefreshOnce(bool $enabled, bool $reparent): void
    {
        $this->section->type = SectionType::Structure;
        $sections = app(Sections::class);
        self::assertTrue($sections->saveSection($this->section));
        $structureId = $sections->getSectionById($this->section->id)->structureId;
        self::assertNotNull($structureId);
        $first = $this->entry('first');
        $second = $this->entry('second');

        $menu = new SiteUri(['siteId' => $this->siteId, 'uri' => 'structure-menu']);
        $this->cachePage($menu, Entry::find()->sectionId($this->section->id)->orderBy('lft', 'asc')->limit(1));
        $refreshes = 0;
        Event::listen(PagesRefreshing::class, function(PagesRefreshing $event) use ($menu, &$refreshes): void {
            if (array_any($event->siteUris, fn(SiteUri $uri) => $uri->siteId === $menu->siteId && $uri->uri === $menu->uri)) {
                $refreshes++;
            }
        });
        $settings = app(Settings::class);
        $settings->refreshCacheEnabled = true;
        $settings->refreshCacheWhenElementMovedInStructure = $enabled;
        $structures = app(Structures::class);
        self::assertTrue($reparent
            ? $structures->append($structureId, $first, $second)
            : $structures->moveBefore($structureId, $second, $first));
        self::assertSame($enabled ? null : 'listing', app(PageCache::class)->get($menu, false));
        self::assertSame($enabled ? 1 : 0, $refreshes);
    }

    public function testCraftUriUpdatesRetireTheOldPageAndItsQueryVariants(): void
    {
        $this->section->setSiteSettings([new SectionSiteSettings([
            'siteId' => $this->siteId,
            'hasUrls' => true,
            'uriFormat' => '{slug}',
        ])]);
        self::assertTrue(app(Sections::class)->saveSection($this->section));
        $entry = $this->entry('previous-slug');
        self::assertSame('previous-slug', $entry->uri);
        $cache = app(PageCache::class);
        foreach (['previous-slug', 'previous-slug?page=2', 'previous-slug-extra'] as $path) {
            $cache->save(new SiteUri(['siteId' => $this->siteId, 'uri' => $path]), 'Page', [], null, null);
        }

        app(Settings::class)->refreshCacheEnabled = true;
        $entry->slug = 'replacement-slug';
        app(Elements::class)->updateElementSlugAndUri($entry);

        self::assertSame('replacement-slug', $entry->uri);
        foreach (['previous-slug', 'previous-slug?page=2'] as $path) {
            self::assertNull($cache->get(new SiteUri(['siteId' => $this->siteId, 'uri' => $path]), false));
            self::assertFalse(DB::table('blitz_caches')->where('uri', $path)->exists());
        }
        self::assertSame('Page', $cache->get(new SiteUri(['siteId' => $this->siteId, 'uri' => 'previous-slug-extra']), false));

        $new = new SiteUri(['siteId' => $this->siteId, 'uri' => 'replacement-slug']);
        $cache->save($new, 'New page', ['element::' . $entry->id], null, null);
        app(Elements::class)->updateElementSlugAndUri($entry);
        self::assertSame('New page', $cache->get($new, false));
    }

    public function testDeletingAnEntryRetiresItsPageEvenWithoutTrackedDependencies(): void
    {
        $this->section->setSiteSettings([new SectionSiteSettings([
            'siteId' => $this->siteId,
            'hasUrls' => true,
            'uriFormat' => '{slug}',
        ])]);
        self::assertTrue(app(Sections::class)->saveSection($this->section));
        $entry = $this->entry('to-delete');
        $cache = app(PageCache::class);
        $page = new SiteUri(['siteId' => $this->siteId, 'uri' => 'to-delete']);
        $variant = new SiteUri(['siteId' => $this->siteId, 'uri' => 'to-delete?page=2']);
        $listing = new SiteUri(['siteId' => $this->siteId, 'uri' => 'delete-listing']);
        $cache->save($page, 'Page', [], null, null);
        $cache->save($variant, 'Page two', [], null, null);
        $this->cachePage($listing, Entry::find()->sectionId($this->section->id));

        app(Settings::class)->refreshCacheEnabled = true;
        self::assertTrue(app(Elements::class)->deleteElement($entry));
        self::assertNull($cache->get($page, false));
        self::assertNull($cache->get($variant, false));
        self::assertNull($cache->get($listing, false));
    }

    public function testScheduledEntryEnteringAQueryInvalidatesAnEmptyListing(): void
    {
        $entry = $this->entry('scheduled-entry');
        $entry->postDate = now()->addHours(2);
        self::assertTrue(app(Elements::class)->saveElement($entry));
        app(ElementExpiryDates::class)->save($entry);

        $listing = new SiteUri(['siteId' => $this->siteId, 'uri' => 'scheduled-listing']);
        $expiredPage = new SiteUri(['siteId' => $this->siteId, 'uri' => 'unrelated-expired-page']);
        app(PageCache::class)->save($expiredPage, 'Expired page', [], now()->addHour(), null);
        $this->cachePage($listing, Entry::find()->sectionId($this->section->id));
        self::assertSame('listing', app(PageCache::class)->get($listing, false));

        Date::setTestNow(now()->addHours(3));
        try {
            app(ElementExpiryDates::class)->refresh();
            self::assertNull(app(PageCache::class)->get($listing, false));
            self::assertSame('Expired page', app(PageCache::class)->get($expiredPage, false));
            app(ElementExpiryDates::class)->refresh(includeExpiredPages: true);
            self::assertNull(app(PageCache::class)->get($expiredPage, false));
        } finally {
            Date::setTestNow();
        }
    }

    public function testCraftsQueuedDescendantUpdateRetiresTheOldPageAndSkipsAnUnchangedRetry(): void
    {
        [$parent, $first, $second] = $this->descendantUriFixture();
        $cache = app(PageCache::class);
        $paths = [$first->uri, $second->uri, $first->uri . '?page=2'];
        foreach ($paths as $path) {
            $cache->save(new SiteUri(['siteId' => $this->siteId, 'uri' => $path]), 'Old path', [], null, null);
        }
        $menu = new SiteUri(['siteId' => $this->siteId, 'uri' => 'descendant-menu']);
        $cache->save($menu, 'Menu', ['element::' . $first->id, 'element::' . $second->id], null, null);

        $job = $this->renameParent($parent, $first);
        $refreshes = [];
        Event::listen(PagesRefreshing::class, function(PagesRefreshing $event) use (&$refreshes): void {
            $refreshes[] = $event;
        });
        $queue = new SyncQueue();
        $queue->setContainer($this->app);
        $queue->push($job);

        self::assertCount(2, $refreshes);
        $retired = array_column([...$refreshes[0]->retiredUris, ...$refreshes[1]->retiredUris], 'uri');
        self::assertEqualsCanonicalizing($paths, $retired);
        self::assertEqualsCanonicalizing(
            ['descendant-menu', 'after-parent/child-path', 'after-parent/second-child'],
            array_values(array_unique(array_column([...$refreshes[0]->siteUris, ...$refreshes[1]->siteUris], 'uri'))),
        );
        foreach ($paths as $path) {
            self::assertNull($cache->get(new SiteUri(['siteId' => $this->siteId, 'uri' => $path]), false));
        }
        self::assertNull($cache->get($menu, false));

        $new = new SiteUri(['siteId' => $this->siteId, 'uri' => 'after-parent/child-path']);
        $cache->save($new, 'New path', ['element::' . $first->id], null, null);
        $queue->push($job);
        self::assertSame('New path', $cache->get($new, false));
        self::assertCount(2, $refreshes);
    }

    public function testScalarQueryRetainsItsNativeFallbackTags(): void
    {
        $this->entry('match-one');
        $collector = app(CacheDependencyCollector::class);
        request()->attributes->set(ReadPageCache::URI_ATTRIBUTE, new SiteUri(['siteId' => $this->siteId, 'uri' => 'count-page']));
        $scope = $collector->start(withNextStatusChange: false);
        try {
            self::assertSame(1, Entry::find()->sectionId($this->section->id)->count());
        } finally {
            $collector->stop($scope);
        }

        [$tags, $queries] = app(QueryDependencies::class)->resolve($scope->getTags());
        self::assertSame([], $queries);
        self::assertSame($scope->getTags(), $tags);
    }

    public function testExcludedCriteriaUseCraftTagsWithoutPersistingTheValues(): void
    {
        app(Settings::class)->excludedTrackedElementQueryParams = ['slug'];
        $entry = $this->entry('hidden-criterion');
        $collector = app(CacheDependencyCollector::class);
        request()->attributes->set(ReadPageCache::URI_ATTRIBUTE, new SiteUri(['siteId' => $this->siteId, 'uri' => 'excluded-criterion']));
        $scope = $collector->start(withNextStatusChange: false);
        try {
            self::assertCount(1, Entry::find()->sectionId($this->section->id)->slug($entry->slug)->all());
        } finally {
            $collector->stop($scope);
        }

        [$tags, $queries] = app(QueryDependencies::class)->resolve($scope->getTags());
        self::assertSame([], $queries);
        self::assertSame($scope->getTags(), $tags);
    }

    public function testSiteScopedReplayAndCrossSiteDateUpdatedOrdering(): void
    {
        $sites = app(Sites::class);
        $site = new Site([
            'name' => 'Blitz Secondary',
            'handle' => 'secondary' . bin2hex(random_bytes(4)),
            'groupId' => $sites->getPrimarySite()->groupId,
            'language' => 'en-US',
            'baseUrl' => 'https://blitz-tests.example.test/secondary/',
        ]);
        self::assertTrue($sites->saveSite($site));
        $this->section->setSiteSettings([
            ...array_values($this->section->getSiteSettings()),
            new SectionSiteSettings(['siteId' => $site->id, 'hasUrls' => false]),
        ]);
        self::assertTrue(app(Sections::class)->saveSection($this->section));
        $entry = $this->entry('cross-site-entry');

        $case = [
            'by-id' => 'id',
            'by-date' => 'dateUpdated',
        ];
        foreach ($case as $uri => $order) {
            $listing = new SiteUri(['siteId' => $site->id, 'uri' => $uri]);
            $this->cachePage($listing, Entry::find()->sectionId($this->section->id)
                ->siteId($site->id)->orderBy($order, 'asc')->limit(1));
        }

        $affected = app(TrackedQueries::class)->affectedUris($entry, []);
        self::assertSame(['by-date'], array_values(array_intersect(['by-id', 'by-date'], array_column($affected, 'uri'))));

        $entry->enabled = false;
        self::assertTrue(app(Elements::class)->saveElement($entry));
        $listing = new SiteUri(['siteId' => $site->id, 'uri' => 'secondary-public-entries']);
        $this->cachePage($listing, Entry::find()->sectionId($this->section->id)->siteId($site->id));

        app(Settings::class)->refreshCacheEnabled = true;
        $entry->enabled = true;
        self::assertTrue(app(Elements::class)->saveElement($entry));
        self::assertNull(app(PageCache::class)->get($listing, false));
    }

    /** @return array{Entry, Entry, Entry} */
    private function descendantUriFixture(): array
    {
        $this->section->type = SectionType::Structure;
        $this->section->setSiteSettings([new SectionSiteSettings([
            'siteId' => $this->siteId,
            'hasUrls' => true,
            'uriFormat' => "{parent ? parent.uri ~ '/' : ''}{slug}",
        ])]);
        $sections = app(Sections::class);
        self::assertTrue($sections->saveSection($this->section));
        $structureId = $sections->getSectionById($this->section->id)->structureId;
        self::assertNotNull($structureId);
        $parent = $this->entry('before-parent');
        $children = [$this->entry('child-path'), $this->entry('second-child')];
        $elements = app(Elements::class);
        foreach ($children as $index => $child) {
            self::assertTrue(app(Structures::class)->append($structureId, $child, $parent));
            $child = $elements->getElementById($child->id, Entry::class, $this->siteId);
            self::assertInstanceOf(Entry::class, $child);
            $elements->updateElementSlugAndUri($child);
            self::assertSame('before-parent/' . $child->slug, $child->uri);
            $children[$index] = $child;
        }

        return [$parent, ...$children];
    }

    private function renameParent(Entry $parent, Entry $child): UpdateElementSlugsAndUris
    {
        Queue::fake();
        app(Settings::class)->refreshCacheEnabled = true;
        $parent->slug = 'after-parent';
        self::assertTrue(app(Elements::class)->saveElement($parent));
        $job = Queue::pushed(UpdateElementSlugsAndUris::class)
            ->first(fn(UpdateElementSlugsAndUris $job) => in_array($child->id, (array)$job->elementId, true));
        self::assertInstanceOf(UpdateElementSlugsAndUris::class, $job);

        return $job;
    }

    private function entry(string $slug): Entry
    {
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'siteId' => $this->siteId,
            'title' => ucfirst($slug),
            'slug' => $slug,
            'postDate' => now()->subHour(),
        ]);

        self::assertTrue(app(Elements::class)->saveElement($entry));

        return $entry;
    }

    private function cachePage(SiteUri $siteUri, ElementQuery $query): void
    {
        app()->forgetInstance(QueryDependencies::class);
        request()->attributes->set(ReadPageCache::URI_ATTRIBUTE, $siteUri);
        $collector = app(CacheDependencyCollector::class);
        $scope = $collector->start(withNextStatusChange: false);
        try {
            $query->all();
        } finally {
            $collector->stop($scope);
        }

        [$tags, $queries] = app(QueryDependencies::class)->resolve($scope->getTags());
        self::assertCount(1, $queries);
        app(PageCache::class)->save($siteUri, 'listing', $tags, null, null, $queries);
        $id = DB::table('blitz_caches')->where('uri', $siteUri->uri)->value('id');
        self::assertTrue(DB::table('blitz_elementquerycaches')->where('cacheId', $id)->exists());
    }
}
