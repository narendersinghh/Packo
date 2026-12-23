<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Support\Lookups;

/** An office of the company with its own address and, when it bills from another state, its own GSTIN. */
class Branch extends Record
{
    use Audited;

    protected $casts = ['active' => 'boolean'];

    protected static function booted(): void
    {
        parent::booted();
        static::saved(fn ($b) => Lookups::forget($b->company_id));
        static::deleted(fn ($b) => Lookups::forget($b->company_id));
    }
}
