<?php

namespace MiniQL\Tests\Support;

use MiniQL\Contracts\MutationHandlerInterface;

class BoomMutation implements MutationHandlerInterface
{
    public function handle(array $node): mixed
    {
        User::create(['name' => 'ghost', 'email' => 'ghost@x.com', 'password' => 'p']);

        throw new \RuntimeException('SQLSTATE[HY000]: secret table detail');
    }
}
