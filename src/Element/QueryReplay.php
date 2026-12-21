<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Element;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Typecast;
use Illuminate\Database\Query\Builder;
use PutYourLightsOn\Blitz\Settings;

readonly class QueryReplay
{
    public function __construct(
        private CacheDependencyCollector $dependencies,
        private Sites $sites,
        private Settings $settings,
    )
    {
    }

    /** @return array<string, mixed>|null */
    public function describe(ElementQuery $query): ?array
    {
        $type = $query->elementType;
        $defaults = $type::find();
        if (!$defaults instanceof ElementQuery) {
            return null;
        }

        $raw = $query->getQuery();
        $defaultCriteria = $defaults->getCriteria();
        $criteria = array_filter(
            $query->getCriteria(),
            fn($value, $key) => !in_array($key, ['generatedFields', 'ruleset'], true)
                && (!array_key_exists($key, $defaultCriteria) || $defaultCriteria[$key] !== $value),
            ARRAY_FILTER_USE_BOTH,
        );
        $excluded = array_fill_keys($this->settings->excludedTrackedElementQueryParams, true);
        if (array_intersect_key($criteria, $excluded) !== []
            || ($raw->limit !== null && isset($excluded['limit']))
            || ($raw->offset !== null && isset($excluded['offset']))
        ) {
            return null;
        }
        $criteria['siteId'] ??= $query->siteId ?? $this->sites->getCurrentSite()->id;
        $orders = $raw->orders ?? [];
        foreach ($orders as $order) {
            if (!is_string($order['column'] ?? null) || !in_array($order['direction'] ?? null, ['asc', 'desc'], true)) {
                return null;
            }
        }
        if (!$this->isSerializable($criteria) || $raw->unions || $raw->groups || $raw->havings) {
            return null;
        }

        $definition = [
            'version' => 1,
            'criteria' => $criteria,
            'orders' => $orders,
            'limit' => $raw->limit,
            'offset' => $raw->offset,
        ];
        $base = $this->builder($type, $definition, false);
        if ($base === null
            || $base->toSql() !== $raw->toSql()
            || $base->getConnection()->prepareBindings($base->getBindings()) !== $raw->getConnection()->prepareBindings($raw->getBindings())
        ) {
            return null;
        }

        return $definition;
    }

    /**
     * @param array<string, mixed> $definition
     */
    public function matches(ElementInterface $element, array $definition, bool $includeLocalized = false): bool
    {
        $dateUpdated = str_contains(json_encode($definition, JSON_THROW_ON_ERROR), 'dateUpdated');
        $siteScoped = !$dateUpdated && !$includeLocalized;
        $siteIds = $definition['criteria']['siteId'] ?? null;
        if ($siteScoped && is_numeric($siteIds) && (int)$siteIds !== $element->siteId) {
            return false;
        }

        $base = $this->builder($element::class, $definition, true);
        if ($base === null) {
            return true;
        }

        // Test membership outside the ordered result window. Filtering the inner
        // query by the changed ID would let unrelated entries move into that window.
        return $base->newQuery()
            ->fromSub($base, 'blitz_result')
            ->where('blitz_result.id', $element->id)
            ->when($siteScoped, fn(Builder $query) => $query->where('blitz_result.siteId', $element->siteId))
            ->exists();
    }

    private function builder(string $type, array $definition, bool $expandWindow): ?Builder
    {
        return $this->dependencies->withoutCollecting(function() use ($type, $definition, $expandWindow): ?Builder {
            $query = $type::find();
            if (!$query instanceof ElementQuery || ($definition['version'] ?? null) !== 1) {
                return null;
            }

            Typecast::configure($query, $definition['criteria']);
            $base = $query->getQuery();
            $base->orders = $definition['orders'];
            $base->limit = $definition['limit'];
            $base->offset = $definition['offset'];
            if ($expandWindow) {
                if ($base->limit !== null) {
                    $base->limit += $base->offset ?? 0;
                }
                $base->offset = null;
            }

            $prepared = $query->toBase();
            if ($expandWindow) {
                $prepared->select(['elements.id as id', 'elements_sites.siteId as siteId']);
            }

            return $prepared;
        });
    }

    private function isSerializable(mixed $value): bool
    {
        if (is_array($value)) {
            return array_all($value, $this->isSerializable(...));
        }

        // Relative date expressions remain strings. Other objects can contain state
        // that cannot be recovered from the saved criteria.
        return $value === null || is_scalar($value);
    }
}
