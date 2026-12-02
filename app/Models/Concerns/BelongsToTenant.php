<?php
namespace App\Models\Concerns;

use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query) {
            $id = app(TenantContext::class)->id();
            $id === null ? $query->whereRaw('1 = 0') : $query->where($query->qualifyColumn('team_id'), $id);
        });
        static::saving(function ($model) {
            $id = app(TenantContext::class)->id();
            if ($id === null || ($model->exists && (int) $model->getOriginal('team_id') !== $id)
                || ($model->team_id !== null && (int) $model->team_id !== $id)) {
                throw new LogicException('A valid team scope is required.');
            }
            $model->team_id = $id;
        });
        static::deleting(function ($model) {
            if (app(TenantContext::class)->id() !== (int) $model->team_id) {
                throw new LogicException('A valid team scope is required.');
            }
        });
    }
}
