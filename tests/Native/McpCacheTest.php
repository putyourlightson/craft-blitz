<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Mcp\Attributes\RequiresPermission;
use CraftCms\Cms\Mcp\CapabilityRegistry;
use Illuminate\Support\Facades\Queue;
use Mcp\Server\Capability\Discovery\DocBlockParser;
use Mcp\Server\Capability\Discovery\SchemaGenerator;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Mcp\Capabilities\CacheTools;
use PutYourLightsOn\Blitz\Queue\GeneratePages;
use PutYourLightsOn\Blitz\Settings;
use ReflectionMethod;

require_once __DIR__ . '/CraftTestCase.php';

class McpCacheTest extends CraftTestCase
{
    public function testBlitzRegistersAllToolsWithPermissionsAndSchemas(): void
    {
        $registry = app(CapabilityRegistry::class);
        self::assertContains(CacheTools::class, $registry->types());
        $tools = array_filter($registry->definitions()->getTools(), fn($tool) => $tool->handler[0] === CacheTools::class);
        self::assertCount(26, $tools);
        foreach ($tools as $name => $tool) {
            self::assertStringStartsWith('blitz.', $name);
            self::assertNotEmpty(new ReflectionMethod(...$tool->handler)->getAttributes(RequiresPermission::class));
            self::assertSame(in_array($name, ['blitz.status', 'blitz.tags'], true), $tool->tool->annotations?->readOnlyHint === true);
        }

        $generator = new SchemaGenerator(new DocBlockParser());
        $urls = $generator->generate(new ReflectionMethod(CacheTools::class, 'refreshUrls'))['properties']['urls'];
        self::assertSame('string', $urls['items']['type']);
        self::assertSame(1, $urls['minItems']);
        $site = $generator->generate(new ReflectionMethod(CacheTools::class, 'refreshSite'))['properties']['siteId'];
        self::assertSame(1, $site['minimum']);
    }

    public static function invalidLists(): iterable
    {
        $methods = ['flushTagged', 'flushUrls', 'clearUrls', 'clearTagged', 'generateUrls', 'generateTagged',
            'purgeUrls', 'purgeTagged', 'refreshUrls', 'refreshTagged'];
        foreach ($methods as $method) {
            foreach ([[], [''], ['   '], [null], [['nested']], [42]] as $i => $values) {
                yield "$method $i" => [$method, $values];
            }
        }
    }

    #[DataProvider('invalidLists')]
    public function testRejectsMalformedLists(string $method, array $values): void
    {
        $this->expectException(ToolCallException::class);
        app(CacheTools::class)->$method($values);
    }

    public function testInvalidSiteIdsAreRejected(): void
    {
        $this->expectException(ToolCallException::class);
        app(CacheTools::class)->refreshSite(-1);
    }

    public function testGenerationEnqueuesWorkWithoutRunningIt(): void
    {
        $settings = app(Settings::class);
        $settings->cachingEnabled = true;
        $settings->customSiteUris = [['siteId' => 1, 'uri' => 'mcp-generation']];
        self::assertTrue(app(CacheTools::class)->generate()['success']);
        Queue::assertPushed(GeneratePages::class, 1);
    }

    public function testGenerationRejectsRequestsWhenCachingIsDisabled(): void
    {
        app(Settings::class)->cachingEnabled = false;
        $this->expectException(ToolCallException::class);
        app(CacheTools::class)->generate();
    }
}
