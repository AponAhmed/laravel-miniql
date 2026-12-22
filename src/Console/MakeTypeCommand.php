<?php

namespace MiniQL\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

/**
 * Inspect an Eloquent model and draft its MiniQL schema entry.
 *
 * Meant for humans and coding agents alike: it never edits config files, it
 * prints a snippet (or --json) plus what it excluded and why, so the result
 * can be reviewed before being pasted into config/miniql.php.
 */
class MakeTypeCommand extends Command
{
    protected $signature = 'miniql:make-type
        {model : Model class (App\Models\Post) or short name (Post)}
        {--name= : Type name used in queries (default: plural snake_case of the model)}
        {--json : Output machine-readable JSON instead of a PHP snippet}';

    protected $description = 'Draft a MiniQL schema entry for an Eloquent model (never writes files)';

    /** Column-name fragments that are never exposed by default. */
    protected array $sensitive = [
        'password', 'token', 'secret', 'api_key', 'apikey', 'private_key',
        'two_factor', 'recovery_code', 'card_number', 'cvv',
    ];

    public function handle(): int
    {
        $class = $this->resolveModel((string) $this->argument('model'));

        if (!$class) {
            $this->error('Model [' . $this->argument('model') . '] not found or not an Eloquent model.');
            return self::FAILURE;
        }

        /** @var Model $model */
        $model = new $class;
        $type  = $this->option('name') ?: Str::snake(Str::pluralStudly(class_basename($class)));

        try {
            $columns = $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());
        } catch (\Throwable $e) {
            $this->error("Could not read columns of table [{$model->getTable()}]: " . $e->getMessage());
            return self::FAILURE;
        }

        if (!$columns) {
            $this->error("Table [{$model->getTable()}] has no columns (not migrated?).");
            return self::FAILURE;
        }

        [$fields, $excluded] = $this->pickFields($model, $columns);
        [$relations, $notes] = $this->pickRelations($model, $class, $type);

        if (isset(config('miniql.models', [])[$type])) {
            $notes[] = "Type [{$type}] is already registered in config/miniql.php; this is a draft to compare against.";
        }

        $entry = [
            'model'     => $class,
            'fields'    => array_values($fields),
            'relations' => $relations,
        ];

        if ($this->option('json')) {
            $this->line(json_encode([
                'type' => $type, 'entry' => $entry, 'excluded' => $excluded, 'notes' => $notes,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line($this->render($type, $entry));
        $this->newLine();

        foreach ($excluded as $col => $why) {
            $this->line("  <comment>excluded</comment> {$col} ({$why})");
        }
        foreach ($notes as $note) {
            $this->line("  <comment>note</comment> {$note}");
        }

        $this->newLine();
        $this->line('Review the fields, paste into config/miniql.php under "models", then run: php artisan miniql:schema-validate');

        return self::SUCCESS;
    }

    protected function resolveModel(string $name): ?string
    {
        $candidates = [ltrim($name, '\\'), 'App\\Models\\' . ltrim($name, '\\'), 'App\\' . ltrim($name, '\\')];

        foreach ($candidates as $c) {
            if (class_exists($c) && is_subclass_of($c, Model::class)) {
                return $c;
            }
        }

        return null;
    }

    /**
     * @return array{0: string[], 1: array<string,string>} [fields, excluded => reason]
     */
    protected function pickFields(Model $model, array $columns): array
    {
        $hidden   = $model->getHidden();
        $fields   = [];
        $excluded = [];

        foreach ($columns as $col) {
            if (in_array($col, $hidden, true)) {
                $excluded[$col] = 'in $hidden';
            } elseif ($this->isSensitive($col)) {
                $excluded[$col] = 'looks sensitive';
            } else {
                $fields[] = $col;
            }
        }

        return [$fields, $excluded];
    }

    protected function isSensitive(string $column): bool
    {
        $c = strtolower($column);

        foreach ($this->sensitive as $needle) {
            if (str_contains($c, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Find relations from public methods that *declare* an Eloquent relation return
     * type (undeclared methods are never invoked — calling arbitrary methods is unsafe).
     *
     * @return array{0: array, 1: string[]} [relations config, notes]
     */
    protected function pickRelations(Model $model, string $class, string $type): array
    {
        $registered = config('miniql.models', []);
        $relations  = [];
        $notes      = [];

        foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->class !== $class || $m->isStatic() || $m->getNumberOfParameters() > 0) {
                continue;
            }

            $returnType = $m->getReturnType();
            if (!$returnType instanceof \ReflectionNamedType || !is_subclass_of($returnType->getName(), Relation::class)) {
                continue;
            }

            $name    = $m->getName();
            $related = $model->{$name}()->getRelated()::class;
            $target  = null;

            foreach ($registered as $regType => $def) {
                if (($def['model'] ?? null) === $related) {
                    $target = $regType;
                    break;
                }
            }

            if ($target === null) {
                $suggest  = Str::snake(Str::pluralStudly(class_basename($related)));
                $notes[]  = "Relation [{$name}] -> " . class_basename($related)
                          . " is left out: its model isn't registered. Run miniql:make-type for it first (suggested type: {$suggest}), then add the relation.";
                continue;
            }

            // List form works when the relation name resolves to the type (same / plural);
            // otherwise an explicit relation => type map entry is required.
            if ($name === $target || Str::plural($name) === $target) {
                $relations[] = $name;
            } else {
                $relations[$name] = $target;
            }
        }

        return [$relations, $notes];
    }

    protected function render(string $type, array $entry): string
    {
        $fields = implode(', ', array_map(fn ($f) => "'{$f}'", $entry['fields']));

        $rels = [];
        foreach ($entry['relations'] as $k => $v) {
            $rels[] = is_int($k) ? "'{$v}'" : "'{$k}' => '{$v}'";
        }

        return implode("\n", [
            "'{$type}' => [",
            "    'model'     => \\{$entry['model']}::class,",
            "    'fields'    => [{$fields}],",
            "    'relations' => [" . implode(', ', $rels) . "],",
            "    'mutations' => [],",
            "    'hooks'     => [],",
            "    'scopes'    => [],",
            "    'meta'      => [],",
            "],",
        ]);
    }
}
