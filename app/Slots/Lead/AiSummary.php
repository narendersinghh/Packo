<?php

namespace App\Slots\Lead;

use App\Models\Lead;
use App\Models\LeadSummary;
use App\Services\Ai;

/** The saved summary. A new one is made only when somebody asks for it. */
class AiSummary
{
    public static function data(Lead $lead): ?array
    {
        $s = LeadSummary::where('lead_id', $lead->id)->with('user:id,name')->first();

        return ['problem' => Ai::problem(), 'made' => $s ? [...$s->only('summary', 'next_step', 'updated_at'), 'by' => $s->user?->name] : null];
    }
}
