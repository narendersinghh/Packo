<?php

namespace App\Models;

use App\Models\Concerns\Audited;

class Vendor extends Record
{
    use Audited;

    public const KINDS = ['transporter' => 'Transporter', 'packing' => 'Packing contractor', 'labour' => 'Labour contractor', 'other' => 'Other'];

    protected $hidden = ['bank_details'];

    protected $casts = ['bank_details' => 'encrypted:array', 'active' => 'boolean'];
}
