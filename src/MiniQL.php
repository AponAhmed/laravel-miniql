<?php

namespace MiniQL;

use MiniQL\Engine\QueryEngine;
use MiniQL\Engine\MutationEngine;
use MiniQL\Schema\SchemaValidator;
use MiniQL\Exceptions\MiniQLException;

class MiniQL
{
    public function __construct(
        protected QueryEngine    $queryEngine,
        protected MutationEngine $mutationEngine,
        protected SchemaValidator $validator
    ) {}

    /**
     * Execute a raw MiniQL payload (query + mutation).
     * Returns ['data' => [...], 'errors' => [...]]
     */
    public function execute(array $payload): array
    {
        $data   = [];
        $errors = [];

        $query    = $payload['query']    ?? null;
        $mutation = $payload['mutation'] ?? null;

        // Validate everything up front so a bad query can't leave already-committed
        // mutations behind it.
        try {
            if (!empty($query)) {
                $this->validator->validateQueryPayload($query);
            }
            if (!empty($mutation)) {
                $this->validator->validateMutationPayload($mutation);
            }
        } catch (MiniQLException $e) {
            return [
                'data'   => [],
                'errors' => [['message' => $e->getMessage(), 'type' => 'validation_error']],
            ];
        }

        // Mutations run first, so the query in the same request sees the new state.
        if (!empty($mutation)) {
            try {
                $data = array_merge($data, $this->mutationEngine->execute($mutation));
            } catch (MiniQLException $e) {
                $errors[] = ['message' => $e->getMessage(), 'type' => 'mutation_error'];
            }
        }

        // If a mutation failed (and rolled back), don't read back half-applied intent.
        if (!empty($query) && empty($errors)) {
            try {
                $data = array_merge($data, $this->queryEngine->execute($query));
            } catch (MiniQLException $e) {
                $errors[] = ['message' => $e->getMessage(), 'type' => 'query_error'];
            }
        }

        return [
            'data'   => $data,
            'errors' => $errors,
        ];
    }

    /**
     * Fluent query builder shortcut:
     *   MiniQL::query('users')->where('id', 1)->fields(['id','name'])->get()
     */
    public function query(string $model): \MiniQL\Query\FluentQuery
    {
        return new \MiniQL\Query\FluentQuery($model, $this->queryEngine, $this->validator);
    }
}
