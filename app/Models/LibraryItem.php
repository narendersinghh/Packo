<?php

namespace App\Models;

use App\Models\Concerns\Audited;
class LibraryItem extends Record
{
    use Audited;

    protected $casts = ['cft' => 'float'];
}
