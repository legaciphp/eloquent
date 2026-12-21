<?php

namespace Legaci\Eloquent;

use Illuminate\Database\Eloquent\Builder;

/**
 * Gives a model filter(), which applies an Input's #[Filter] fields that
 * the client sent, and its #[Sort] field's order, as Legaci's
 * Query::filter() does:
 *
 *     final class Note extends Model
 *     {
 *         use Filterable;
 *     }
 *
 *     Note::filter($query)->cursorPaginate($page->perPage);
 *     $user->notes()->filter($query)->paginate($page->perPage);
 *
 * Every value is bound and every column comes from the attributes, so
 * nothing a client sends reaches the SQL as anything but a value.
 *
 * @method static Builder<static> filter(object $input)
 */
trait Filterable
{
    /**
     * @param  Builder<static>  $query
     */
    public function scopeFilter(Builder $query, object $input): void
    {
        InputFilter::apply($query, $input);
    }
}
