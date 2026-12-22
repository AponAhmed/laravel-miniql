<?php

namespace MiniQL\Tests\Support;

use MiniQL\Resolvers\BaseResolver;

class ScopedPostResolver extends BaseResolver
{
    protected function model(): string
    {
        return Post::class;
    }
}
