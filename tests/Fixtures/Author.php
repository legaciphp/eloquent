<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Author extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function notes(): HasMany
    {
        return $this->hasMany(Note::class);
    }

    protected function displayName(): Attribute
    {
        return Attribute::get(fn () => strtoupper($this->name));
    }
}
