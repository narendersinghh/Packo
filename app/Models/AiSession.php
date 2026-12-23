<?php

namespace App\Models;

class AiSession extends Record
{
    protected $casts = ['filled' => 'array', 'ended_at' => 'datetime'];
}
