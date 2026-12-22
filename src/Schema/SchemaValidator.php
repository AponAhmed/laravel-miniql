<?php

namespace MiniQL\Schema;

use MiniQL\Exceptions\ValidationException;

class SchemaValidator
{
    /**
     * Comparison operators a client may use in an advanced `where`.
     */
    public const ALLOWED_OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'like', 'not like'];

    public function __construct(protected SchemaRegistry $registry) {}

    // ──────────────────────────────────────────────
    // Query validation
    // ──────────────────────────────────────────────

    public function validateQueryPayload(mixed $query): void
    {
        if (!is_array($query)) {
            throw new ValidationException('[query] must be an object keyed by type name.');
        }

        $maxNodes = config('miniql.security.max_query_nodes', 10);

        if (count($query) > $maxNodes) {
            throw new ValidationException(
                "Too many query nodes. Max allowed: {$maxNodes}."
            );
        }

        foreach ($query as $type => $node) {
            $this->validateNode((string) $type, $node);
        }
    }

    public function validateNode(string $type, mixed $node, int $depth = 0): void
    {
        $maxDepth = config('miniql.security.max_depth', 5);

        if ($depth > $maxDepth) {
            throw new ValidationException("Query depth exceeds allowed maximum of {$maxDepth}.");
        }

        if (!$this->registry->has($type)) {
            throw new ValidationException(
                "Unknown type: [{$type}]. It is not registered in the schema."
            );
        }

        if (!is_array($node)) {
            throw new ValidationException("Query node for [{$type}] must be an object.");
        }

        $allowed = $this->registry->getAllowedFields($type);

        // fields
        if (array_key_exists('fields', $node)) {
            $this->assertStringList($node['fields'], 'fields', $type);
            foreach ($node['fields'] as $field) {
                if (!in_array($field, $allowed, true)) {
                    throw new ValidationException(
                        "Field [{$field}] is not allowed on type [{$type}]."
                    );
                }
            }
        }

        $this->validateFilters($type, $node, $allowed);
        $this->validateOrderBy($type, $node, $allowed);
        $this->validateLimits($node);

        // relations (recursively — each level is checked against the *related* type)
        if (array_key_exists('relations', $node)) {
            if (!is_array($node['relations'])) {
                throw new ValidationException("[relations] on [{$type}] must be an object.");
            }

            $allowedRelations = $this->registry->getAllowedRelations($type);

            foreach ($node['relations'] as $relKey => $relNode) {
                if (!in_array($relKey, $allowedRelations, true)) {
                    throw new ValidationException(
                        "Relation [{$relKey}] is not allowed on type [{$type}]."
                    );
                }

                $relNode = $relNode ?? [];

                // Resolving the target type may throw SchemaException when the
                // relation points at nothing registered — surfaced as a 422.
                try {
                    $relType = $this->registry->getRelationType($type, (string) $relKey);
                } catch (\MiniQL\Exceptions\SchemaException $e) {
                    throw new ValidationException($e->getMessage(), 0, $e);
                }

                $this->validateNode($relType, $relNode, $depth + 1);
            }
        }
    }

    /**
     * where / whereIn / whereNull / whereNotNull / search
     */
    protected function validateFilters(string $type, array $node, array $allowed): void
    {
        if (array_key_exists('where', $node)) {
            if (!is_array($node['where'])) {
                throw new ValidationException("[where] on [{$type}] must be an object.");
            }

            foreach ($node['where'] as $col => $val) {
                $this->assertColumn((string) $col, $allowed, $type, 'filter on');

                if (is_array($val)) {
                    $op = $val['op'] ?? '=';

                    if (!is_string($op) || !in_array(strtolower($op), self::ALLOWED_OPERATORS, true)) {
                        throw new ValidationException(
                            'Operator [' . (is_scalar($op) ? $op : gettype($op)) . '] is not allowed. '
                            . 'Allowed: ' . implode(', ', self::ALLOWED_OPERATORS) . '.'
                        );
                    }

                    $value = $val['value'] ?? null;
                    if ($value !== null && !is_scalar($value)) {
                        throw new ValidationException("Value for [{$col}] must be a scalar or null.");
                    }

                    if ($value === null && !in_array(strtolower($op), ['=', '!=', '<>'], true)) {
                        throw new ValidationException("Operator [{$op}] on [{$col}] requires a non-null value.");
                    }
                } elseif ($val !== null && !is_scalar($val)) {
                    throw new ValidationException("Value for [{$col}] must be a scalar or null.");
                }
            }
        }

        if (array_key_exists('whereIn', $node)) {
            if (!is_array($node['whereIn'])) {
                throw new ValidationException("[whereIn] on [{$type}] must be an object.");
            }

            foreach ($node['whereIn'] as $col => $values) {
                $this->assertColumn((string) $col, $allowed, $type, 'filter on');

                if (!is_array($values)) {
                    throw new ValidationException("[whereIn.{$col}] must be an array of values.");
                }
                foreach ($values as $v) {
                    if (!is_scalar($v)) {
                        throw new ValidationException("[whereIn.{$col}] may only contain scalar values.");
                    }
                }
            }
        }

        foreach (['whereNull', 'whereNotNull'] as $key) {
            if (array_key_exists($key, $node)) {
                $this->assertStringList($node[$key], $key, $type);
                foreach ($node[$key] as $col) {
                    $this->assertColumn($col, $allowed, $type, 'filter on');
                }
            }
        }

        if (array_key_exists('search', $node)) {
            $search = $node['search'];

            if (!is_array($search) || !isset($search['term']) || !is_scalar($search['term'])) {
                throw new ValidationException("[search] on [{$type}] must be an object with a scalar [term].");
            }

            if (array_key_exists('fields', $search)) {
                $this->assertStringList($search['fields'], 'search.fields', $type);
                foreach ($search['fields'] as $col) {
                    $this->assertColumn($col, $allowed, $type, 'search on');
                }
            }
        }
    }

    protected function validateOrderBy(string $type, array $node, array $allowed): void
    {
        if (empty($node['orderBy'])) {
            return;
        }

        $orderBy = $node['orderBy'];

        if (!is_string($orderBy) && !is_array($orderBy)) {
            throw new ValidationException("[orderBy] on [{$type}] must be a string or an object.");
        }

        $col       = is_array($orderBy) ? ($orderBy['column'] ?? null) : $orderBy;
        $direction = is_array($orderBy) ? ($orderBy['direction'] ?? 'asc') : 'asc';

        if (!is_string($col)) {
            throw new ValidationException("[orderBy.column] on [{$type}] must be a string.");
        }

        $this->assertColumn($col, $allowed, $type, 'order by');

        if (!is_string($direction) || !in_array(strtolower($direction), ['asc', 'desc'], true)) {
            throw new ValidationException('Invalid orderBy direction [' . (is_scalar($direction) ? $direction : gettype($direction)) . '].');
        }
    }

    protected function validateLimits(array $node): void
    {
        foreach (['limit', 'page', 'perPage'] as $key) {
            if (array_key_exists($key, $node) && $node[$key] !== null) {
                if (!is_int($node[$key]) && !(is_string($node[$key]) && ctype_digit($node[$key]))) {
                    throw new ValidationException("[{$key}] must be a positive integer.");
                }
                if ((int) $node[$key] < 1) {
                    throw new ValidationException("[{$key}] must be a positive integer.");
                }
            }
        }

        if (!empty($node['page'])) {
            $maxPerPage = config('miniql.pagination.max_per_page', 100);
            $perPage    = (int) ($node['perPage'] ?? config('miniql.pagination.default_per_page', 15));

            if ($perPage > $maxPerPage) {
                throw new ValidationException(
                    "perPage [{$perPage}] exceeds max allowed [{$maxPerPage}]."
                );
            }
        }
    }

    // ──────────────────────────────────────────────
    // Mutation validation
    // ──────────────────────────────────────────────

    public function validateMutationPayload(mixed $mutations): void
    {
        if (!is_array($mutations)) {
            throw new ValidationException('[mutation] must be an object keyed by mutation name.');
        }

        $globalMutations = $this->registry->getGlobalMutations();

        foreach ($mutations as $name => $node) {
            if (!isset($globalMutations[$name])) {
                throw new ValidationException(
                    "Unknown mutation: [{$name}]. Register it in the schema config."
                );
            }

            if (!is_array($node)) {
                throw new ValidationException("Mutation [{$name}] input must be an object.");
            }
        }
    }

    // ──────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────

    protected function assertColumn(string $col, array $allowed, string $type, string $verb): void
    {
        if (!in_array($col, $allowed, true)) {
            $label = match ($verb) {
                'filter on' => 'filter on',
                'order by'  => 'order by',
                default     => $verb,
            };

            throw new ValidationException(
                "Cannot {$label} [{$col}] — not in allowed fields for [{$type}]."
            );
        }
    }

    protected function assertStringList(mixed $value, string $key, string $type): void
    {
        if (!is_array($value)) {
            throw new ValidationException("[{$key}] on [{$type}] must be an array of strings.");
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new ValidationException("[{$key}] on [{$type}] must be an array of strings.");
            }
        }
    }
}
