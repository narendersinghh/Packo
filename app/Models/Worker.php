<?php

namespace App\Models;

use App\Models\Concerns\Audited;

class Worker extends Record
{
    use Audited;

    public const ROLES = ['driver' => 'Driver', 'packer' => 'Packer', 'loader' => 'Loader', 'supervisor' => 'Supervisor'];

    protected $hidden = ['licence_reminded'];

    protected $casts = ['active' => 'boolean', 'licence_expires_on' => 'date:Y-m-d'];
}
