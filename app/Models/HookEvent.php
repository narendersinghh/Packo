<?php

namespace App\Models;

class HookEvent extends Record
{
    // Encrypted, because services send customer names and phone numbers.
    protected $casts = ['payload' => 'encrypted:array'];

    protected $hidden = ['payload'];
}
