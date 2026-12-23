<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One enquiry that arrived by itself, and what Packo did with it. */
class CapturedLead extends Record
{
    public const VIA = ['website-form' => 'Website form', 'meta-leads' => 'Facebook and Instagram', 'google-ads' => 'Google Ads', 'india-mart' => 'IndiaMART', 'just-dial' => 'JustDial', 'google-sheets' => 'Google Sheets'];

    public const RESULTS = ['added' => 'New lead', 'joined' => 'Added to a lead', 'reopened' => 'Lead reopened', 'waiting' => 'Waiting', 'invalid' => 'Needs correction', 'failed' => 'Failed', 'spam' => 'Looks like spam', 'test' => 'Test'];

    // Encrypted, because it holds everything the customer sent.
    protected $casts = ['data' => 'encrypted:array'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
