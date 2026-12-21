<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Generate;

use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;
use PutYourLightsOn\Blitz\Http\GenerationRequest;
use RuntimeException;

readonly class LocalGenerator implements CacheGenerator
{
    public function __construct(public int $concurrency = 3, public int $timeout = 60)
    {
    }

    public function generate(array $urls, callable $progress): void
    {
        $done = 0;
        foreach (array_chunk($urls, max(1, $this->concurrency)) as $batch) {
            $results = Process::concurrently(function(Pool $pool) use ($batch) {
                foreach ($batch as $index => $url) {
                    $input = json_encode([$url, GenerationRequest::token($url)], JSON_THROW_ON_ERROR);
                    $pool->as((string)$index)
                        ->path(base_path())
                        ->env(['APP_RUNNING_IN_CONSOLE' => 'false'])
                        ->timeout($this->timeout)
                        ->input($input)
                        ->command([PHP_BINARY, dirname(__DIR__, 2) . '/bin/render.php']);
                }
            });

            if ($results->failed()) {
                throw new RuntimeException('Blitz’s local generator could not render one or more pages.');
            }
            $done += count($batch);
            $progress($done, count($urls));
        }
    }
}
