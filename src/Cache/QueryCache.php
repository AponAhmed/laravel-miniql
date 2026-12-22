<?php

namespace MiniQL\Cache;

use Illuminate\Contracts\Cache\Repository;

/**
 * Result cache with version-counter invalidation.
 *
 * Cache stores can't delete by wildcard, so each key embeds a global version
 * and a per-type version. Invalidating a type just bumps its counter; stale
 * entries become unreachable and expire on their own TTL. Works with any
 * cache driver (no tags required) and never touches non-MiniQL keys.
 */
class QueryCache
{
    protected string $prefix = 'miniql:';

    public function __construct(
        protected Repository $store,
        protected int        $ttl,
        protected bool       $enabled
    ) {}

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @param  string  $scope  Isolates entries between callers (e.g. the auth user id),
     *                         so one user's cached result is never served to another.
     */
    public function makeKey(string $type, array $node, string $scope = ''): string
    {
        $global  = $this->version($this->prefix . 'v');
        $typeVer = $this->version($this->prefix . 'v:' . $type);

        return $this->prefix . $type . ':' . $global . '.' . $typeVer . ':'
            . md5($scope . '|' . json_encode($node));
    }

    public function get(string $key): mixed
    {
        return $this->enabled ? $this->store->get($key) : null;
    }

    public function put(string $key, mixed $value): void
    {
        if ($this->enabled) {
            $this->store->put($key, $value, $this->ttl);
        }
    }

    /**
     * Invalidate every cached query for a type (called after mutations).
     */
    public function invalidateType(string $type): void
    {
        if ($this->enabled) {
            $this->bump($this->prefix . 'v:' . $type);
        }
    }

    /**
     * Invalidate every MiniQL entry. Does not flush the underlying store.
     */
    public function flush(): void
    {
        if ($this->enabled) {
            $this->bump($this->prefix . 'v');
        }
    }

    protected function version(string $key): int
    {
        return $this->enabled ? (int) $this->store->get($key, 1) : 1;
    }

    protected function bump(string $key): void
    {
        $this->store->forever($key, $this->version($key) + 1);
    }
}
