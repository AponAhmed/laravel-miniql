<?php

namespace MiniQL\Engine;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use MiniQL\Cache\QueryCache;
use MiniQL\Schema\SchemaRegistry;

class QueryEngine
{
    public function __construct(
        protected SchemaRegistry $registry,
        protected QueryCache     $cache
    ) {}

    /**
     * Execute a full query payload (multiple top-level types).
     * The payload is expected to have passed SchemaValidator already.
     */
    public function execute(array $queryPayload): array
    {
        $result = [];

        foreach ($queryPayload as $type => $node) {
            $result[$type] = $this->resolveType($type, $node);
        }

        return $result;
    }

    /**
     * Resolve a single top-level type query.
     */
    public function resolveType(string $type, array $node): mixed
    {
        $config = $this->registry->get($type);

        // before_query may rewrite the node (e.g. force a tenant filter), so it
        // runs before the cache key is derived and before any cache lookup.
        $this->runHook($config, 'before_query', $node);

        $cacheKey = null;
        if ($this->cache->enabled()) {
            $cacheKey = $this->cache->makeKey($type, $node, $this->cacheScope());
            $cached   = $this->cache->get($cacheKey);

            if ($cached !== null) {
                return $cached;
            }
        }

        // A custom resolver supplies the base query (tenant scoping, joins…).
        // Everything the client asked for is then applied on top of it, so
        // limits, filters and eager loads can never be skipped by a resolver.
        $resolverClass = $this->registry->getResolver($type);

        $query = $resolverClass
            ? app($resolverClass)->query($node)
            : $config['model']::query();

        $this->applyNode($query, $node, $type);

        // Apply global execution middleware
        foreach (config('miniql.execution_middleware', []) as $mw) {
            $query = app($mw)->handle($type, $node, $query);
        }

        if (!empty($node['page'])) {
            $maxPerPage = (int) config('miniql.pagination.max_per_page', 100);
            $perPage    = min(
                (int) ($node['perPage'] ?? config('miniql.pagination.default_per_page', 15)),
                $maxPerPage
            );
            $raw    = $query->paginate($perPage, ['*'], 'page', (int) $node['page']);
            $result = [
                'data' => $this->mapCollection(collect($raw->items()), $node, $type),
                'meta' => [
                    'current_page' => $raw->currentPage(),
                    'per_page'     => $raw->perPage(),
                    'total'        => $raw->total(),
                    'last_page'    => $raw->lastPage(),
                    'from'         => $raw->firstItem(),
                    'to'           => $raw->lastItem(),
                ],
            ];
        } else {
            $result = $this->mapCollection($query->get(), $node, $type);
        }

        $this->runHook($config, 'after_query', $result);

        if ($cacheKey !== null) {
            $this->cache->put($cacheKey, $result);
        }

        return $result;
    }

    /**
     * Apply scopes, filters, ordering, limit and eager loads from a node.
     */
    protected function applyNode(Builder $query, array $node, string $type): void
    {
        foreach ($this->registry->getScopes($type) as $scope) {
            $query->{$scope}();
        }

        $this->applyFilters($query, $node, $this->registry->getAllowedFields($type));

        if (empty($node['page'])) {
            $maxResults = (int) config('miniql.security.max_results', 1000);
            $query->limit(min((int) ($node['limit'] ?? $maxResults), $maxResults));
        }

        $withs = [];
        $this->collectEagerLoads($node['relations'] ?? [], $type, '', $withs);

        if ($withs) {
            $query->with($withs);
        }
    }

