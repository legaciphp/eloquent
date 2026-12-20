<?php

namespace Legaci\Eloquent;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Legaci\Database\RowMapper;
use Legaci\Validation\Rules\ListOf;
use LogicException;

/**
 * Builds output classes from models with Legaci's RowMapper, so a column
 * converts to a parameter's type as it does for Legaci's own queries.
 *
 * @internal Use Output.
 */
final class OutputMapper extends RowMapper
{
    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function model(string $class, Model $model): object
    {
        $attributes = $model->getAttributes();
        $row = [];

        foreach ($this->fields[$class] ??= $this->describe($class) as $field) {
            foreach ($field['columns'] as $column) {
                if ($model->relationLoaded($column)) {
                    $row[$column] = $this->related($class, $field['parameter'], $field['type'], $model->getRelation($column));
                    break;
                }

                // Loading it here would be a query per model; with() loads a list's at once.
                if ($model->isRelation($column)) {
                    if ($field['parameter']->isDefaultValueAvailable()) {
                        break;
                    }

                    throw new LogicException(sprintf("Load [%s]'s relation [%s] with with('%s') to build [%s], or give the parameter a default.", $model::class, $column, $column, $class));
                }

                // Casts and accessors give the value the model's own code sees.
                if ($model->hasCast($column) || $model->hasGetMutator($column) || $model->hasAttributeMutator($column)) {
                    $row[$column] = $model->getAttribute($column);
                    break;
                }

                if (array_key_exists($column, $attributes)) {
                    $row[$column] = $attributes[$column];
                    break;
                }
            }
        }

        return $this->map($class, $row);
    }

    private function related(string $class, \ReflectionParameter $parameter, ?string $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof Model) {
            if ($type === null || ! class_exists($type)) {
                throw new LogicException("Type [$class::\${$parameter->getName()}] as the output class to build from its related model.");
            }

            return $this->model($type, $value);
        }

        $items = ($parameter->getAttributes(ListOf::class)[0] ?? null)?->newInstance()->type;

        if ($items === null || ! class_exists($items)) {
            throw new LogicException("Name the output class of [$class::\${$parameter->getName()}]'s items with #[ListOf].");
        }

        $list = [];

        /** @var iterable<Model> $value */
        foreach ($value as $model) {
            $list[] = $this->model($items, $model);
        }

        return $list;
    }

    protected function cast(?string $type, mixed $value, string $field): mixed
    {
        return match (true) {
            // Related output classes, and enums the model already cast.
            $type !== null && $value instanceof $type => $value,
            // Carbon, from a date cast.
            $value instanceof DateTimeInterface && ($type === DateTimeImmutable::class || $type === DateTimeInterface::class) => DateTimeImmutable::createFromInterface($value),
            default => parent::cast($type, $value, $field),
        };
    }
}
