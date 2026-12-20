<?php

namespace Tests\Fixtures;

use DateTimeImmutable;
use Legaci\Validation\Rules\ListOf;

final class NoteData
{
    /**
     * @param  list<CommentData>  $comments
     */
    public function __construct(
        public int $id,
        public string $title,
        public bool $pinned,
        public Status $status,
        public array $meta,
        public DateTimeImmutable $createdAt,
        public ?AuthorData $author,
        #[ListOf(CommentData::class)] public array $comments = [],
    ) {
    }
}
