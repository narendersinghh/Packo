<?php

namespace App\Models;

use App\Support\Brand;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One row for each different error, with how often it happened. Written by App\Services\Errors. */
class ErrorLog extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['fingerprint', 'company_id'];

    protected $casts = ['first_at' => 'datetime', 'last_at' => 'datetime', 'solved_at' => 'datetime', 'came_back' => 'boolean'];

    /**
     * The company's own errors. Errors from before anyone signed in belong to no company,
     * so they are shown only when there is a single company on the server.
     */
    public static function mine(): Builder
    {
        $id = app(Tenant::class)->company()->id;

        return self::query()->whereIn('company_id', Brand::onlyCompany() ? [0, $id] : [$id]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function solver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solved_by');
    }
}
