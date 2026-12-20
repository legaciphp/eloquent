<?php

namespace Legaci\Eloquent;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Legaci\Pagination\CursorPage;
use Legaci\Pagination\Page;

/**
 * Turns models into output classes, so an action still returns a type that
 * the OpenAPI document, the TypeScript client, and contract checks can read:
 *
 *     #[Get('/notes/{id}')]
 *     public function show(int $id): NoteData
 *     {
 *         return Output::of(NoteData::class, Note::with('author')->findOrFail($id));
 *     }
 *
 * Each constructor parameter reads the attribute with its name or its
 * snake_case name, through the model's casts and accessors, or a relation
 * the query loaded: a model becomes the parameter's class, and a collection
 * becomes a list of the class #[ListOf] names. A relation that wasn't
 * loaded is never loaded here, so a missing with() fails rather than
 * running a query per row.
 */
final class Output
{
    private static ?OutputMapper $mapper = null;

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public static function of(string $class, Model $model): object
    {
        return self::mapper()->model($class, $model);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  iterable<Model>  $models  Such as a collection from get()
     * @return list<T>
     */
    public static function list(string $class, iterable $models): array
    {
        $list = [];

        foreach ($models as $model) {
            $list[] = self::mapper()->model($class, $model);
        }

        return $list;
    }

    /**
     * A page from paginate(), as Legaci's Page: return it with
     * #[ListOf(NoteData::class)] on the action.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  LengthAwarePaginator<array-key, Model>  $paginator
     * @return Page<T>
     */
    public static function page(string $class, LengthAwarePaginator $paginator): Page
    {
        return Page::of(self::list($class, $paginator->items()), $paginator->total(), $paginator->currentPage(), $paginator->perPage());
    }

    /**
     * A slice from cursorPaginate(), as Legaci's CursorPage. Clients send its
     * next_cursor back as ?cursor=, which cursorPaginate() reads by default.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  CursorPaginator<array-key, Model>  $paginator
     * @return CursorPage<T>
     */
    public static function cursorPage(string $class, CursorPaginator $paginator): CursorPage
    {
        return CursorPage::of(self::list($class, $paginator->items()), $paginator->nextCursor()?->encode(), $paginator->perPage());
    }

    private static function mapper(): OutputMapper
    {
        return self::$mapper ??= new OutputMapper();
    }
}
