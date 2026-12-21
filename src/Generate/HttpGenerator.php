<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Generate;

use CraftCms\Cms\Support\Env;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PutYourLightsOn\Blitz\Http\GenerationRequest;
use RuntimeException;
use SensitiveParameter;
use Throwable;

readonly class HttpGenerator implements CacheGenerator
{
    public function __construct(
        public int $concurrency = 3,
        public int $timeout = 60,
        public bool $useBasicAuth = false,
        public ?string $username = null,
        #[SensitiveParameter] public ?string $password = null,
    ) {
    }

    public function generate(array $urls, callable $progress): void
    {
        $credentials = $this->basicAuthCredentials();
        if ($this->useBasicAuth && $credentials === null) {
            throw new RuntimeException('Configure a username and password for the Blitz HTTP generator.');
        }

        $responses = Http::pool(
            fn(Pool $pool) => array_map(
                function(string $url) use ($pool, $credentials) {
                    $request = $pool->timeout($this->timeout)->withoutRedirecting()
                        ->withHeaders([GenerationRequest::HEADER => GenerationRequest::token($url)]);
                    if ($credentials !== null) {
                        $request->withBasicAuth(...$credentials);
                    }

                    return $request->get($url);
                },
                $urls,
            ),
            concurrency: max(1, $this->concurrency),
        );

        foreach ($responses as $index => $response) {
            if ($credentials !== null && $response instanceof Response && ($response->unauthorized() || $response->forbidden())) {
                throw new RuntimeException('The site rejected an authenticated request from the Blitz HTTP generator.');
            }
            if (!$response instanceof Response || $response->serverError()) {
                throw new RuntimeException('Blitz could not generate one or more pages.', previous: $response instanceof Throwable ? $response : null);
            }
            $progress($index + 1, count($urls));
        }
    }

    public function matchesBasicAuth(#[SensitiveParameter] string $authorization): bool
    {
        $credentials = $this->basicAuthCredentials();
        if ($credentials === null || strncasecmp($authorization, 'Basic ', 6) !== 0) {
            return false;
        }

        $provided = base64_decode(substr($authorization, 6), true);

        return $provided !== false && hash_equals(implode(':', $credentials), $provided);
    }

    /** @return array{string, string}|null */
    private function basicAuthCredentials(): ?array
    {
        if (!$this->useBasicAuth) {
            return null;
        }

        $username = Env::parse($this->username);
        $password = Env::parse($this->password);

        return $username !== null && $username !== '' && $password !== null && $password !== ''
            ? [$username, $password]
            : null;
    }
}
