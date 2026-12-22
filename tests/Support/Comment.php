<?php

namespace MiniQL\Tests\Support;

use Illuminate\Database\Eloquent\Model;

class Comment extends Model
{
    protected $table   = 'comments';
    protected $guarded = [];
}
