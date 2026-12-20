<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Legaci\Eloquent\BelongsToTenant;

class Task extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];
}
