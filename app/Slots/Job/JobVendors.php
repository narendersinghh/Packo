<?php

namespace App\Slots\Job;

use App\Models\Move;
use App\Models\Vendor;
use App\Models\VendorCharge;
use App\Services\VendorAccounts;

class JobVendors
{
    public static function data(Move $move): ?array
    {
        return auth()->user()->seesAll() ? [
            'vendors' => VendorAccounts::onJob($move),
            'charges' => VendorCharge::where('move_id', $move->id)->whereNull('voided_at')->with('vendor:id,name')->orderBy('id')->get()->map(fn ($c) => $c->only('id', 'vendor_id', 'description', 'amount_paise', 'tax_paise', 'bill_number', 'job_vehicle_id') + ['name' => $c->vendor->name]),
            'list' => Vendor::where('active', true)->orderBy('name')->get(['id', 'name', 'kind']),
        ] : null;
    }
}
