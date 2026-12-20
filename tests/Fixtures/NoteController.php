<?php

namespace Tests\Fixtures;

use Legaci\Eloquent\Output;
use Legaci\Pagination\CursorInput;
use Legaci\Pagination\CursorPage;
use Legaci\Pagination\Page;
use Legaci\Pagination\PageInput;
use Legaci\Routing\Attributes\Get;
use Legaci\Validation\Rules\ListOf;

final class NoteController
{
    #[Get('/notes', name: 'notes.index')]
    #[ListOf(NoteData::class)]
    public function index(PageInput $page): Page
    {
        // paginate() reads ?page= itself; PageInput validates it and documents it.
        return Output::page(NoteData::class, Note::with('author')->orderBy('id')->paginate($page->perPage));
    }

    #[Get('/feed', name: 'notes.feed')]
    #[ListOf(NoteData::class)]
    public function feed(CursorInput $page): CursorPage
    {
        return Output::cursorPage(NoteData::class, Note::with('author')->orderBy('id')->cursorPaginate($page->perPage));
    }

    #[Get('/notes/{id}', name: 'notes.show', errors: [404])]
    public function show(int $id): NoteData
    {
        $note = Note::with('author', 'comments')->find($id) ?? abort(404);

        return Output::of(NoteData::class, $note);
    }
}
