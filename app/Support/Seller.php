<?php

namespace App\Support;

use App\Models\Branch;

/** Who bills the customer: the company, or one of its branches. Decides the address, the GSTIN and the state for tax. */
class Seller
{
    public static function of(?Branch $branch): array
    {
        $company = app(Tenant::class)->company();
        $seller = ['name' => $company->legal_name ?: $company->name, ...$company->only('address', 'state_code', 'gstin', 'pan', 'phone', 'email', 'website'), 'branch' => null];
        if (! $branch) {
            return $seller;
        }

        // A branch in the company's own state works under the company's GSTIN. In another state it needs its own.
        return [...$seller, 'branch' => $branch->name, 'address' => $branch->address, 'state_code' => $branch->state_code, 'phone' => $branch->phone ?: $company->phone,
            'gstin' => $branch->gstin ?: ($branch->state_code === $company->state_code ? $company->gstin : null)];
    }
}
