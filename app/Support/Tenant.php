<?php

namespace App\Support;

use App\Models\Company;

/** The company whose data the current request, command or job may touch. */
class Tenant
{
    private ?Company $company = null;

    public function set(?Company $company): void
    {
        $this->company = $company;
    }

    public function id(): ?int
    {
        return $this->company?->id;
    }

    public function company(): Company
    {
        return $this->company ?? throw new \LogicException('No company is set for this request.');
    }
}
