<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Invoice;
use App\Support\India;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** Hands out document numbers without gaps or repeats. Always call inside a transaction. */
class Numbers
{
    public static function next(string $kind, ?\DateTimeInterface $date = null, ?Branch $branch = null): string
    {
        $period = India::financialYear($date ?? now());
        $own = in_array($kind, ['invoice', 'credit_note'], true) ? $branch?->{$kind.'_prefix'} : null;
        $prefix = $own ?: app(Tenant::class)->company()->setting($kind.'_prefix');
        // A branch series belongs to its prefix, so two branches that ever use the same prefix still never repeat a number.
        $series = $own ? ($kind === 'invoice' ? 'inv' : 'cn').":{$own}" : $kind;
        do {
            $number = sprintf('%s/%s/%04d', $prefix, $period, self::take($series, $period));
            // Only when a prefix was moved from a branch to the company or back.
        } while (in_array($kind, ['invoice', 'credit_note'], true) && Invoice::where('number', $number)->exists());

        return $number;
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
