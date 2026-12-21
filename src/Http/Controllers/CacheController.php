<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Http\Controllers;

use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Env;
use Illuminate\Http\Request;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Queue\ElementExpiryDates;
use PutYourLightsOn\Blitz\Queue\RefreshPages;
use PutYourLightsOn\Blitz\Queue\SiteUris;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\PageCache;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

readonly class CacheController
{
    public const array OPERATIONS = [
        'clear', 'flush', 'purge', 'deploy', 'generate', 'generate-site', 'generate-urls', 'generate-tagged',
        'refresh', 'refresh-expired', 'refresh-site', 'refresh-urls', 'refresh-tagged', 'refresh-page',
    ];

    public function __construct(
        private Settings $settings,
        private Sites $sites,
        private PageCache $cache,
        private RefreshPages $refresh,
        private SiteUris $uris,
        private ElementExpiryDates $expiryDates,
    ) {
    }

    public function __invoke(Request $request, string $operation): Response
    {
        if ($request->isMethod('POST') && $request->isCpRequest()) {
            abort_unless($request->user()?->can('blitz:' . $operation), 403);
        } else {
            $expected = Env::parse($this->settings->apiKey);
            $key = $this->bearerToken($request) ?? $request->input('key');
            abort_unless(is_string($key) && $key !== '' && $expected && hash_equals($expected, $key), 403);
        }

        $message = match ($operation) {
            'clear' => $this->clear(),
            'flush' => $this->flush(),
            'purge' => $this->purge(),
            'deploy' => $this->deploy(),
            'generate' => $this->generate(fn() => $this->uris->all()),
            'generate-site' => $this->generate(fn() => $this->uris->all($this->siteId($request, $operation))),
            'generate-urls' => $this->generate(fn() => $this->uris->fromUrls($this->arguments($request, 'urls', $operation))),
            'generate-tagged' => $this->generate(fn() => $this->uris->tagged($this->arguments($request, 'tags', $operation))),
            'refresh' => $this->refreshAll(),
            'refresh-expired' => $this->refreshExpired(),
            'refresh-site' => $this->refresh($this->uris->all($this->siteId($request, $operation))),
            'refresh-urls' => $this->refresh($this->uris->fromUrls($this->arguments($request, 'urls', $operation))),
            'refresh-tagged' => $this->refresh($this->uris->tagged($this->arguments($request, 'tags', $operation))),
            'refresh-page' => $this->refresh([new SiteUri([
                'siteId' => $this->siteId($request, $operation),
                'uri' => $request->string('uri')->toString(),
            ])], forceClear: true),
            default => abort(404),
        };

        if ($request->isCpRequest() && !$request->expectsJson()) {
            return ResponseHeaders::preventCaching(back()->with('notice', $message));
        }

        return ResponseHeaders::preventCaching(response()->json(['success' => true, 'message' => $message]));
    }

    private function clear(): string
    {
        $this->cache->clearAll();

        return t('Blitz cache successfully cleared.', category: 'blitz');
    }

    private function flush(): string
    {
        $this->cache->flush();

        return t('Blitz cache successfully flushed.', category: 'blitz');
    }

    private function purge(): string
    {
        $this->refresh->purge();

        return t('Blitz cache successfully queued for purging.', category: 'blitz');
    }

    private function generate(callable $siteUris): string
    {
        abort_unless($this->settings->cachingEnabled, 400, t('Blitz caching is disabled.', category: 'blitz'));
        $this->refresh->generate($siteUris());

        return t('Blitz cache successfully queued for generation.', category: 'blitz');
    }

    private function deploy(): string
    {
        abort_unless($this->settings->cachingEnabled, 400, t('Blitz caching is disabled.', category: 'blitz'));
        $this->refresh->deploy($this->uris->all());

        return t('Blitz cache successfully queued for deployment.', category: 'blitz');
    }

    /** @param list<SiteUri> $siteUris */
    private function refresh(array $siteUris, bool $forceClear = false, bool $forceGenerate = false): string
    {
        $this->refresh->refresh($siteUris, $forceClear, $forceGenerate);

        return t('Blitz cache successfully refreshed.', category: 'blitz');
    }

    private function refreshAll(): string
    {
        $this->refresh->refreshAll();

        return t('Blitz cache successfully refreshed.', category: 'blitz');
    }

    private function refreshExpired(): string
    {
        $this->expiryDates->refresh(includeExpiredPages: true);

        return t('Expired cache successfully refreshed.', category: 'blitz');
    }

    private function siteId(Request $request, string $operation): int
    {
        $id = filter_var($request->input('siteId', $request->input("$operation.siteId")), FILTER_VALIDATE_INT);
        abort_unless($id && $this->sites->getSiteById($id), 400, t('A valid site ID must be provided.', category: 'blitz'));

        return $id;
    }

    private function bearerToken(Request $request): ?string
    {
        $header = $request->headers->has('X-Craft-Authorization') ? 'X-Craft-Authorization' : 'Authorization';
        foreach ($request->headers->all($header) as $value) {
            foreach (explode(',', $value) as $part) {
                if (preg_match('/^Bearer\s+(.+)$/i', trim($part), $matches) === 1) {
                    return $matches[1];
                }
            }
        }

        return null;
    }

    /** @return list<string> */
    private function arguments(Request $request, string $key, string $operation): array
    {
        $values = $request->input($key, $request->input("$operation.$key", []));
        if (is_string($values)) {
            $values = preg_split('/[,\r\n]+/', $values) ?: [];
        }
        abort_unless(is_array($values), 400);

        $values = array_map(fn($value) => is_array($value) ? reset($value) : $value, $values);
        $values = array_values(array_filter(array_map(fn($value) => is_string($value) ? trim($value) : '', $values)));
        abort_if($values === [], 400, t('At least one value must be provided.', category: 'blitz'));

        return $values;
    }
}
