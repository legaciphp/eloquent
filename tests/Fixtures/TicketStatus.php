<?php

namespace Tests\Fixtures;

enum TicketStatus: string
{
    case Draft = 'draft';
    case Review = 'review';
    case Done = 'done';
}
