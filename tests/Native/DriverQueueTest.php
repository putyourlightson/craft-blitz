<?php

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Queue\DriverQueue;
use PutYourLightsOn\Blitz\Settings;
use RuntimeException;

require_once __DIR__ . '/CraftTestCase.php';

class DriverQueueTest extends CraftTestCase
{
    public static function reservationCases(): array
    {
        return [
            'second reservation with successful holder' => [false],
            'second reservation with failing holder' => [true],
        ];
    }

    #[DataProvider('reservationCases')]
    public function testOverlappingReservationsProcessRemainingWork(bool $fail): void
    {
        $queue = app(DriverQueue::class);
        $driver = 'reservation-' . bin2hex(random_bytes(4));
        $method = 'process';
        $first = $this->uri('first');
        $second = $this->uri('second');
        $queue->add($driver, $method, [$first]);
        $processed = [];
        try {
            $queue->process($driver, $method, function(array $uris) use ($queue, $driver, $method, $first, $second, $fail, &$processed) {
                $processed[] = array_column($uris, 'uri');
                $queue->add($driver, $method, [$first, $second]);
                self::assertNull($queue->process($driver, $method, fn() => self::fail('Overlapping reservation executed')));
                if ($fail) {
                    throw new RuntimeException('Fixture failure');
                }
            });
            self::assertFalse($fail);
        } catch (RuntimeException $exception) {
            self::assertTrue($fail);
            self::assertSame('Fixture failure', $exception->getMessage());
        }

        self::assertSame(2, $queue->getPendingCount($driver, $method));
        self::assertSame(2, $queue->process($driver, $method, function(array $uris) use (&$processed) {
            $processed[] = array_column($uris, 'uri');
        }));
        self::assertSame([['first'], ['first', 'second']], $processed);
        self::assertSame(0, $queue->getPendingCount($driver, $method));
    }

    public function testDuplicateRequestsKeepOrderAndPromotePriority(): void
    {
        $queue = app(DriverQueue::class);
        $driver = 'priority-' . bin2hex(random_bytes(4));
        $method = 'process';
        $uris = array_map($this->uri(...), ['b', 'a', 'c']);
        $queue->add($driver, $method, $uris, 100);
        $queue->add($driver, $method, [$uris[1], $uris[1]], 10);

        self::assertSame(3, $queue->getPendingCount($driver, $method));
        self::assertSame(10, $queue->getPendingPriority($driver, $method));
        $queue->process($driver, $method, fn(array $items) => self::assertSame(['a', 'b', 'c'], array_column($items, 'uri')));
    }

    public function testSeparatePhpWorkersCannotReserveTheSameDriverWork(): void
    {
        Cache::setDefaultDriver('database');
        $queue = app(DriverQueue::class);
        $driver = 'worker-' . bin2hex(random_bytes(4));
        $method = 'process';
        $queue->add($driver, $method, [$this->uri('first')]);
        $worker = <<<'PHP'
            require getcwd() . '/vendor/autoload.php';
            $app = require getcwd() . '/bootstrap/app.php';
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $queue = $app->make(\PutYourLightsOn\Blitz\Queue\DriverQueue::class);
            $processed = $queue->process($argv[1], 'process', fn(array $uris) => null);
            echo json_encode($processed, JSON_THROW_ON_ERROR);
            PHP;

        $runWorker = fn() => Process::env(['CACHE_STORE' => 'database'])
            ->run([PHP_BINARY, '-r', $worker, $driver])->throw()->output();

        try {
            self::assertSame(1, $queue->process($driver, $method, fn() => self::assertSame('null', trim($runWorker()))));
            $queue->add($driver, $method, [$this->uri('second')]);
            self::assertSame('1', trim($runWorker()));
            self::assertSame(0, $queue->getPendingCount($driver, $method));
        } finally {
            $queue->clear($driver, $method);
        }
    }

    public function testDeploymentWaitsForGenerationAndExpireModePurgeWaitsForBoth(): void
    {
        app(Settings::class)->refreshMode = Settings::REFRESH_MODE_EXPIRE;
        $queue = app(DriverQueue::class);
        $queue->add('cacheGenerator', 'generateUrisWithProgress', [$this->uri('generate')]);
        $queue->add('deployer', 'deployUrisWithProgress', [$this->uri('deploy')]);
        $queue->add('cachePurger', 'purgeUrisWithProgress', [$this->uri('purge')]);
        try {
            $failure = new RuntimeException('Generation failed');
            try {
                $queue->process('cacheGenerator', 'generateUrisWithProgress', fn() => throw $failure);
                self::fail('Generation should have failed');
            } catch (RuntimeException $exception) {
                self::assertSame($failure, $exception);
            }
            self::assertSame(1, $queue->getPendingCount('cacheGenerator', 'generateUrisWithProgress'));

            $blocked = fn() => self::fail('A driver ran before its prerequisite');
            self::assertSame(0, $queue->process('deployer', 'deployUrisWithProgress', $blocked));
            self::assertSame(0, $queue->process('cachePurger', 'purgeUrisWithProgress', $blocked));
            self::assertSame(1, $queue->process('cacheGenerator', 'generateUrisWithProgress',
                fn(array $uris) => self::assertSame(['generate'], array_column($uris, 'uri')),
            ));
            self::assertSame(0, $queue->process('cachePurger', 'purgeUrisWithProgress', $blocked));
            self::assertSame(1, $queue->process('deployer', 'deployUrisWithProgress', fn() => null));
            self::assertSame(1, $queue->process('cachePurger', 'purgeUrisWithProgress', fn() => null));
        } finally {
            foreach (['cacheGenerator', 'deployer', 'cachePurger'] as $driver) {
                $queue->clear($driver);
            }
        }
    }

    private function uri(string $uri): SiteUri
    {
        return new SiteUri(['siteId' => app(Sites::class)->getPrimarySite()->id, 'uri' => $uri]);
    }
}
