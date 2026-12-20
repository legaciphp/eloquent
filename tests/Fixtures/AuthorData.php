<?php

namespace Tests\Fixtures;

final class AuthorData
{
    public function __construct(public int $id, public string $displayName)
    {
    }
}
