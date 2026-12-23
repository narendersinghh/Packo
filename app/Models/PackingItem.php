<?php

namespace App\Models;

class PackingItem extends Record
{
    protected $casts = ['loaded' => 'boolean', 'delivered' => 'boolean'];
}
