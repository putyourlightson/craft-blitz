<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Sites;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Queue\DriverQueue;

require_once __DIR__ . '/CraftTestCase.php';

class CutoverSchemaTest extends CraftTestCase
{
    public function testUpgradeAddsPageStorageWithReadOnlyConfigAndPreservesExistingCacheData(): void
    {
        $projectConfig = app(ProjectConfig::class);
        $readOnly = $projectConfig->readOnly;
        $siteId = app(Sites::class)->getPrimarySite()->id;
        $uri = 'blitz-six-cutover';
        $id = DB::table('blitz_caches')->insertGetId([
            'siteId' => $siteId,
            'uri' => $uri,
            'uriHash' => md5($siteId . ':' . $uri),
        ]);
        $queue = app(DriverQueue::class);
        $queue->add('cutover-fixture', 'process', [new SiteUri(['siteId' => $siteId, 'uri' => $uri])]);
        $pending = DB::table('blitz_driverqueue')->where('driverId', 'cutover-fixture')->first();
        $queueTypes = [
            Schema::getColumnType('blitz_driverqueue', 'id'),
            Schema::getColumnType('blitz_driverqueue', 'siteUriId'),
            Schema::getColumnType('blitz_queuesiteuris', 'id'),
        ];

        // The fresh-install table is empty in this disposable database.
        self::assertFalse(Schema::hasTable('blitz_descendanturirefreshes'));
        self::assertFalse(DB::table('blitz_cachedpages')->exists());
        Schema::drop('blitz_cachedpages');
        $legacyFieldTables = ['blitz_elementfieldcaches', 'blitz_elementqueryfields'];
        foreach ($legacyFieldTables as $tableName) {
            self::assertFalse(Schema::hasTable($tableName));
            Schema::create($tableName, fn(Blueprint $table) => $table->char('fieldInstanceUid', 36));
        }
        $projectConfig->readOnly = true;

        try {
            $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_21_000000_upgrade_to_blitz_6.php';
            $migration->up();
            self::assertFalse(Schema::hasTable('blitz_descendanturirefreshes'));
            self::assertTrue(Schema::hasColumns('blitz_cachedpages', ['key', 'value', 'expiration']));
            self::assertTrue(Schema::hasIndex('blitz_cachedpages', ['key'], 'primary'));
            foreach ($legacyFieldTables as $tableName) {
                self::assertFalse(Schema::hasTable($tableName));
            }
            DB::table('blitz_cachedpages')->insert(['key' => $uri, 'value' => 'page', 'expiration' => 1]);

            $migration->up();

            self::assertSame($uri, DB::table('blitz_caches')->where('id', $id)->value('uri'));
            self::assertSame('page', DB::table('blitz_cachedpages')->where('key', $uri)->value('value'));
            self::assertEquals($pending, DB::table('blitz_driverqueue')->where('driverId', 'cutover-fixture')->first());
            self::assertSame($uri, DB::table('blitz_queuesiteuris')->where('id', $pending->siteUriId)->value('uri'));
            self::assertSame($queueTypes, [
                Schema::getColumnType('blitz_driverqueue', 'id'),
                Schema::getColumnType('blitz_driverqueue', 'siteUriId'),
                Schema::getColumnType('blitz_queuesiteuris', 'id'),
            ]);
        } finally {
            $queue->clear('cutover-fixture');
            $projectConfig->readOnly = $readOnly;
            foreach ($legacyFieldTables as $tableName) {
                Schema::dropIfExists($tableName);
            }
            if (!Schema::hasTable('blitz_cachedpages')) {
                app(Plugins::class)->getPlugin('blitz')->createInstallMigration()->up();
            }
            DB::table('blitz_cachedpages')->where('key', $uri)->delete();
            DB::table('blitz_caches')->where('id', $id)->delete();
        }
    }
}
