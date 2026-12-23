<?php

namespace App\Slots\Lead;

use App\Models\Branch as Model;
use App\Models\Lead;

class Branch
{
    public static function data(Lead $lead): ?array
    {
        return Model::exists() ? ['branch_id' => $lead->branch_id] : null;
    }
}
