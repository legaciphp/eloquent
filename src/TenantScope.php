<?php

namespace Legaci\Eloquent;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Legaci\Container\Container;
use Legaci\Tenancy\Tenancy;
use LogicException;

/**
 * Keeps a BelongsToTenant model's queries to the current tenant's rows,
 * and refuses to run with no tenant set, as Legaci's query builder does.
 *
 * @implements Scope<Model>
 */
final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        // @phpstan-ignore method.notFound (only BelongsToTenant models add this scope, and it defines getTenantColumn())
        $builder->where($model->qualifyColumn($model->getTenantColumn()), self::tenantId($model));
    }

    /**
     * Adds withoutTenant() to the model's queries, for work across tenants.
     *
     * @param  Builder<Model>  $builder
     */
    public function extend(Builder $builder): void
    {
        // Not $this inside the closure: a macro may be bound to the builder.
        $scope = $this;
        $builder->macro('withoutTenant', fn (Builder $builder) => $builder->withoutGlobalScope($scope));
    }

    /**
     * The current tenant's ID, or an exception naming the fix.
     */
    public static function tenantId(Model $model): int|string
    {
        return self::tenancy()->id() ?? throw new LogicException(sprintf(
            '%s belongs to tenants, but no tenant is set. Put the route behind the "tenant" middleware, use Tenancy::run(), or call withoutTenant() to query every tenant.',
            $model::class,
        ));
    }

    public static function tenancy(): Tenancy
    {
        return Container::getInstance()->make(Tenancy::class);
    }
}
