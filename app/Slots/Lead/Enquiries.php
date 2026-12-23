<?php

namespace App\Slots\Lead;

use App\Models\CapturedLead;
use App\Models\Lead;

/** Where this lead came from, and every time the customer enquired again. */
class Enquiries
{
    public static function data(Lead $lead): ?array
    {
        $rows = CapturedLead::where('lead_id', $lead->id)->latest('id')->limit(10)->get(['id', 'via', 'result', 'campaign', 'campaign_id', 'ad', 'ad_id', 'form', 'form_id', 'landing_page', 'created_at']);

        return $rows->isEmpty() ? null : ['via' => CapturedLead::VIA, 'rows' => $rows->toArray()];
    }
}
