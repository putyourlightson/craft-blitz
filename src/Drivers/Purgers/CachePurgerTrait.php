<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Drivers\Purgers;

trait CachePurgerTrait
{
    /**
     * @var bool Whether this is a dummy purger.
     */
    public bool $isDummy = false;

    /**
     * @var string
     */
    public string $tagHeaderName = 'Cache-Tag';

    /**
     * @var string
     */
    public string $tagHeaderDelimiter = ',';
}
