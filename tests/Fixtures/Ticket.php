<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Legaci\Eloquent\Filterable;

final class Ticket extends Model
{
    use Filterable;

    public $timestamps = false;

    /** @var array<string, string> */
    protected $casts = ['status' => TicketStatus::class];
}
