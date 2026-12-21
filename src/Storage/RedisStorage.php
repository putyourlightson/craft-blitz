<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Storage;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

readonly class RedisStorage extends RepositoryStorage
{
    public function __construct(?string $connection = null, bool $compressCachedValues = false)
    {
        $database = DB::connection();
        $installation = md5($database->getDatabaseName() . ':' . $database->getTablePrefix());
        // The hash tag keeps the page keys and tag index in one Redis Cluster slot.
        $cache = Cache::build([
            'driver' => 'redis',
            'connection' => $connection ?: 'cache',
            'prefix' => 'blitz:{' . $installation . '}:',
        ])->tags('pages');

        parent::__construct($cache, $compressCachedValues);
    }
}
