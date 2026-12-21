<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Events;

use yii\base\Event;

class RegisterNonCacheableElementTypesEvent extends Event
{
    /**
     * @var string[]
     */
    public array $elementTypes = [];
}
