<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Storage;

use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Element\TrackedQueries;
use PutYourLightsOn\Blitz\Events\PagesFlushed;
use PutYourLightsOn\Blitz\Events\PagesFlushing;

readonly class PageCache
{
    private const int DELETE_BATCH_SIZE = 1000;

    public function __construct(private CacheStorage $storage, private TrackedQueries $queries)
    {
    }

    public function get(SiteUri $siteUri, bool $compressed): ?string
    {
        return $compressed ? $this->storage->getCompressed($siteUri) : $this->storage->get($siteUri);
    }

    public function isExpired(SiteUri $siteUri): bool
    {
        return DB::table('blitz_caches')
            ->where('uriHash', $this->hash($siteUri))
            ->where('expiryDate', '<=', now())
            ->exists();
    }

    public function record(SiteUri $siteUri): ?object
    {
        return DB::table('blitz_caches')->where('uriHash', $this->hash($siteUri))->first();
    }

    /** @return list<string> */
    public function publicTags(?SiteUri $siteUri = null): array
    {
        return DB::table('blitz_cachetags')
            ->whereNotIn('tag', ['element', 'template', 'graphql'])
            ->whereNotLike('tag', 'element::%', caseSensitive: true)
            ->whereNotLike('tag', Includes::TAG_PREFIX . '%', caseSensitive: true)
            ->when($siteUri, fn($tags) => $tags->whereExists(DB::table('blitz_caches')
                ->whereColumn('blitz_caches.id', 'blitz_cachetags.cacheId')
                ->where('uriHash', $this->hash($siteUri))))
            ->distinct()->orderBy('tag')->pluck('tag')->all();
    }

    /**
     * @param list<string> $tags
     * @param list<array{type: string, params: array}> $queries
     */
    public function save(
        SiteUri $siteUri,
        string $body,
        array $tags,
        ?DateTimeInterface $expiry,
        ?int $duration,
        array $queries = [],
        ?int $paginate = null,
        bool $allowEncoding = true,
    ): void
    {
        $hash = $this->hash($siteUri);
        DB::transaction(function() use ($siteUri, $body, $tags, $expiry, $duration, $hash, $queries, $paginate, $allowEncoding) {
            DB::table('blitz_caches')->upsert([
                'siteId' => $siteUri->siteId,
                'uri' => $siteUri->uri,
                'uriHash' => $hash,
                'dateCached' => now(),
                'expiryDate' => $expiry,
                'paginate' => $paginate,
            ], ['uriHash'], ['dateCached', 'expiryDate', 'paginate']);
            $id = DB::table('blitz_caches')->where('uriHash', $hash)->value('id');
            DB::table('blitz_cachetags')->where('cacheId', $id)->delete();
            foreach (array_chunk(array_values(array_unique($tags)), 50) as $chunk) {
                DB::table('blitz_cachetags')->insertOrIgnore(array_map(
                    fn(string $tag) => ['cacheId' => $id, 'tag' => $tag],
                    $chunk,
                ));
            }
            $this->queries->replace($id, $queries);
            $this->storage->save($body, $siteUri, $duration, $allowEncoding);
        });
    }

    public function clearAll(): void
    {
        $this->storage->deleteAll();
    }

    /** @param list<SiteUri>|null $siteUris */
    public function flush(?array $siteUris = null, bool $afterFullClear = false): void
    {
        event($event = new PagesFlushing($siteUris ?? [], all: $siteUris === null));
        if (!$event->isValid) {
            return;
        }

        if ($event->all) {
            $this->deleteInBatches('blitz_caches');
        } else {
            foreach (array_chunk($event->siteUris, self::DELETE_BATCH_SIZE) as $batch) {
                DB::table('blitz_caches')->whereIn('uriHash', array_map($this->hash(...), $batch))->delete();
            }
        }
        $this->queries->prune();
        if ($event->all && $afterFullClear) {
            $this->deleteInBatches('blitz_includes');
        }

        DB::afterCommit(function() use ($event): void {
            foreach (['blitz_caches', 'blitz_elementqueries', 'blitz_includes'] as $table) {
                $this->resetEmptySequence($table);
            }
            event(new PagesFlushed($event->siteUris, $event->all));
        });
    }

    private function deleteInBatches(string $table): void
    {
        DB::table($table)->select('id')->chunkById(self::DELETE_BATCH_SIZE, function($rows) use ($table): void {
            DB::table($table)->whereIntegerInRaw('id', $rows->pluck('id')->all())->delete();
        });
    }

    private function resetEmptySequence(string $table): void
    {
        if (DB::table($table)->exists()) {
            return;
        }

        $connection = DB::connection();
        $name = $connection->getQueryGrammar()->wrapTable($table);
        try {
            if ($connection->getDriverName() === 'pgsql') {
                $connection->transaction(function() use ($connection, $table, $name): void {
                    // Hold off concurrent inserts until the emptiness check and sequence restart commit.
                    $connection->statement("LOCK TABLE $name IN SHARE ROW EXCLUSIVE MODE");
                    if (!$connection->table($table)->exists()) {
                        $sequence = $connection->scalar('SELECT pg_get_serial_sequence(?, ?)', [$name, 'id']);
                        if ($sequence !== null) {
                            $connection->statement("ALTER SEQUENCE $sequence RESTART WITH 1");
                        }
                    }
                });
            } else {
                $connection->statement("ALTER TABLE $name AUTO_INCREMENT = 1");
            }
        } catch (QueryException $exception) {
            report($exception);
        }
    }

    private function hash(SiteUri $siteUri): string
    {
        return md5((int)$siteUri->siteId . ':' . $siteUri->uri);
    }
}
