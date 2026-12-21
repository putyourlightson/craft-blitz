<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Events;

use craft\base\ElementInterface;
use craft\events\CancelableEvent;

class RefreshElementEvent extends CancelableEvent
{
    /**
     * @var ElementInterface|null
     */
    public ?ElementInterface $element = null;
}
