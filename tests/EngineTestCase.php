<?php

namespace MiniQL\Tests;

use Illuminate\Support\Facades\Schema;
use MiniQL\MiniQLServiceProvider;
use MiniQL\Tests\Support\{BoomMutation, Comment, Post, RenameUserMutation, User};
use Orchestra\Testbench\TestCase;

abstract class EngineTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [MiniQLServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('miniql.security.rate_limit', 0);
        $app['config']->set('miniql.models', [
            'users' => [
                'model'     => User::class,
                // note: 'password' is a real column but NOT whitelisted
                'fields'    => ['id', 'name', 'email'],
                'relations' => ['posts'],
                'mutations' => [
                    'renameUser' => RenameUserMutation::class,
                    'boom'       => BoomMutation::class,
                ],
            ],
            'posts' => [
                'model'     => Post::class,
                'fields'    => ['id', 'title', 'user_id'],
                'relations' => ['user', 'comments'],
            ],
            'comments' => [
                'model'  => Comment::class,
                'fields' => ['id', 'body', 'post_id'],
            ],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function ($t) {
            $t->id(); $t->string('name'); $t->string('email'); $t->string('password');
            $t->timestamps();
        });
        Schema::create('posts', function ($t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('title');
            $t->timestamps();
        });
        Schema::create('comments', function ($t) {
            $t->id(); $t->unsignedBigInteger('post_id'); $t->string('body');
            $t->timestamps();
        });

        $alice = User::create(['name' => 'Alice', 'email' => 'alice@x.com', 'password' => 'hash-alice']);
        $bob   = User::create(['name' => 'Bob',   'email' => 'bob@x.com',   'password' => 'hash-bob']);

        foreach ([1, 2, 3] as $i) {
            $p = Post::create(['user_id' => $alice->id, 'title' => "Alice post {$i}"]);
            Comment::create(['post_id' => $p->id, 'body' => "Comment on {$i}"]);
        }
        Post::create(['user_id' => $bob->id, 'title' => 'Bob post']);
    }

    protected function q(array $query): array
    {
        return \MiniQL\Facades\MiniQL::execute(['query' => $query]);
    }
}
