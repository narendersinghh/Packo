<?php

namespace App\Models;

use App\Models\Concerns\Audited;

/** A ready-made answer for the inbox. */
class WaReply extends Record
{
    use Audited;
}
