<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Storage;

use Illuminate\Support\Facades\Cache;

readonly class DatabaseStorage extends RepositoryStorage
{
    public function __construct(bool $compressCachedValues = false)
    {
        $cache = Cache::build([
            'driver' => 'database',
            'table' => 'blitz_cachedpages',
            'prefix' => '',
        ]);

        parent::__construct($cache, $compressCachedValues, textOnly: true);
    }
}
