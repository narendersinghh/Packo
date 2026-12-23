<?php

namespace App\Models\Concerns;

use App\Models\Company;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Limits every query to the current company and stamps new records with it.
 * With no company set, queries return nothing and creating a record fails.
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope('company', function (Builder $query) {
            $id = app(Tenant::class)->id();
            $id === null
                ? $query->whereRaw('1 = 0')
                : $query->where($query->getModel()->qualifyColumn('company_id'), $id);
        });

        static::creating(function ($model) {
            $model->company_id = app(Tenant::class)->company()->id;
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
