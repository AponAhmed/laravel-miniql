<?php

namespace MiniQL\Tests\Support;

use MiniQL\Mutations\BaseMutation;

class RenameUserMutation extends BaseMutation
{
    protected function rules(): array
    {
        return ['name' => 'required|string|max:50'];
    }

    public function handle(array $node): mixed
    {
        $data = $this->validate($node);
        $user = User::findOrFail($node['id']);
        $user->update(['name' => $data['name']]);

        return $user->only(['id', 'name']);
    }
}
