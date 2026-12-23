<?php

namespace App\Services;

use App\Models\Lead;

/** Tells the automations that something happened to a lead. Never throws, so it is safe to call anywhere. */
class Automations
{
    /** @param string $trigger such as lead_created, stage_changed, quotation_sent, quotation_accepted, payment_received, job_status, whatsapp_received */
    public static function fire(string $trigger, Lead $lead, array $data = []): void {}
}
