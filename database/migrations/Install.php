<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Migrations;

use CraftCms\Cms\Database\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Install extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('blitz_cachedpages')) {
            Schema::create('blitz_cachedpages', function(Blueprint $table): void {
                $table->string('key')->primary();
                $table->longText('value');
                $table->bigInteger('expiration')->index();
            });
        }

        if (Schema::hasTable('blitz_caches')) {
            return;
        }

        $connection = DB::connection();
        $isPostgres = $connection->getDriverName() === 'pgsql';
        $charset = $connection->getConfig('charset');

        // Cache URIs must match the case- and accent-sensitive storage paths.
        $uriCollation = $isPostgres ? 'C' : ($charset === 'binary' ? 'binary' : $charset . '_bin');
        $siteUriIndex = $isPostgres ? '"siteId", LEFT("uri", 767)' : '`siteId`, `uri`(767)';

        Schema::create('blitz_caches', function(Blueprint $table) use ($uriCollation, $siteUriIndex): void {
            $table->integer('id', true);
            $table->integer('siteId');
            $table->text('uri')->collation($uriCollation);
            $table->char('uriHash', 32);
            $table->integer('paginate')->nullable();
            $table->dateTime('dateCached')->nullable();
            $table->dateTime('expiryDate')->nullable();
            $table->index('siteId', Schema::indexName($table->getTable(), ['siteId']));
            $table->foreign('siteId', Schema::indexName($table->getTable(), ['siteId', 'foreign']))->references('id')->on(Table::SITES)->cascadeOnDelete()->cascadeOnUpdate();
            $table->rawIndex($siteUriIndex, Schema::indexName($table->getTable(), ['siteId', 'uri_prefix']));
            $table->unique('uriHash', Schema::indexName($table->getTable(), ['uriHash']));
            $table->index('expiryDate', Schema::indexName($table->getTable(), ['expiryDate']));
        });

        Schema::create('blitz_elementexpirydates', function(Blueprint $table): void {
            $table->integer('elementId');
            $table->dateTime('expiryDate')->nullable();
            $table->primary(['elementId']);
            $table->foreign('elementId', Schema::indexName($table->getTable(), ['elementId', 'foreign']))->references('id')->on(Table::ELEMENTS)->cascadeOnDelete()->cascadeOnUpdate();
            $table->index('expiryDate', Schema::indexName($table->getTable(), ['expiryDate']));
        });

        Schema::create('blitz_elementqueries', function(Blueprint $table): void {
            $table->integer('id', true);
            $table->bigInteger('index');
            $table->string('type');
            $table->text('params')->nullable();
            $table->string('template')->nullable();
            $table->text('code')->nullable();
            $table->text('backtrace')->nullable();
            $table->unique('index', Schema::indexName($table->getTable(), ['index']));
            $table->index('type', Schema::indexName($table->getTable(), ['type']));
        });

        Schema::create('blitz_driverdata', function(Blueprint $table): void {
            $table->integer('id', true);
            $table->string('driver');
            $table->text('data')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        Schema::create('blitz_includes', function(Blueprint $table): void {
            $table->integer('id', true);
            $table->bigInteger('index');
            $table->integer('siteId');
            $table->string('template');
            $table->text('params');
            $table->unique('index', Schema::indexName($table->getTable(), ['index']));
        });

        Schema::create('blitz_queuesiteuris', function(Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('siteId');
            $table->text('uri');
            $table->char('uriHash', 32);
            $table->foreign('siteId', Schema::indexName($table->getTable(), ['siteId', 'foreign']))->references('id')->on(Table::SITES)->cascadeOnDelete()->cascadeOnUpdate();
            $table->unique('uriHash', Schema::indexName($table->getTable(), ['uriHash']));
        });

        Schema::create('blitz_elementcaches', function(Blueprint $table): void {
            $table->integer('cacheId');
            $table->integer('elementId');
            $table->integer('siteId')->default(0);
            $table->primary(['cacheId', 'elementId', 'siteId']);
            $table->foreign('cacheId', Schema::indexName($table->getTable(), ['cacheId', 'foreign']))->references('id')->on('blitz_caches')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreign('elementId', Schema::indexName($table->getTable(), ['elementId', 'foreign']))->references('id')->on(Table::ELEMENTS)->cascadeOnDelete()->cascadeOnUpdate();
        });

        Schema::create('blitz_elementquerycaches', function(Blueprint $table): void {
            $table->integer('cacheId');
            $table->integer('queryId');
            $table->primary(['cacheId', 'queryId']);
            $table->index('queryId', Schema::indexName($table->getTable(), ['queryId']));
            $table->foreign('cacheId', Schema::indexName($table->getTable(), ['cacheId', 'foreign']))->references('id')->on('blitz_caches')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreign('queryId', Schema::indexName($table->getTable(), ['queryId', 'foreign']))->references('id')->on('blitz_elementqueries')->cascadeOnDelete()->cascadeOnUpdate();
        });

        Schema::create('blitz_elementquerysources', function(Blueprint $table): void {
            $table->integer('queryId');
            $table->integer('sourceId');
            $table->primary(['queryId', 'sourceId']);
            $table->foreign('queryId', Schema::indexName($table->getTable(), ['queryId', 'foreign']))->references('id')->on('blitz_elementqueries')->cascadeOnDelete()->cascadeOnUpdate();
        });

        Schema::create('blitz_elementquerysites', function(Blueprint $table): void {
            $table->integer('queryId');
            $table->integer('siteId')->default(0);
            $table->primary(['queryId', 'siteId']);
            $table->foreign('queryId', Schema::indexName($table->getTable(), ['queryId', 'foreign']))->references('id')->on('blitz_elementqueries')->cascadeOnDelete()->cascadeOnUpdate();
        });

        Schema::create('blitz_elementqueryattributes', function(Blueprint $table): void {
            $table->integer('queryId');
            $table->string('attribute');
            $table->primary(['queryId', 'attribute']);
            $table->foreign('queryId', Schema::indexName($table->getTable(), ['queryId', 'foreign']))->references('id')->on('blitz_elementqueries')->cascadeOnDelete()->cascadeOnUpdate();
        });

        Schema::create('blitz_cachetags', function(Blueprint $table): void {
            $table->integer('cacheId');
            $table->string('tag');
            $table->primary(['cacheId', 'tag']);
            $table->foreign('cacheId', Schema::indexName($table->getTable(), ['cacheId', 'foreign']))->references('id')->on('blitz_caches')->cascadeOnDelete()->cascadeOnUpdate();
            $table->index('tag', Schema::indexName($table->getTable(), ['tag']));
        });

        Schema::create('blitz_ssiincludecaches', function(Blueprint $table): void {
            $table->integer('cacheId');
            $table->integer('includeId');
            $table->primary(['cacheId', 'includeId']);
            $table->foreign('cacheId', Schema::indexName($table->getTable(), ['cacheId', 'foreign']))->references('id')->on('blitz_caches')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreign('includeId', Schema::indexName($table->getTable(), ['includeId', 'foreign']))->references('id')->on('blitz_includes')->cascadeOnDelete()->cascadeOnUpdate();
        });

        Schema::create('blitz_driverqueue', function(Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('siteUriId');
            $table->string('driverId');
            $table->string('driverMethod');
            $table->integer('priority');
            $table->char('revision', 36);
            $table->foreign('siteUriId', Schema::indexName($table->getTable(), ['siteUriId', 'foreign']))->references('id')->on('blitz_queuesiteuris')->cascadeOnDelete()->cascadeOnUpdate();
            $table->unique(['siteUriId', 'driverId', 'driverMethod'], Schema::indexName($table->getTable(), ['siteUriId', 'driverId', 'driverMethod']));
            $table->index(['driverId', 'driverMethod', 'priority', 'id'], Schema::indexName($table->getTable(), ['driverId', 'driverMethod', 'priority', 'id']));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blitz_cachedpages');
        Schema::dropIfExists('blitz_driverqueue');
        Schema::dropIfExists('blitz_ssiincludecaches');
        Schema::dropIfExists('blitz_cachetags');
        Schema::dropIfExists('blitz_elementqueryattributes');
        Schema::dropIfExists('blitz_elementquerysites');
        Schema::dropIfExists('blitz_elementquerysources');
        Schema::dropIfExists('blitz_elementquerycaches');
        Schema::dropIfExists('blitz_elementcaches');
        Schema::dropIfExists('blitz_queuesiteuris');
        Schema::dropIfExists('blitz_includes');
        Schema::dropIfExists('blitz_driverdata');
        Schema::dropIfExists('blitz_elementqueries');
        Schema::dropIfExists('blitz_elementexpirydates');
        Schema::dropIfExists('blitz_caches');
    }
}
