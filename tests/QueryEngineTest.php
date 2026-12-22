<?php

namespace MiniQL\Tests;

use Illuminate\Support\Facades\DB;

class QueryEngineTest extends EngineTestCase
{
    public function test_basic_query_returns_only_whitelisted_fields(): void
    {
        $r = $this->q(['users' => ['where' => ['name' => 'Alice']]]);

        $this->assertSame([], $r['errors']);
        $this->assertCount(1, $r['data']['users']);
        $this->assertSame(['id', 'name', 'email'], array_keys($r['data']['users'][0]));
    }

    public function test_relation_without_fields_uses_related_whitelist_not_raw_attributes(): void
    {
        $r = $this->q(['posts' => ['limit' => 1, 'relations' => ['user' => []]]]);

        $this->assertSame([], $r['errors']);
        $user = $r['data']['posts'][0]['user'];
        $this->assertArrayNotHasKey('password', $user);
        $this->assertSame(['id', 'name', 'email'], array_keys($user));
    }

    public function test_nested_relations_are_eager_loaded_without_n_plus_one(): void
    {
        DB::enableQueryLog();

        $r = $this->q(['users' => ['relations' => [
            'posts' => ['relations' => ['comments' => ['fields' => ['id', 'body']]]],
        ]]]);

        $this->assertSame([], $r['errors']);
        // users + posts + comments, regardless of row count
        $this->assertCount(3, DB::getQueryLog());
        $this->assertCount(3, $r['data']['users'][0]['posts']);
        $this->assertSame('Comment on 1', $r['data']['users'][0]['posts'][0]['comments'][0]['body']);
    }

    public function test_pagination_honours_the_page_number(): void
    {
        $r = $this->q(['posts' => ['orderBy' => 'id', 'page' => 2, 'perPage' => 3]]);

        $this->assertSame([], $r['errors']);
        $this->assertSame(2, $r['data']['posts']['meta']['current_page']);
        $this->assertSame(4, $r['data']['posts']['meta']['total']);
        $this->assertCount(1, $r['data']['posts']['data']);
    }

    public function test_search_escapes_like_wildcards(): void
    {
        $r = $this->q(['users' => ['search' => ['term' => '%', 'fields' => ['name']]]]);
        $this->assertSame([], $r['data']['users']);

        $r = $this->q(['users' => ['search' => ['term' => 'lic', 'fields' => ['name']]]]);
        $this->assertCount(1, $r['data']['users']);
    }

    public function test_limit_is_capped_even_when_omitted(): void
    {
        config(['miniql.security.max_results' => 2]);

        $this->assertCount(2, $this->q(['posts' => []])['data']['posts']);
        $this->assertCount(2, $this->q(['posts' => ['limit' => 999]])['data']['posts']);
    }

    public function test_advanced_where_operator(): void
    {
        $r = $this->q(['posts' => ['where' => ['id' => ['op' => '>=', 'value' => 3]]]]);
        $this->assertCount(2, $r['data']['posts']);
    }

    public function test_relation_constraints_apply(): void
    {
        $r = $this->q(['users' => [
            'where'     => ['name' => 'Alice'],
            'relations' => ['posts' => ['limit' => 2, 'orderBy' => ['column' => 'id', 'direction' => 'desc']]],
        ]]);

        $ids = array_column($r['data']['users'][0]['posts'], 'id');
        $this->assertSame([3, 2], $ids);
    }

    public function test_fluent_api_is_validated_too(): void
    {
        $this->expectException(\MiniQL\Exceptions\ValidationException::class);

        \MiniQL\Facades\MiniQL::query('users')->where('password', 'x')->get();
    }

    public function test_fluent_api_works(): void
    {
        $rows = \MiniQL\Facades\MiniQL::query('users')->fields(['id', 'name'])->where('name', 'Bob')->get();
        $this->assertSame([['id' => 2, 'name' => 'Bob']], $rows);
    }

    public function test_custom_resolver_cannot_bypass_limits(): void
    {
        config(['miniql.models.posts.resolver' => \MiniQL\Tests\Support\ScopedPostResolver::class, 'miniql.security.max_results' => 1]);
        $this->app->forgetInstance(\MiniQL\Schema\SchemaRegistry::class);
        $this->app->forgetInstance(\MiniQL\Engine\QueryEngine::class);
        $this->app->forgetInstance('miniql');

        $r = $this->q(['posts' => ['where' => ['title' => ['op' => 'like', 'value' => 'Alice%']]]]);

        $this->assertCount(1, $r['data']['posts']);
    }
}
