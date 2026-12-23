<?php

namespace App\Models;

class DocumentLine extends Record
{
    protected $casts = ['qty' => 'float', 'tax_rate' => 'float'];
}
