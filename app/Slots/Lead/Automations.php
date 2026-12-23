<?php

namespace App\Slots\Lead;

use App\Models\AutomationRun;
use App\Models\Lead;

/** What the automations did for this lead and will do next. */
class Automations
{
    public static function data(Lead $lead): ?array
    {
        $runs = AutomationRun::where('lead_id', $lead->id)->with(['automation:id,name', 'log:id,automation_run_id,position,result,detail,created_at'])->latest('id')->limit(5)->get();

        return $runs->isEmpty() ? null : $runs->map(fn ($r) => $r->only('id', 'status', 'note', 'next_at', 'created_at', 'automation', 'log'))->all();
    }
}
