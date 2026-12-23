<?php

namespace App\Services;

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
        // One statement, so the row is locked for writing at once. Adding the row first and locking it after makes people wait for each other forever.
        DB::statement('INSERT INTO number_sequences (company_id, kind, period, last) VALUES (?, ?, ?, 1) ON DUPLICATE KEY UPDATE last = last + 1', [$company, $kind, $period]);

        return (int) DB::table('number_sequences')->where(['company_id' => $company, 'kind' => $kind, 'period' => $period])->value('last');
    }
}
