<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Element;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Queries\Events\ElementQueryCacheTagsResolving;
use Illuminate\Container\Attributes\Scoped;
use Throwable;
use PutYourLightsOn\Blitz\Data\CacheOptions;
use PutYourLightsOn\Blitz\Http\Middleware\ReadPageCache;

#[Scoped]
class QueryDependencies
{
    private array $queries = [];

    public function __construct(
        private readonly QueryReplay $replay,
        private readonly CacheDependencyCollector $dependencies,
        private readonly CacheOptions $options,
    ) {
    }

    public function handle(ElementQueryCacheTagsResolving $event): void
    {
        if (!request()->attributes->has(ReadPageCache::URI_ATTRIBUTE)
            || !$this->dependencies->isCollecting()
            || !$this->options->trackElementQueries
        ) {
            return;
        }

        $query = $event->query;
        $type = $query->elementType;
        $tags = array_map(
            fn(string $tag) => str_starts_with($tag, 'element::') ? $tag : "element::$type::$tag",
            $event->tags ?: ['*'],
        );
        $index = count($this->queries);
        $this->queries[$index] = [
            'type' => $type,
            'tags' => $tags,
            'definition' => null,
        ];
        $query->afterQuery(function(mixed $result, ElementQuery $executedQuery) use ($index): void {
            if (!is_iterable($result)) {
                return;
            }
            $tags = [];
            foreach ($result as $element) {
                // Scalar and raw queries retain their native tags since they may have no ID list.
                if (!$element instanceof ElementInterface) {
                    return;
                }
                $tags[] = 'element::' . $element->id;
            }
            $this->dependencies->addTags($tags);
            try {
                $this->queries[$index]['definition'] = $this->replay->describe($executedQuery);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * @param list<string> $tags
     * @return array{list<string>, list<array{type: string, params: array}>}
     */
    public function resolve(array $tags): array
    {
        if (!$this->options->trackElements || !$this->options->trackElementQueries
            || array_intersect($tags, ['template', 'graphql']) !== []
        ) {
            // A cached fragment can contribute dependency tags without executing its original queries.
            return [$tags, []];
        }

        $precise = [];
        $fallback = [];
        $queries = [];
        foreach ($this->queries as $query) {
            if ($query['definition'] === null) {
                array_push($fallback, ...$query['tags']);
                continue;
            }
            array_push($precise, ...$query['tags']);
            $queries[] = ['type' => $query['type'], 'params' => $query['definition']];
        }

        return [array_values(array_diff($tags, array_diff($precise, $fallback))), $queries];
    }
}
