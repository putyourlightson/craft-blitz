<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Events;

use yii\base\Event;

class RegisterSourceIdAttributesEvent extends Event
{
    /**
     * @var string[]
     */
    public array $sourceIdAttributes = [];
}
