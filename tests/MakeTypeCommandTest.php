<?php

namespace MiniQL\Tests;

use Illuminate\Support\Facades\Artisan;
use MiniQL\Tests\Support\{Comment, Post, User};

class MakeTypeCommandTest extends EngineTestCase
{
    protected function draft(string $model, array $opts = []): array
    {
        Artisan::call('miniql:make-type', ['model' => $model, '--json' => true] + $opts);

        return json_decode(Artisan::output(), true);
    }

    public function test_sensitive_columns_are_excluded(): void
    {
        $d = $this->draft(User::class);

        $this->assertSame('users', $d['type']);
        $this->assertSame(['id', 'name', 'email', 'created_at', 'updated_at'], $d['entry']['fields']);
        $this->assertArrayHasKey('password', $d['excluded']);
    }

    public function test_hidden_attributes_are_excluded(): void
    {
        $d = $this->draft(Post::class);
        $this->assertContains('title', $d['entry']['fields']);

        // a model with $hidden
        $hiddenModel = new class extends \Illuminate\Database\Eloquent\Model {
            protected $table  = 'posts';
            protected $hidden = ['title'];
        };
        $d = $this->draft($hiddenModel::class);
        $this->assertNotContains('title', $d['entry']['fields']);
        $this->assertSame('in $hidden', $d['excluded']['title']);
    }

    public function test_registered_relation_targets_are_listed_unregistered_are_noted(): void
    {
        $d = $this->draft(Post::class);

        $this->assertSame(['user', 'comments'], $d['entry']['relations']);

        // drop 'comments' from the registered schema -> relation left out with a note
        $models = config('miniql.models');
        unset($models['comments']);
        config(['miniql.models' => $models]);

        $d = $this->draft(Post::class);
        $this->assertSame(['user'], $d['entry']['relations']);
        $this->assertStringContainsString('comments', implode(' ', $d['notes']));
    }

    public function test_non_matching_relation_name_uses_explicit_map(): void
    {
        $model = new class extends \Illuminate\Database\Eloquent\Model {
            protected $table = 'posts';
            public function writer(): \Illuminate\Database\Eloquent\Relations\BelongsTo
            {
                return $this->belongsTo(User::class, 'user_id');
            }
        };

        $d = $this->draft($model::class);
        $this->assertSame(['writer' => 'users'], $d['entry']['relations']);
    }

    public function test_unknown_model_fails_and_never_writes_files(): void
    {
        $before = file_get_contents(base_path('composer.json'));

        $this->assertSame(1, Artisan::call('miniql:make-type', ['model' => 'Nope']));
        $this->assertSame($before, file_get_contents(base_path('composer.json')));
    }

    public function test_php_snippet_output(): void
    {
        Artisan::call('miniql:make-type', ['model' => Post::class, '--name' => 'articles']);
        $out = Artisan::output();

        $this->assertStringContainsString("'articles' => [", $out);
        $this->assertStringContainsString("'relations' => ['user', 'comments']", $out);
    }
}
