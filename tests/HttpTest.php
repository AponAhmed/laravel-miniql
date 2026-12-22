<?php

namespace MiniQL\Tests;

class HttpTest extends EngineTestCase
{
    public function test_query_endpoint_ok(): void
    {
        $this->postJson('/api/miniql', ['query' => ['users' => ['fields' => ['id']]]])
            ->assertOk()
            ->assertJsonPath('data.users.0.id', 1);
    }

    public function test_validation_failure_is_422(): void
    {
        $this->postJson('/api/miniql', ['query' => ['users' => ['where' => ['password' => 'x']]]])
            ->assertStatus(422);
    }

    public function test_empty_payload_is_400(): void
    {
        $this->postJson('/api/miniql', [])->assertStatus(400);
    }

    public function test_require_auth_blocks_guests_on_every_route(): void
    {
        config(['miniql.security.require_auth' => true]);

        $this->postJson('/api/miniql', ['query' => ['users' => []]])->assertStatus(401);
        $this->getJson('/api/miniql/schema')->assertStatus(401);

        $this->actingAs((new \Illuminate\Foundation\Auth\User)->forceFill(['id' => 1]))
            ->postJson('/api/miniql', ['query' => ['users' => ['limit' => 1]]])
            ->assertOk();
    }

    public function test_introspection_lists_schema(): void
    {
        $this->getJson('/api/miniql/schema')
            ->assertOk()
            ->assertJsonPath('schema.users.fields', ['id', 'name', 'email']);
    }

    public function test_internal_errors_do_not_leak_when_not_debugging(): void
    {
        config(['miniql.errors.expose_sql' => false, 'miniql.errors.expose_trace' => false]);
        config(['miniql.models.users.scopes' => ['doesNotExist']]);
        $this->app->forgetInstance(\MiniQL\Schema\SchemaRegistry::class);
        foreach ([\MiniQL\Schema\SchemaValidator::class, \MiniQL\Engine\QueryEngine::class,
                  \MiniQL\Engine\MutationEngine::class, 'miniql'] as $a) {
            $this->app->forgetInstance($a);
        }

        $res = $this->postJson('/api/miniql', ['query' => ['users' => []]]);

        $res->assertStatus(500)->assertJsonPath('errors.0.message', 'An internal error occurred.');
        $this->assertArrayNotHasKey('trace', $res->json('errors.0'));
    }
}
