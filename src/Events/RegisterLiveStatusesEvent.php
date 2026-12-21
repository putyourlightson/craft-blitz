<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Events;

use yii\base\Event;

class RegisterLiveStatusesEvent extends Event
{
    /**
     * @var string[]
     */
    public array $liveStatuses = [];
}
