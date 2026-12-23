<?php

namespace App\Services;

use App\Models\NumberSequence;
use App\Support\India;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** Hands out document numbers without gaps or repeats. Always call inside a transaction. */
class Numbers
{
    public static function next(string $kind, ?\DateTimeInterface $date = null): string
    {
        $period = India::financialYear($date ?? now());
        $prefix = app(Tenant::class)->company()->setting($kind.'_prefix');

        return sprintf('%s/%s/%04d', $prefix, $period, self::take($kind, $period));
    }

    public static function nextLead(): int
    {
        return 1000 + self::take('lead', 'all');
    }

    private static function take(string $kind, string $period): int
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Document numbers must be taken inside a transaction.');
        }
        $company = app(Tenant::class)->company()->id;
        DB::table('number_sequences')->insertOrIgnore(['company_id' => $company, 'kind' => $kind, 'period' => $period, 'last' => 0]);
        $row = NumberSequence::where(['kind' => $kind, 'period' => $period])->lockForUpdate()->first();
        $row->update(['last' => $row->last + 1]);

        return $row->last;
    }
}
