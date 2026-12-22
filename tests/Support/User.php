<?php

namespace MiniQL\Tests\Support;

use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    protected $table   = 'users';
    protected $guarded = [];

    public function posts()
    {
        return $this->hasMany(Post::class);
    }
}