    /**
     * where / whereIn / whereNull / whereNotNull / search / orderBy.
     * Works on an Eloquent builder or a relation (eager-load constraint).
     * Column names are whitelisted by SchemaValidator before they get here.
     */
    protected function applyFilters(Builder|Relation $q, array $node, array $defaultSearchFields): void
    {
        $model = $q->getModel();

        foreach ($node['where'] ?? [] as $col => $val) {
            $col = $model->qualifyColumn($col);

            if (is_array($val)) {
                $q->where($col, strtolower($val['op'] ?? '='), $val['value'] ?? null);
            } else {
                $q->where($col, $val);
            }
        }

        foreach ($node['whereIn'] ?? [] as $col => $values) {
            $q->whereIn($model->qualifyColumn($col), $values);
        }

        foreach ((array) ($node['whereNull'] ?? []) as $col) {
            $q->whereNull($model->qualifyColumn($col));
        }

        foreach ((array) ($node['whereNotNull'] ?? []) as $col) {
            $q->whereNotNull($model->qualifyColumn($col));
        }

        if (!empty($node['search'])) {
            $term   = $this->escapeLike((string) $node['search']['term']);
            $fields = $node['search']['fields'] ?? $defaultSearchFields;

            $q->where(function ($w) use ($fields, $term, $model) {
                $grammar = $w->getQuery()->getGrammar();

                foreach ($fields as $field) {
                    $w->orWhereRaw(
                        $grammar->wrap($model->qualifyColumn($field)) . " LIKE ? ESCAPE '!'",
                        ["%{$term}%"]
                    );
                }
            });
        }

        if (!empty($node['orderBy'])) {
            $orderBy   = $node['orderBy'];
            $col       = is_array($orderBy) ? ($orderBy['column'] ?? 'id') : $orderBy;
            $direction = is_array($orderBy) ? strtolower($orderBy['direction'] ?? 'asc') : 'asc';
            $q->orderBy($model->qualifyColumn($col), $direction);
        }
    }

    /**
     * Escape LIKE wildcards in user input (escape char is '!').
     */
    protected function escapeLike(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    /**
     * Flatten nested relation nodes into dot-path eager loads so that every
     * level is loaded in one extra query (no lazy-loading N+1).
     */
    protected function collectEagerLoads(array $relations, string $type, string $prefix, array &$withs): void
    {
        foreach ($relations as $relKey => $relNode) {
            $relNode = $relNode ?? [];
            $relType = $this->registry->getRelationType($type, $relKey);
            $path    = $prefix . $relKey;

            $withs[$path] = function ($q) use ($relNode, $relType) {
                $this->applyFilters($q, $relNode, $this->registry->getAllowedFields($relType));

                $max = (int) config('miniql.security.max_results', 1000);
                if (!empty($relNode['limit'])) {
                    $q->limit(min((int) $relNode['limit'], $max));
                }
            };

            if (!empty($relNode['relations'])) {
                $this->collectEagerLoads($relNode['relations'], $relType, $path . '.', $withs);
            }
        }
    }

    /**
     * Map a collection of Eloquent models to clean arrays.
     */
    protected function mapCollection(Collection $items, array $node, string $type): array
    {
        return $items->map(fn ($item) => $this->mapItem($item, $node, $type))->values()->toArray();
    }

    /**
     * Map a model to an array containing only whitelisted fields (+ relations).
     * When the client names no fields, the type's full whitelist is used —
     * never the raw model attributes.
     */
    public function mapItem($item, array $node, string|array $type): array
    {
        // Back-compat: older callers passed the type config array.
        if (is_array($type)) {
            $fields = $node['fields'] ?? $type['fields'];
            $type   = array_search($type, $this->registry->all(), true) ?: '';
        } else {
            $fields = $node['fields'] ?? $this->registry->getAllowedFields($type);
        }

        $result = [];

        foreach ($fields as $field) {
            $result[$field] = $item->{$field};
        }

        foreach ($node['relations'] ?? [] as $relKey => $relNode) {
            $related = $item->{$relKey};
            $relType = $this->registry->getRelationType($type, $relKey);
            $relNode = $relNode ?? [];

            $result[$relKey] = $related instanceof Collection
                ? $related->map(fn ($child) => $this->mapItem($child, $relNode, $relType))->values()->toArray()
                : ($related ? $this->mapItem($related, $relNode, $relType) : null);
        }

        return $result;
    }

    /**
     * Isolates cache entries per authenticated user so a result produced for
     * one caller (possibly through a tenant-scoping resolver) is never served
     * to another.
     */
    protected function cacheScope(): string
    {
        try {
            return (string) (app('auth')->guard()->id() ?? 'guest');
        } catch (\Throwable) {
            return 'guest';
        }
    }

    protected function runHook(array $config, string $hookName, mixed &$context): void
    {
        $hookClass = $config['hooks'][$hookName] ?? null;

        if ($hookClass && class_exists($hookClass)) {
            app($hookClass)->handle($context);
        }
    }
}
