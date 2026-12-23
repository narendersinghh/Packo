<?php

namespace App\Models;

use App\Models\Concerns\Audited;

/** A company's own prices for one kind of move, in rupees. Nothing is filled in until the admin does it. */
class RateCard extends Record
{
    use Audited;

    protected $casts = ['rates' => 'array', 'vehicles' => 'array', 'is_default' => 'boolean', 'active' => 'boolean'];
}
