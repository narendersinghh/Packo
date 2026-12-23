<?php

namespace App\Jobs;

use App\Services\WhatsAppCampaigns;

/** Sends the next part of a campaign. */
class RunWhatsAppCampaign extends CompanyJob
{
    public int $tries = 1; // the next minute brings a new one

    public function __construct(private int $campaignId)
    {
        parent::__construct();
    }

    protected function run(): void
    {
        WhatsAppCampaigns::batch($this->campaignId);
    }
}
