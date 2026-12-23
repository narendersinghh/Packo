<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;

class User extends Authenticatable
{
    use Audited, Notifiable, TwoFactorAuthenticatable;

    public const ROLES = ['admin', 'manager', 'sales'];

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    protected $casts = [
        'active' => 'boolean', 'available' => 'boolean', 'in_rotation' => 'boolean', 'password' => 'hashed',
        'two_factor_confirmed_at' => 'datetime', 'last_assigned_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** Users are not scoped automatically because sign-in runs before a company is known. */
    public function scopeInCompany(Builder $query): void
    {
        $query->where('company_id', app(Tenant::class)->id() ?? 0);
    }

    public function resolveRouteBinding($value, $field = null)
    {
        return $this->newQuery()->inCompany()->where($field ?? 'id', $value)->firstOrFail();
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** Managers and admins see every lead; sales staff see their own. */
    public function seesAll(): bool
    {
        return in_array($this->role, ['admin', 'manager'], true);
    }
}
