<?php

namespace Legaci\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Legaci\Container\Container;
use LogicException;

/**
 * For a model whose rows belong to one tenant each, by their tenant_id:
 *
 *     final class Project extends Model
 *     {
 *         use BelongsToTenant;
 *     }
 *
 * Its queries, including relations that load it, read only the current
 * tenant's rows, and creating one fills in tenant_id. With no tenant set,
 * queries throw instead of reading every tenant's rows; withoutTenant()
 * opts out, as in Project::withoutTenant()->count(). Creating a row for
 * another tenant, or moving one to another tenant, throws.
 *
 * The column is config('tenancy.column'), tenant_id by default; override
 * getTenantColumn() to change it for one model.
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> withoutTenant()
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope());

        static::creating(function (Model $model) {
            /** @var Model&self $model */
            $column = $model->getTenantColumn();
            $tenant = TenantScope::tenantId($model);
            $given = $model->getAttribute($column);

            if ($given !== null && (string) $given !== (string) $tenant) {
                throw new LogicException(sprintf('Creating %s for tenant %s while acting for tenant %s; use Tenancy::run() to act for it.', $model::class, $given, $tenant));
            }

            $model->setAttribute($column, $tenant);
        });

        static::updating(function (Model $model) {
            /** @var Model&self $model */
            if ($model->isDirty($model->getTenantColumn())) {
                throw new LogicException(sprintf("%s can't move to another tenant by changing %s.", $model::class, $model->getTenantColumn()));
            }
        });
    }

    public function getTenantColumn(): string
    {
        return (string) Container::getInstance()->make('config')->get('tenancy.column', 'tenant_id');
    }
}
