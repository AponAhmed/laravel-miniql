<?php

namespace MiniQL\Schema;

use MiniQL\Exceptions\SchemaException;

class SchemaRegistry
{
    public function __construct(protected array $schema) {}

    public function all(): array
    {
        return $this->schema;
    }

    public function has(string $type): bool
    {
        return isset($this->schema[$type]);
    }

    public function get(string $type): array
    {
        if (!$this->has($type)) {
            throw new SchemaException("Unknown type: [{$type}]. Check your miniql.php config.");
        }

        return $this->schema[$type];
    }

    public function getModel(string $type): string
    {
        return $this->get($type)['model'];
    }

    public function getAllowedFields(string $type): array
    {
        return $this->get($type)['fields'] ?? [];
    }

    /**
     * Whitelisted relation names for a type. `relations` may be a list
     * (['posts']) or a relation => target-type map (['author' => 'users']).
     */
    public function getAllowedRelations(string $type): array
    {
        $relations = $this->get($type)['relations'] ?? [];
        $names     = [];

        foreach ($relations as $key => $value) {
            $names[] = is_int($key) ? $value : $key;
        }

        return $names;
    }

    /**
     * Resolve the registered schema type a relation points to, so that the
     * related model's own field whitelist can be enforced.
     *
     * Resolution order: explicit map entry, a type named like the relation,
     * then the plural of the relation name ('user' => 'users').
     */
    public function getRelationType(string $type, string $relation): string
    {
        $declared = $this->get($type)['relations'] ?? [];

        if (isset($declared[$relation]) && is_string($declared[$relation])) {
            $candidates = [$declared[$relation]];
        } else {
            $candidates = [$relation, \Illuminate\Support\Str::plural($relation)];
        }

        foreach ($candidates as $candidate) {
            if ($this->has($candidate)) {
                return $candidate;
            }
        }

        throw new SchemaException(
            "Relation [{$relation}] on [{$type}] does not point to a registered type. "
            . "Register the target type, or declare it as '{$relation}' => '<type>' in 'relations'."
        );
    }

    public function getResolver(string $type): ?string
    {
        return $this->get($type)['resolver'] ?? null;
    }

    public function getMutation(string $type, string $mutationName): ?string
    {
        return $this->get($type)['mutations'][$mutationName] ?? null;
    }

    public function getGlobalMutations(): array
    {
        $all = [];
        foreach ($this->schema as $type => $def) {
            foreach ($def['mutations'] ?? [] as $name => $class) {
                $all[$name] = ['type' => $type, 'class' => $class];
            }
        }
        return $all;
    }

    public function getHooks(string $type): array
    {
        return $this->get($type)['hooks'] ?? [];
    }

    public function getScopes(string $type): array
    {
        return $this->get($type)['scopes'] ?? [];
    }

    /**
     * Return full introspection payload.
     */
    public function introspect(): array
    {
        $result = [];

        foreach ($this->schema as $type => $def) {
            $result[$type] = [
                'fields'    => $def['fields'] ?? [],
                'relations' => $this->getAllowedRelations($type),
                'mutations' => array_keys($def['mutations'] ?? []),
                'meta'      => $def['meta'] ?? [],
            ];
        }

        return $result;
    }
}
