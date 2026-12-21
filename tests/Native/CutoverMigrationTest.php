<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PutYourLightsOn\Blitz\Dashboard\Widgets\CacheWidget;
use PutYourLightsOn\Blitz\Storage\FileStorage;

class CutoverMigrationTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public static function configStates(): array
    {
        return [
            'read-only' => [true, false, false],
            'pending YAML' => [false, true, false],
            'writable' => [false, false, false],
            'page table already exists' => [true, false, true],
        ];
    }

    #[DataProvider('configStates')]
    public function testCutoverUpdatesWidgetWithoutChangingCache(bool $readOnly, bool $pending, bool $hasPageTable): void
    {
        $container = new Container();
        $previousContainer = Container::getInstance();
        $previousFacadeApplication = Facade::getFacadeApplication();
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        try {
            $schema = Mockery::mock(SchemaBuilder::class);
            $schema->shouldReceive('hasTable')->once()->with('blitz_cachedpages')->andReturn($hasPageTable);
            if (!$hasPageTable) {
                $schema->shouldReceive('create')->once()->with('blitz_cachedpages', Mockery::type(\Closure::class));
            }
            $schema->shouldReceive('dropIfExists')->once()->with('blitz_elementfieldcaches');
            $schema->shouldReceive('dropIfExists')->once()->with('blitz_elementqueryfields');
            Schema::swap($schema);
            $database = Mockery::mock(DatabaseManager::class);
            $widgets = Mockery::mock(Builder::class);
            $database->shouldReceive('table')->once()->with(Table::WIDGETS)->andReturn($widgets);
            $widgets->shouldReceive('where')->once()
                ->with('type', 'putyourlightson\\blitz\\widgets\\CacheWidget')->andReturnSelf();
            $widgets->shouldReceive('update')->once()
                ->with(['type' => CacheWidget::class])->andReturn(1);
            DB::swap($database);

            $projectConfig = Mockery::mock(ProjectConfig::class);
            $projectConfig->readOnly = $readOnly;
            if (!$readOnly) {
                $projectConfig->shouldReceive('areChangesPending')->once()->with(null, true)->andReturn($pending);
            }
            if (!$readOnly && !$pending) {
                $projectConfig->shouldReceive('get')->once()->with('plugins.blitz.settings.cacheStorageType')
                    ->andReturn('putyourlightson\\blitz\\drivers\\storage\\FileStorage');
                foreach (['cacheGeneratorType', 'cachePurgerType', 'deployerType'] as $setting) {
                    $projectConfig->shouldReceive('get')->once()->with('plugins.blitz.settings.' . $setting)->andReturnNull();
                }
                $projectConfig->shouldReceive('set')->once()
                    ->with('plugins.blitz.settings.cacheStorageType', FileStorage::class)->andReturnTrue();
            }
            $container->instance(ProjectConfig::class, $projectConfig);

            $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_21_000000_upgrade_to_blitz_6.php';
            $migration->up();
        } finally {
            Container::setInstance($previousContainer);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previousFacadeApplication);
        }
    }
}
