<?php

namespace MiniQL\Tests;

use MiniQL\Tests\Support\User;

class MutationAndCacheTest extends EngineTestCase
{
    public function test_mutation_runs_before_query_in_same_request(): void
    {
        $r = \MiniQL\Facades\MiniQL::execute([
            'mutation' => ['renameUser' => ['id' => 1, 'data' => ['name' => 'Alicia'], 'name' => 'Alicia']],
            'query'    => ['users' => ['where' => ['id' => 1], 'fields' => ['name']]],
        ]);

        $this->assertSame([], $r['errors']);
        $this->assertSame('Alicia', $r['data']['users'][0]['name']);
    }

    public function test_failed_mutation_rolls_back_and_hides_internal_error(): void
    {
        config(['miniql.errors.expose_sql' => false]);

        $r = \MiniQL\Facades\MiniQL::execute(['mutation' => ['boom' => []]]);

        $this->assertSame('Mutation failed.', $r['errors'][0]['message']);
        $this->assertSame(0, User::where('email', 'ghost@x.com')->count());
    }

    public function test_failed_mutation_skips_the_query(): void
    {
        $r = \MiniQL\Facades\MiniQL::execute([
            'mutation' => ['boom' => []],
            'query'    => ['users' => []],
        ]);

        $this->assertArrayNotHasKey('users', $r['data']);
    }

    public function test_invalid_query_prevents_mutations_from_running(): void
    {
        $r = \MiniQL\Facades\MiniQL::execute([
            'mutation' => ['renameUser' => ['id' => 1, 'name' => 'Hacked']],
            'query'    => ['users' => ['where' => ['password' => 'x']]],
        ]);

        $this->assertNotEmpty($r['errors']);
        $this->assertSame('Alice', User::find(1)->name);
    }

    public function test_mutation_validation_error_is_client_visible(): void
    {
        $r = \MiniQL\Facades\MiniQL::execute(['mutation' => ['renameUser' => ['id' => 1]]]);
        $this->assertStringContainsString('validation failed', $r['errors'][0]['message']);
    }

    protected function enableCache(): void
    {
        config(['miniql.cache.enabled' => true, 'miniql.cache.store' => 'array']);
        foreach ([\MiniQL\Cache\QueryCache::class, \MiniQL\Engine\QueryEngine::class,
                  \MiniQL\Engine\MutationEngine::class, 'miniql'] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
    }

    public function test_cache_serves_repeat_queries_and_mutation_invalidates_it(): void
    {
        $this->enableCache();
        $query = ['users' => ['where' => ['id' => 1], 'fields' => ['name']]];

        $this->assertSame('Alice', $this->q($query)['data']['users'][0]['name']);

        // Out-of-band write (bypasses MiniQL) — cached read must stay stale...
        User::whereKey(1)->update(['name' => 'Direct']);
        $this->assertSame('Alice', $this->q($query)['data']['users'][0]['name']);

        // ...until a MiniQL mutation touches the type.
        \MiniQL\Facades\MiniQL::execute(['mutation' => ['renameUser' => ['id' => 1, 'name' => 'Final']]]);
        $this->assertSame('Final', $this->q($query)['data']['users'][0]['name']);
    }

    public function test_cache_is_isolated_per_user(): void
    {
        $this->enableCache();
        $query = ['users' => ['fields' => ['id'], 'limit' => 1]];

        $this->actingAs((new \Illuminate\Foundation\Auth\User)->forceFill(['id' => 1]));
        $this->q($query);
        $keysAsUser1 = $this->cacheKeyFor($query);

        $this->app['auth']->forgetGuards();
        $this->actingAs((new \Illuminate\Foundation\Auth\User)->forceFill(['id' => 2]));

        $this->assertNotSame($keysAsUser1, $this->cacheKeyFor($query));
    }

    protected function cacheKeyFor(array $node): string
    {
        $engine = $this->app->make(\MiniQL\Engine\QueryEngine::class);
        $m      = new \ReflectionMethod($engine, 'cacheScope');
        $m->setAccessible(true);

        return $this->app->make(\MiniQL\Cache\QueryCache::class)->makeKey('users', $node, $m->invoke($engine));
    }

    public function test_flush_does_not_wipe_unrelated_cache_entries(): void
    {
        $this->enableCache();
        cache()->put('app-key', 'keep-me');

        $this->app->make(\MiniQL\Cache\QueryCache::class)->flush();

        $this->assertSame('keep-me', cache()->get('app-key'));
    }
}
