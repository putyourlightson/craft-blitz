<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Events;

use craft\events\CancelableEvent;
use craft\web\Response;
use PutYourLightsOn\Blitz\Models\SiteUriModel;

class ResponseEvent extends CancelableEvent
{
    /**
     * @var SiteUriModel
     */
    public SiteUriModel $siteUri;

    /**
     * @var Response
     */
    public Response $response;
}
