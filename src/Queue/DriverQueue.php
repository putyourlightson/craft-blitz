<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Queue;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Settings;

/**
 * Keeps pending URLs in durable storage so overlapping jobs can share and deduplicate work.
 */
class DriverQueue
{
    private const string WORK_TABLE = 'blitz_driverqueue';
    private const string URI_TABLE = 'blitz_queuesiteuris';
    private const int CHUNK_SIZE = 500;

    public function __construct(private readonly Settings $settings)
    {
    }

    /** @param list<SiteUri|array{siteId: int|string, uri: string}> $siteUris */
    public function add(string $driverId, string $driverMethod, array $siteUris, ?int $priority = null): bool
    {
        if ($siteUris === []) {
            return false;
        }

        $priority ??= $this->settings->driverJobPriority ?? 1024;
        $newUris = [];
        foreach ($siteUris as $siteUri) {
            $siteId = (int)$siteUri['siteId'];
            $uri = $siteUri['uri'];
            $hash = md5($siteId . ':' . $uri);
            $newUris[$hash] ??= ['siteId' => $siteId, 'uri' => $uri, 'uriHash' => $hash];
        }

        $revision = Str::uuid()->toString();

        // Release the lock between chunks so bulk refreshes do not block saves.
        foreach (array_chunk($newUris, self::CHUNK_SIZE, true) as $chunk) {
            $this->withQueueTransaction(function() use ($driverId, $driverMethod, $priority, $revision, $chunk) {
                $uriIds = DB::table(self::URI_TABLE)->whereIn('uriHash', array_keys($chunk))->pluck('id', 'uriHash')->all();
                $missing = array_diff_key($chunk, $uriIds);
                if ($missing !== []) {
                    DB::table(self::URI_TABLE)->insert(array_values($missing));
                    $uriIds += DB::table(self::URI_TABLE)->whereIn('uriHash', array_keys($missing))->pluck('id', 'uriHash')->all();
                }

                $work = $this->work($driverId, $driverMethod)->whereIn('siteUriId', array_values($uriIds));
                $existing = $work->pluck('siteUriId')->all();

                // A different revision keeps new requests pending if a worker is already processing the old ones.
                $work->update(['revision' => $revision]);
                $work->where('priority', '>', $priority)->update(['priority' => $priority]);

                $newWork = [];
                // Iterate the original chunks to preserve the input order for equally urgent work.
                foreach ($chunk as $hash => $siteUri) {
                    $siteUriId = $uriIds[$hash];
                    if (!in_array($siteUriId, $existing, true)) {
                        $newWork[] = compact('siteUriId', 'driverId', 'driverMethod', 'priority', 'revision');
                    }
                }
                if ($newWork !== []) {
                    DB::table(self::WORK_TABLE)->insert($newWork);
                }
            });
        }

        return true;
    }

    /**
     * Keeps work pending until the callback succeeds so failures can be retried.
     *
     * @param callable(list<SiteUri>): void $callback
     * @return int|null The number of URLs processed, or null if a worker holds the driver lock.
     */
    public function process(string $driverId, string $driverMethod, callable $callback, ?int $limit = null): ?int
    {
        // Git writes and deletions target the same repository and must share a lock.
        $lockMethod = $driverId === 'deployer' && $driverMethod === 'deleteUrisWithProgress'
            ? 'deployUrisWithProgress'
            : $driverMethod;

        return $this->withLock($driverId . ':' . $lockMethod, function() use ($driverId, $driverMethod, $callback, $limit) {
            $query = $this->work($driverId, $driverMethod, 'work')
                ->join(self::URI_TABLE . ' as uri', 'uri.id', '=', 'work.siteUriId')
                ->select(['work.id', 'work.siteUriId', 'work.revision', 'uri.siteId', 'uri.uri'])
                ->orderBy('work.priority')
                ->orderBy('work.id');

            foreach ($this->prerequisites($driverId, $driverMethod) as $dependency => $methods) {
                $query->whereNotExists(DB::table(self::WORK_TABLE)
                    ->where('driverId', $dependency)
                    ->whereIn('driverMethod', $methods));
            }

            if ($limit !== null) {
                $query->limit($limit);
            }
            $rows = $query->get();
            if ($rows->isEmpty()) {
                return 0;
            }

            $callback($rows->map(fn(object $row) => new SiteUri([
                'siteId' => (int)$row->siteId,
                'uri' => $row->uri,
            ]))->all());

            foreach ($rows->chunk(self::CHUNK_SIZE) as $chunk) {
                $this->withQueueTransaction(function() use ($chunk) {
                    foreach ($chunk->groupBy('revision') as $revision => $group) {
                        DB::table(self::WORK_TABLE)
                            ->where('revision', $revision)
                            ->whereIn('id', $group->pluck('id')->all())
                            ->delete();
                    }
                    $this->deleteUnusedSiteUris($chunk->pluck('siteUriId')->all());
                });
            }

            return $rows->count();
        }, skipIfBusy: true);
    }

