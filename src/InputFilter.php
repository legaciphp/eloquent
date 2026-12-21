<?php

namespace Legaci\Eloquent;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Legaci\Database\Filter;
use Legaci\Database\Sort;
use Legaci\Http\FieldNames;
use LogicException;
use ReflectionClass;

/**
 * Applies an Input's #[Filter] and #[Sort] fields to an Eloquent query,
 * with the same meaning Legaci's Query::filter() gives them.
 */
final class InputFilter
{
    /**
     * Each class's #[Filter] and #[Sort] fields, read by reflection once,
     * since a worker filters with the same classes on every request.
     *
     * @var array<class-string, list<array{string, Filter|Sort, ?string}>>
     */
    private static array $fields = [];

    /**
     * @param  Builder<covariant Model>  $query
     */
    public static function apply(Builder $query, object $input): void
    {
        foreach (self::$fields[$input::class] ??= self::describe($input::class) as [$property, $attribute, $column]) {
            $value = $input->{$property};

            if ($attribute instanceof Sort) {
                foreach ($value === null ? [] : $attribute->orders($value) as [$sortColumn, $direction]) {
                    $query->orderBy($query->qualifyColumn($sortColumn), $direction);
                }
            } elseif ($value !== null && $value !== []) {
                self::where($query, $query->qualifyColumn((string) $column), $attribute->op, $value);
            }
        }
    }

    /**
     * @param  Builder<covariant Model>  $query
     */
    private static function where(Builder $query, string $column, string $op, mixed $value): void
    {
        if (is_array($value)) {
            match ($op) {
                '=' => $query->whereIn($column, $value),
                '!=' => $query->whereNotIn($column, $value),
                default => throw new LogicException("A list can only filter [$column] with = or !=, not [$op]."),
            };

            return;
        }

        if ($op === 'contains' || $op === 'starts_with') {
            // "!" escapes the wildcards, since a backslash means different things to each database.
            $pattern = strtr((string) $value, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $wrapped = $query->getQuery()->getGrammar()->wrap($column);
            // @phpstan-ignore argument.type (the column comes from the #[Filter] attribute, never the client, and wrap() quotes it)
            $query->whereRaw("lower($wrapped) like lower(?) escape '!'", [($op === 'contains' ? '%' : '').$pattern.'%']);

            return;
        }

        $query->where($column, $op, $value);
    }

    /**
     * @param  class-string  $class
     * @return list<array{string, Filter|Sort, ?string}>
     */
    private static function describe(string $class): array
    {
        $fields = [];

        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $attribute = ($parameter->getAttributes(Filter::class)[0] ?? $parameter->getAttributes(Sort::class)[0] ?? null)?->newInstance();

            if ($attribute === null) {
                continue;
            }

            if (! $parameter->isPromoted()) {
                throw new LogicException("$class's {$parameter->getName()} must be a promoted public property for filter() to read it.");
            }

            $column = $attribute instanceof Filter ? ($attribute->column ?? FieldNames::snake($parameter->getName())) : null;
            $fields[] = [$parameter->getName(), $attribute, $column];
        }

        return $fields ?: throw new LogicException("$class has no #[Filter] or #[Sort] fields for filter() to apply.");
    }
}
