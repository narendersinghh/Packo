<?php

namespace App\Models;

class SavedView extends Record
{
    protected $casts = ['filters' => 'array'];
}
