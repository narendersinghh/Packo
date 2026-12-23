<?php

namespace App\Models;

class CallHold extends Record
{
    protected $casts = ['expires_at' => 'datetime', 'skip_until' => 'datetime'];
}
