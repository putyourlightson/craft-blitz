<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Data;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Element\Element;

use function CraftCms\Cms\site_url;

/**
 * @property-read string $url
 */
class SiteUri extends Component
{
    public string|int|null $siteId = null;

    public string $uri = '';

    public function __construct(array|object $config = [])
    {
        parent::__construct($config);

        if ($this->uri === Element::HOMEPAGE_URI) {
            $this->uri = '';
        }
    }

    public function getUrl(array $params = []): string
    {
        return site_url($this->uri, $params, siteId: $this->siteId === null ? null : (int)$this->siteId);
    }

    public function isPaginated(): bool
    {
        parse_str(explode('?', $this->uri, 2)[1] ?? '', $params);

        return array_key_exists(Cms::config()->routing->getPageTriggerParam(), $params);
    }
}
