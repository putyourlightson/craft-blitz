<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Purge;

use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Env;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

readonly class CloudflarePurger implements CachePurger
{
    private const string API_ENDPOINT = 'https://api.cloudflare.com/client/v4';
    private const int API_URL_LIMIT = 100;
    private const int MAX_ATTEMPTS = 3;

    public function __construct(
        private Sites $sites,
        public array $zoneIds = [],
        public string $authenticationMethod = 'apiToken',
        public ?string $apiToken = null,
        public ?string $apiKey = null,
        public ?string $email = null,
        public bool $purgeBySiteTag = false,
    ) {
    }

    public function purgeAll(): void
    {
        $purged = [];
        foreach ($this->sites->getAllSites() as $site) {
            $zone = $this->zone($site->uid);
            if ($zone === null) {
                continue;
            }

            if ($this->purgeBySiteTag) {
                $this->purge($zone, ['tags' => [$this->siteTag($site->uid)]]);
            } elseif (!isset($purged[$zone])) {
                $this->purge($zone, ['purge_everything' => true]);
                $purged[$zone] = true;
            }
        }
    }

    public function purgeUris(array $siteUris): void
    {
        $urlsByZone = [];
        foreach ($siteUris as $siteUri) {
            $site = $this->sites->getSiteById((int)$siteUri->siteId, true);
            $zone = $site === null ? null : $this->zone($site->uid);
            if ($zone !== null) {
                $urlsByZone[$zone][] = $siteUri->getUrl();
            }
        }
        foreach ($urlsByZone as $zone => $urls) {
            foreach (array_chunk(array_values(array_unique($urls)), self::API_URL_LIMIT) as $files) {
                $this->purge((string)$zone, ['files' => $files]);
            }
        }
    }

    public function siteTag(string $siteUid): string
    {
        return 'blitz-site-' . $siteUid;
    }

    public function siteCacheTag(int $siteId): ?string
    {
        $site = $this->sites->getSiteById($siteId, true);

        return $site === null ? null : $this->siteTag($site->uid);
    }

    private function zone(string $siteUid): ?string
    {
        return Env::parse($this->zoneIds[$siteUid]['zoneId'] ?? null) ?: null;
    }

    private function purge(string $zone, array $params): void
    {
        $client = Http::baseUrl(self::API_ENDPOINT)->asJson()->acceptJson()->withoutRedirecting();
        if ($this->authenticationMethod === 'apiKey') {
            $client->withHeaders([
                'X-Auth-Key' => Env::parse($this->apiKey),
                'X-Auth-Email' => Env::parse($this->email),
            ]);
        } else {
            $client->withToken(Env::parse($this->apiToken) ?? '');
        }

        try {
            $response = $client->retry(
                self::MAX_ATTEMPTS,
                1000,
                fn($exception, PendingRequest $request) => $exception instanceof RequestException && $exception->response->status() === 429,
            )->post('zones/' . rawurlencode($zone) . '/purge_cache', $params)->throw();
        } catch (RequestException $exception) {
            throw new RuntimeException('Cloudflare rejected a Blitz cache purge (HTTP ' . $exception->response->status() . ').');
        }

        if ($response->json('success') !== true) {
            throw new RuntimeException('Cloudflare did not confirm a Blitz cache purge.');
        }
    }
}
