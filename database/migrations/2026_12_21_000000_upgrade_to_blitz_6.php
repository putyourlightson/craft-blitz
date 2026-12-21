<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PutYourLightsOn\Blitz\Dashboard\Widgets\CacheWidget;
use PutYourLightsOn\Blitz\Settings;

return new class extends Migration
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
        Schema::dropIfExists('blitz_elementfieldcaches');
        Schema::dropIfExists('blitz_elementqueryfields');

        DB::table(Table::WIDGETS)
            ->where('type', 'putyourlightson\\blitz\\widgets\\CacheWidget')
            ->update(['type' => CacheWidget::class]);

        $project = app(ProjectConfig::class);
        if ($project->readOnly || $project->areChangesPending(force: true)) {
            return;
        }

        foreach (['cacheStorageType', 'cacheGeneratorType', 'cachePurgerType', 'deployerType'] as $attribute) {
            $path = 'plugins.blitz.settings.' . $attribute;
            $type = $project->get($path);
            if (is_string($type)) {
                $settings = new Settings();
                $settings->setAttributes([$attribute => $type]);
                if ($type !== $settings->$attribute) {
                    $project->set($path, $settings->$attribute);
                }
            }
        }
    }

    public function down(): void
    {
        throw new LogicException('Restore the database backup to roll back the Blitz Craft 6 cutover.');
    }
};