    public function getPendingPriority(string $driverId, string $driverMethod): ?int
    {
        $priority = $this->work($driverId, $driverMethod)->min('priority');

        return $priority === null ? null : (int)$priority;
    }

    public function getPendingCount(string $driverId, string $driverMethod): int
    {
        return $this->work($driverId, $driverMethod)->count();
    }

    public function clear(string $driverId, ?string $driverMethod = null): void
    {
        $this->withQueueTransaction(function() use ($driverId, $driverMethod) {
            $query = DB::table(self::WORK_TABLE)->where('driverId', $driverId);
            if ($driverMethod !== null) {
                $query->where('driverMethod', $driverMethod);
            }
            $query->delete();
            $this->deleteUnusedSiteUris();
        });
    }

    private function work(string $driverId, string $driverMethod, ?string $alias = null): Builder
    {
        $table = $alias === null ? self::WORK_TABLE : self::WORK_TABLE . ' as ' . $alias;
        $prefix = $alias === null ? '' : $alias . '.';

        return DB::table($table)->where([
            $prefix . 'driverId' => $driverId,
            $prefix . 'driverMethod' => $driverMethod,
        ]);
    }

    /** @return array<string, list<string>> */
    private function prerequisites(string $driverId, string $driverMethod): array
    {
        return match ([$driverId, $driverMethod]) {
            ['deployer', 'deployUrisWithProgress'],
            ['deployer', 'deleteUrisWithProgress'] => ['cacheGenerator' => ['generateUrisWithProgress']],
            ['cachePurger', 'purgeUrisWithProgress'] => $this->settings->shouldClearOnRefresh() ? [] : [
                'cacheGenerator' => ['generateUrisWithProgress'],
                'deployer' => ['deployUrisWithProgress', 'deleteUrisWithProgress'],
            ],
            default => [],
        };
    }

    /** @param list<int>|null $siteUriIds */
    private function deleteUnusedSiteUris(?array $siteUriIds = null): void
    {
        $query = DB::table(self::URI_TABLE)
            ->whereNotExists(DB::table(self::WORK_TABLE)->whereColumn('siteUriId', self::URI_TABLE . '.id'));
        if ($siteUriIds !== null) {
            $query->whereIn('id', $siteUriIds);
        }
        $query->delete();
    }

    private function withQueueTransaction(callable $callback): mixed
    {
        return $this->withLock('pending', fn() => DB::transaction($callback));
    }

    private function withLock(string $name, callable $callback, bool $skipIfBusy = false): mixed
    {
        $connection = DB::connection();
        $scope = $connection->getDatabaseName() . ':' . $connection->getTablePrefix();
        // Leave enough time for the job timeout to take effect before another worker can retry.
        $lock = Cache::lock('blitz:driver-queue:' . md5($scope . ':' . $name), $this->settings->queueJobTtr + 30);

        if ($skipIfBusy) {
            $result = $lock->get($callback);

            return $result === false ? null : $result;
        }

        return $lock->block($this->settings->mutexTimeout, $callback);
    }
}
