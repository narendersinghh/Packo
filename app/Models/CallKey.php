<?php

namespace App\Models;

class CallKey extends Record
{
    protected $casts = ['private_key' => 'encrypted'];

    protected $hidden = ['private_key'];
}
