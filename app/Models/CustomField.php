<?php

namespace App\Models;

use App\Models\Concerns\Audited;

class CustomField extends Record
{
    use Audited;

    protected $casts = ['options' => 'array', 'required' => 'boolean', 'active' => 'boolean'];

    public const TYPES = ['text', 'textarea', 'number', 'date', 'dropdown', 'yesno'];
}
