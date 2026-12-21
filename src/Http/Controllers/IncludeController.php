<?php

namespace PutYourLightsOn\Blitz\Http\Controllers;

use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Facades\Template;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Http\Response;
use PutYourLightsOn\Blitz\Storage\Includes;

readonly class IncludeController
{
    public function __construct(private Includes $includes, private Sites $sites)
    {
    }

    public function __invoke(string $index): Response
    {
        $include = $this->includes->find($index, $this->sites->getCurrentSite()->id);
        abort_if($include === null, 404);

        return response(Template::renderPageTemplate(
            $include->template,
            json_decode($include->params, true, flags: JSON_THROW_ON_ERROR),
            TemplateMode::Site,
        ));
    }
}
