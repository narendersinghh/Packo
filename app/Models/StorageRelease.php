<?php

namespace App\Models;

class StorageRelease extends Record
{
    protected $casts = ['released_on' => 'date:Y-m-d'];
}
