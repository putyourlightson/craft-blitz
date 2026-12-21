<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Twig\Variables;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Facades\Template;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Template as TemplateHelper;
use CraftCms\Cms\View\Enums\Position;
use CraftCms\Cms\View\HtmlStack;
use PutYourLightsOn\Blitz\Blitz as Plugin;
use PutYourLightsOn\Blitz\Data\CacheOptions;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\Includes;
use Twig\Markup;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\site_url;

class Blitz
{
    private int $injected = 0;

    public function __construct(
        private readonly Plugin $plugin,
        private readonly Settings $settings,
        private readonly Sites $sites,
        private readonly Includes $includes,
        private readonly CacheOptions $cacheOptions,
        private readonly HtmlStack $html,
    ) {
    }

    public function includeCached(string $template, array $params = [], array $options = []): Markup
    {
        return $this->includeTemplate($template, $params, $options + ['requestType' => 'include'], true);
    }

    public function includeDynamic(string $template, array $params = [], array $options = []): Markup
    {
        return $this->includeTemplate($template, $params, $options + ['requestType' => 'ajax'], false);
    }

    public function fetchUri(string $uri, array $params = [], array $options = []): Markup
    {
        return $this->inject($uri, $params, $options);
    }

    public function csrfInput(): Markup
    {
        return $this->csrf('input');
    }

    public function csrfParam(): Markup
    {
        return $this->csrf('param');
    }

    public function csrfToken(): Markup
    {
        return $this->csrf('token');
    }

    public function options(array $params = []): CacheOptions
    {
        $this->cacheOptions->setAttributes($params);

        return $this->cacheOptions;
    }

    private function includeTemplate(string $template, array $params, array $options, bool $cached): Markup
    {
        $includeRequest = $options['requestType'] === 'include';
        if ($includeRequest && (!request()->isMethod('GET') || request()->getHadToken() || request()->isPreview())) {
            return TemplateHelper::raw(Template::renderTemplate($template, $params));
        }

        $index = $this->includes->remember($this->sites->getCurrentSite()->id, $template, $params);
        $path = ($cached ? Includes::CACHED_PREFIX : Includes::DYNAMIC_PREFIX) . $index;
        $query = ($cached || $includeRequest) ? [$this->settings->cachedIncludePathParam => $path] : [];
        $uri = $this->rootRelativeUrl(site_url($path, $query));
        if ($includeRequest && $this->settings->ssiEnabled) {
            app(CacheDependencyCollector::class)->addTags(Includes::TAG_PREFIX . $index);

            return TemplateHelper::raw($this->settings->getSsiTag($uri));
        }
        if ($includeRequest && $this->settings->esiEnabled) {
            app(ResponseHeaders::class)->set('Surrogate-Control', 'content="ESI/1.0"');

            return TemplateHelper::raw(Html::tag('esi:include', '', ['src' => $uri]));
        }

        return $this->inject($uri, $cached ? [] : $params, $options);
    }

    private function rootRelativeUrl(string $url): string
    {
        $components = parse_url($url);

        return ($components['path'] ?? '/') . (isset($components['query']) ? '?' . $components['query'] : '');
    }

    /** @param 'input'|'param'|'token' $property */
    private function csrf(string $property): Markup
    {
        if (request()->ajax()) {
            return TemplateHelper::raw(match ($property) {
                'input' => Html::csrfInput(),
                'param' => '_token',
                'token' => csrf_token(),
            });
        }

        return $this->inject($this->rootRelativeUrl(action_url('blitz/csrf/json')), [], ['property' => $property]);
    }

    private function inject(string $uri, array $params, array $options): Markup
    {
        if ($this->injected === 0) {
            $position = match ($this->settings->injectScriptPosition) {
                1 => Position::Head,
                2 => Position::BodyBegin,
                default => Position::BodyEnd,
            };
            if ($this->settings->injectScriptEvent === 'DOMContentLoaded') {
                $this->html->jsFile($this->plugin->asset('js/blitzInjectScript.js'), ['position' => $position->value]);
            } else {
                $script = file_get_contents(dirname(__DIR__, 3) . '/resources/js/blitzInjectScript.js');
                $this->html->script(str_replace('DOMContentLoaded', $this->settings->injectScriptEvent, $script), $position);
            }
        }

        $id = ++$this->injected;

        return TemplateHelper::raw(Html::tag($options['wrapperElement'] ?? 'span', $options['placeholder'] ?? '', [
            'class' => trim(($options['wrapperClass'] ?? '') . ' blitz-inject'),
            'id' => 'blitz-inject-' . $id,
            'data-blitz-id' => $id,
            'data-blitz-uri' => $uri,
            'data-blitz-params' => str_replace('%2F', '/', http_build_query($params)),
            'data-blitz-property' => $options['property'] ?? '',
        ]));
    }
}
