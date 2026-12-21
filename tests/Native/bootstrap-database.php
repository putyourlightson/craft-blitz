<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

use CraftCms\Cms\Database\Migrations\Install;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Data\Site;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

require getcwd() . '/vendor/autoload.php';

$database = getenv('DB_DATABASE');
if (!is_string($database) || !preg_match('/^blitz_test_[0-9a-f]{12}$/D', $database)) {
    throw new RuntimeException('Set DB_DATABASE to the disposable Blitz test database.');
}

$app = require getcwd() . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== $database || Schema::hasTable('info')) {
    throw new RuntimeException('Blitz test setup requires an empty disposable database.');
}

app(ProjectConfig::class)->writeYamlAutomatically = false;
Queue::fake();
$migration = new Install(
    username: 'blitz-tests',
    password: 'Blitz-fixture-test-password',
    email: 'blitz-tests@example.test',
    site: new Site([
        'name' => 'Blitz Tests',
        'handle' => 'default',
        'language' => 'en-US',
        'baseUrl' => 'https://blitz-tests.example.test/',
        'primary' => true,
        'hasUrls' => true,
    ]),
    applyProjectConfigYaml: false,
)->silent();

$migrator = app(Migrator::class)->track('craft');
$migrator->runMigration($migration, 'up');
$migrator->getRepository()->log('Install', 1);
foreach ($migrator->getPendingMigrations() as $file) {
    $migrator->getRepository()->log($migrator->getMigrationName($file), 1);
}

$plugins = app(Plugins::class);
$plugins->installPlugin('blitz');
$plugins->enablePlugin('blitz');
app(ProjectConfig::class)->flush();
