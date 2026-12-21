<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Helpers;

use craft\base\SavableComponent;
use craft\events\RegisterComponentTypesEvent;
use PutYourLightsOn\Blitz\Blitz;
use PutYourLightsOn\Blitz\Drivers\Storage\DummyStorage;
use PutYourLightsOn\Blitz\Drivers\Storage\FileStorage;
use PutYourLightsOn\Blitz\Drivers\Storage\YiiCacheStorage;
use yii\base\Event;

class CacheStorageHelper extends BaseDriverHelper
{
    /**
     * @event RegisterComponentTypesEvent
     */
    public const EVENT_REGISTER_STORAGE_TYPES = 'registerStorageTypes';

    /**
     * Returns all storage types.
     *
     * @return string[]
     */
    public static function getAllTypes(): array
    {
        $storageTypes = [
            FileStorage::class,
            YiiCacheStorage::class,
            DummyStorage::class,
        ];

        $storageTypes = array_unique(array_merge(
            $storageTypes,
            Blitz::$plugin->settings->cacheStorageTypes
        ), SORT_REGULAR);

        $event = new RegisterComponentTypesEvent([
            'types' => $storageTypes,
        ]);
        Event::trigger(static::class, self::EVENT_REGISTER_STORAGE_TYPES, $event);

        return $event->types;
    }

    /**
     * Returns all storage drivers.
     *
     * @return SavableComponent[]
     */
    public static function getAllDrivers(): array
    {
        return self::createDrivers(self::getAllTypes());
    }
}
