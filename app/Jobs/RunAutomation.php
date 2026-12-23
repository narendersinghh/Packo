<?php

namespace App\Jobs;

use App\Services\AutomationRunner;

class RunAutomation extends CompanyJob
{
    public function __construct(private int $runId)
    {
        parent::__construct();
    }

    protected function run(): void
    {
        AutomationRunner::run($this->runId);
    }
}
