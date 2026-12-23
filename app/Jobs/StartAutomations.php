<?php

namespace App\Jobs;

use App\Services\AutomationRunner;

class StartAutomations extends CompanyJob
{
    public function __construct(private string $trigger, private int $leadId, private array $data, private array $chain)
    {
        parent::__construct();
    }

    protected function run(): void
    {
        AutomationRunner::start($this->trigger, $this->leadId, $this->data, $this->chain);
    }
}
