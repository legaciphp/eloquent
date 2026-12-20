<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Legaci\Eloquent\BelongsToTenant;

class Project extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }
}
