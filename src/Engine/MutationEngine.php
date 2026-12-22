<?php

namespace MiniQL\Engine;

use MiniQL\Cache\QueryCache;
use MiniQL\Exceptions\MiniQLException;
use MiniQL\Schema\SchemaRegistry;
use MiniQL\Schema\SchemaValidator;
use MiniQL\Exceptions\MutationException;
use Illuminate\Support\Facades\DB;

class MutationEngine
{
    public function __construct(
        protected SchemaRegistry  $registry,
        protected SchemaValidator $validator,
        protected ?QueryCache     $cache = null
    ) {}

    /**
     * Execute a full mutation payload.
     * Each key is a registered mutation name.
     */
    public function execute(array $mutations): array
    {
        $result  = [];
        $touched = [];

        try {
            DB::transaction(function () use ($mutations, &$result, &$touched) {
                foreach ($mutations as $name => $node) {
                    $result[$name]  = $this->runMutation($name, $node);
                    $touched[]      = $this->registry->getGlobalMutations()[$name]['type'];
                }
            });
        } catch (MiniQLException $e) {
            throw $e; // already client-safe (validation failures etc.)
        } catch (\Throwable $e) {
            if (config('miniql.errors.log_errors', true)) {
                logger()->error('[MiniQL] mutation failed: ' . $e->getMessage(), ['exception' => $e]);
            }

            throw new MutationException(
                config('miniql.errors.expose_sql', false) ? $e->getMessage() : 'Mutation failed.',
                0,
                $e
            );
        }

        // Only after a successful commit, drop cached reads for the touched types.
        if ($this->cache && config('miniql.cache.auto_invalidate', true)) {
            foreach (array_unique($touched) as $type) {
                $this->cache->invalidateType($type);
            }
        }

        return $result;
    }

    protected function runMutation(string $name, array $node): mixed
    {
        $globalMutations = $this->registry->getGlobalMutations();

        if (!isset($globalMutations[$name])) {
            throw new MutationException("Unknown mutation: [{$name}].");
        }

        $handlerClass = $globalMutations[$name]['class'];
        $type         = $globalMutations[$name]['type'];
        $config       = $this->registry->get($type);

        // Run before_mutation hook
        $this->runHook($config, 'before_mutation', $node);

        $handler = app($handlerClass);

        if (!method_exists($handler, 'handle')) {
            throw new MutationException("Mutation handler [{$handlerClass}] must have a handle() method.");
        }

        $result = $handler->handle($node);

        // Run after_mutation hook
        $this->runHook($config, 'after_mutation', $result);

        return $result;
    }

    protected function runHook(array $config, string $hookName, mixed &$context): void
    {
        $hookClass = $config['hooks'][$hookName] ?? null;

        if ($hookClass && class_exists($hookClass)) {
            app($hookClass)->handle($context);
        }
    }
}
