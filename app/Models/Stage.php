<?php

namespace App\Models;

use App\Models\Concerns\Audited;

class Stage extends Record
{
    use Audited;

    protected $casts = ['is_initial' => 'boolean'];
}
