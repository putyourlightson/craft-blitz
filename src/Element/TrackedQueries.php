<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Element;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use Illuminate\Support\Facades\DB;
use PutYourLightsOn\Blitz\Data\SiteUri;
use Throwable;

readonly class TrackedQueries
{
    // Small batches leave room to skip later replays when shared pages are already covered.
    private const int QUERY_BATCH_SIZE = 25;

    public function __construct(private QueryReplay $replay)
    {
    }

    /** @param list<array{type: string, params: array}> $queries */
    public function replace(int $cacheId, array $queries): void
    {
        $links = DB::table('blitz_elementquerycaches')->where('cacheId', $cacheId);
        $previous = $links->pluck('queryId')->all();
        $links->delete();
        foreach ($queries as $query) {
            $params = json_encode($query['params'], JSON_THROW_ON_ERROR);
            $index = hexdec(substr(hash('sha256', $query['type'] . ':' . $params), 0, 15));
            DB::table('blitz_elementqueries')->upsert(
                ['index' => $index, 'type' => $query['type'], 'params' => $params],
                ['index'],
                ['index'],
            );
            $id = DB::table('blitz_elementqueries')->where('index', $index)->value('id');
            DB::table('blitz_elementquerycaches')->insertOrIgnore(['cacheId' => $cacheId, 'queryId' => $id]);
        }

        if ($previous !== []) {
            $this->prune($previous);
        }
    }

    /** @param list<int>|null $ids */
    public function prune(?array $ids = null): void
    {
        $orphaned = DB::table('blitz_elementqueries')
            ->whereNotExists(DB::table('blitz_elementquerycaches')->whereColumn('queryId', 'blitz_elementqueries.id'));
        if ($ids !== null) {
            $orphaned->whereIn('id', $ids)->delete();
            return;
        }

        $orphaned->clone()->select('id')->chunkById(1000, function($rows) use ($orphaned): void {
            $orphaned->clone()->whereIntegerInRaw('id', $rows->pluck('id')->all())->delete();
        });
    }

    /** @param list<string> $tags @return list<SiteUri> */
    public function affectedUris(ElementInterface $element, array $tags, bool $includeLocalized = false): array
    {
        $covered = array_fill_keys(DB::table('blitz_cachetags')->whereIn('tag', $tags)->distinct()->pluck('cacheId')->all(), true);
        DB::table('blitz_elementqueries')->where('type', $element::class)
            ->whereExists(DB::table('blitz_elementquerycaches')->whereColumn('queryId', 'blitz_elementqueries.id'))
            ->chunkById(self::QUERY_BATCH_SIZE, function($queries) use ($element, $includeLocalized, &$covered): void {
                $ids = $queries->pluck('id')->all();
                $links = DB::table('blitz_elementquerycaches')->whereIn('queryId', $ids)
                    ->get(['queryId', 'cacheId'])->groupBy('queryId');
                foreach ($queries as $query) {
                    $cacheIds = $links->get($query->id)?->pluck('cacheId')->all() ?? [];
                    $uncovered = array_diff_key(array_fill_keys($cacheIds, true), $covered);
                    if ($uncovered === []) {
                        continue;
                    }
                    try {
                        $definition = json_decode($query->params, true, flags: JSON_THROW_ON_ERROR);
                        $matched = $this->replay->matches($element, $definition, $includeLocalized);
                    } catch (Throwable $exception) {
                        // A changed field or removed query extension must not leave old pages cached.
                        report($exception);
                        $matched = true;
                    }
                    if ($matched) {
                        $covered += $uncovered;
                    }
                }
            });

        $uris = [];
        foreach (array_chunk(array_keys($covered), 500) as $ids) {
            foreach (DB::table('blitz_caches')->whereIn('id', $ids)->get(['siteId', 'uri']) as $row) {
                $uris[] = new SiteUri($row);
            }
        }

        return $uris;
    }
}
