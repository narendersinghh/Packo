<?php

namespace App\Jobs;

use App\Services\PayLinks;

/** After money or an invoice changes: closes payment links that ask for too much. */
class CheckPayLinks extends CompanyJob
{
    public function __construct(private int $leadId)
    {
        parent::__construct();
    }

    protected function run(): void
    {
        PayLinks::check($this->leadId);
    }
}
