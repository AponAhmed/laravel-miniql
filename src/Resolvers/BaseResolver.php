<?php

namespace MiniQL\Resolvers;

use MiniQL\Contracts\ResolverInterface;
use Illuminate\Database\Eloquent\Builder;

abstract class BaseResolver implements ResolverInterface
{
    /**
     * Override to provide the Eloquent model class.
     */
    abstract protected function model(): string;

    /**
     * Return the base query for this type. Add tenant / auth scoping here.
     *
     * The engine applies the client's where/search/orderBy/limit/relations on
     * top of whatever you return, so there is no need to re-apply `$node`.
     */
    public function query(array $node): Builder
    {
        return ($this->model())::query();
    }
}
