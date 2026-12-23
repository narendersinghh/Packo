<?php

namespace App\Models;

class CallPairCode extends Record
{
    protected $casts = ['expires_at' => 'datetime'];

    protected $hidden = ['code_hash'];
}
