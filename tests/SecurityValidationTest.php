<?php

namespace MiniQL\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

class SecurityValidationTest extends EngineTestCase
{
    #[DataProvider('forbiddenColumnPayloads')]
    public function test_every_column_reference_is_whitelisted(array $node): void
    {
        $r = $this->q(['users' => $node]);

        $this->assertNotEmpty($r['errors'], 'expected a validation error');
        $this->assertSame([], $r['data']);
    }

    public static function forbiddenColumnPayloads(): array
    {
        return [
            'where'              => [['where' => ['password' => 'x']]],
            'whereIn'            => [['whereIn' => ['password' => ['x']]]],
            'whereNull'          => [['whereNull' => ['password']]],
            'whereNotNull'       => [['whereNotNull' => ['password']]],
            'search.fields'      => [['search' => ['term' => 'a', 'fields' => ['password']]]],
            'orderBy'            => [['orderBy' => 'password']],
            'relation fields'    => [['relations' => ['posts' => ['fields' => ['secret']]]]],
            'relation where'     => [['relations' => ['posts' => ['where' => ['secret' => 1]]]]],
            'relation orderBy'   => [['relations' => ['posts' => ['orderBy' => 'secret']]]],
            'nested relation'    => [['relations' => ['posts' => ['relations' => ['comments' => ['fields' => ['secret']]]]]]],
        ];
    }

    public function test_operator_allowlist(): void
    {
        foreach (['IS NOT', 'sounds like', '; drop table users', 'regexp'] as $op) {
            $r = $this->q(['users' => ['where' => ['id' => ['op' => $op, 'value' => 1]]]]);
            $this->assertNotEmpty($r['errors'], "operator [{$op}] should be rejected");
        }
    }

    public function test_null_value_with_comparison_operator_is_a_validation_error_not_a_500(): void
    {
        $r = $this->q(['users' => ['where' => ['id' => ['op' => '>', 'value' => null]]]]);
        $this->assertNotEmpty($r['errors']);
    }

    #[DataProvider('malformedPayloads')]
    public function test_malformed_shapes_give_validation_errors_not_exceptions(array $node): void
    {
        $r = $this->q(['users' => $node]);
        $this->assertNotEmpty($r['errors']);
    }

    public static function malformedPayloads(): array
    {
        return [
            'fields string'     => [['fields' => 'id']],
            'fields nested'     => [['fields' => [['id']]]],
            'where string'      => [['where' => 'x']],
            'whereIn scalar'    => [['whereIn' => ['id' => 1]]],
            'limit array'       => [['limit' => [1]]],
            'limit negative'    => [['limit' => -5]],
            'page zero'         => [['page' => 0, 'perPage' => 1]],
            'relations string'  => [['relations' => 'posts']],
            'orderBy bad dir'   => [['orderBy' => ['column' => 'id', 'direction' => 'sideways']]],
            'search no term'    => [['search' => ['fields' => ['name']]]],
        ];
    }

    public function test_query_node_must_be_object(): void
    {
        $r = \MiniQL\Facades\MiniQL::execute(['query' => ['users' => 'x']]);
        $this->assertNotEmpty($r['errors']);
    }

    public function test_perpage_over_max_is_rejected(): void
    {
        $r = $this->q(['users' => ['page' => 1, 'perPage' => 101]]);
        $this->assertNotEmpty($r['errors']);
    }

    public function test_unresolvable_relation_is_a_validation_error(): void
    {
        config(['miniql.models.users.relations' => ['posts', 'mystery']]);
        $this->app->forgetInstance(\MiniQL\Schema\SchemaRegistry::class);
        $this->app->forgetInstance(\MiniQL\Schema\SchemaValidator::class);
        $this->app->forgetInstance(\MiniQL\Engine\QueryEngine::class);
        $this->app->forgetInstance(\MiniQL\Engine\MutationEngine::class);
        $this->app->forgetInstance('miniql');

        $r = $this->q(['users' => ['relations' => ['mystery' => []]]]);
        $this->assertStringContainsString('registered type', $r['errors'][0]['message']);
    }
}
