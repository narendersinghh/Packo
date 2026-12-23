<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;

class Company extends Model
{
    use Audited;

    public const DEFAULTS = [
        'auto_assign' => true,
        'invoice_prefix' => 'INV', 'credit_note_prefix' => 'CN', 'quotation_prefix' => 'QT',
        'receipt_prefix' => 'REC', 'lr_prefix' => 'LR', 'job_prefix' => 'JOB', 'claim_prefix' => 'CLM',
        'quotation_valid_days' => 15, 'invoice_due_days' => 7,
        'quotation_terms' => '', 'invoice_terms' => '', 'lr_terms' => '',
        'task_types' => ['Follow up', 'Call', 'Survey', 'Payment', 'Other'],
        // Amounts in rupees. All zero until the company enters its own prices.
        'rates' => [
            'base_charge' => 0, 'included_km' => 0, 'per_km' => 0, 'transport_per_cft' => 0, 'packing_per_cft' => 0,
            'loading_per_cft' => 0, 'unloading_per_cft' => 0, 'floor_per_cft' => 0, 'car' => 0, 'bike' => 0, 'insurance_percent' => 0,
        ],
    ];

    protected $guarded = [];

    protected $casts = ['settings' => 'array', 'bank_details' => 'encrypted:array'];

    public function setting(string $key): mixed
    {
        return data_get($this->settings, $key) ?? data_get(self::DEFAULTS, $key);
    }

    public function allSettings(): array
    {
        return array_replace_recursive(self::DEFAULTS, array_filter($this->settings ?? [], fn ($v) => $v !== null));
    }
}
