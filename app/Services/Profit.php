<?php

namespace App\Services;

use App\Models\Claim;
use App\Models\Invoice;
use App\Models\JobWorker;
use App\Models\MaterialEntry;
use App\Models\Move;
use App\Models\TripExpense;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Profit of a job, without GST: what was invoiced (after credit notes), plus the quotation while that is not invoiced yet,
 * minus trip expenses, vendors, the day rates of the company's own people, packing material, and damage claims that were agreed.
 */
class Profit
{
    /**
     * @param  Builder<Move>  $moves
     * @return array<int, array<string, int|string|float|null>> keyed by job id
     */
    public static function of(Builder $moves): array
    {
        $list = (clone $moves)->toBase()->get(['moves.id', 'moves.status', 'moves.quotation_id']);
        // Asked as a question inside the question, so a year of jobs does not send thousands of numbers back and forth.
        $ids = (clone $moves)->reorder()->select('moves.id');
        $moves = $list;
        $quotes = $moves->pluck('id', 'quotation_id')->forget('');
        $by = fn ($query, string $sum) => $query->toBase()->selectRaw("move_id, {$sum} as amount")->groupBy('move_id')->pluck('amount', 'move_id');

        // An invoice for something else, such as a month of storage, does not replace the price of the move.
        $invoiced = $billed = [];
        $rows = Invoice::where('status', 'issued')->where(fn ($q) => $q->whereIn('move_id', $ids)->orWhere(fn ($q) => $q->whereNull('move_id')->whereIn('quotation_id', (clone $ids)->select('moves.quotation_id')->whereNotNull('moves.quotation_id'))))
            ->toBase()->get(['move_id', 'quotation_id', 'type', 'taxable_paise']);
        foreach ($rows as $r) {
            $id = $r->move_id ?? $quotes[$r->quotation_id];
            $invoiced[$id] = ($invoiced[$id] ?? 0) + ($r->type === 'credit_note' ? -1 : 1) * (int) $r->taxable_paise;
            if ($r->type === 'invoice' && isset($quotes[$r->quotation_id])) {
                $billed[$quotes[$r->quotation_id]] = true;
            }
        }
        $quoted = DB::table('quotations')->whereIn('id', (clone $ids)->select('moves.quotation_id')->whereNotNull('moves.quotation_id'))->pluck('taxable_paise', 'id');
        $expenses = $by(TripExpense::whereIn('move_id', $ids)->where('kind', '!=', 'vendor')->where('status', 'approved'), 'sum(amount_paise)');
        $waiting = $by(TripExpense::whereIn('move_id', $ids)->where('status', 'pending'), 'sum(amount_paise)');
        $labour = $by(JobWorker::whereIn('move_id', $ids), 'sum(round(days * day_rate_paise))');
        $material = $by(MaterialEntry::whereIn('move_id', $ids)->whereNull('voided_at'), '-sum(value_paise)');

        $claims = $by(Claim::whereIn('move_id', $ids)->whereIn('status', ['approved', 'settled']), 'sum(settled_paise)');

        // A vendor who got more than was agreed for the job has cost the job that much more.
        $vendor = [];
        $pair = fn ($query, string $sum) => $query->whereIn('move_id', $ids)->toBase()->selectRaw("move_id, vendor_id, {$sum}")->groupBy('move_id', 'vendor_id')->get();
        $paid = [];
        foreach ([VendorAccounts::payments(), VendorAccounts::paidOnTrips()] as $query) {
            foreach ($pair($query, 'sum(amount_paise) as amount') as $r) {
                $paid[$r->move_id][$r->vendor_id] = ($paid[$r->move_id][$r->vendor_id] ?? 0) + (int) $r->amount;
            }
        }
        foreach ($pair(VendorAccounts::charges(), 'sum(amount_paise) as amount, sum(tax_paise) as tax') as $r) {
            $over = max(0, ($paid[$r->move_id][$r->vendor_id] ?? 0) - (int) $r->amount);
            $vendor[$r->move_id] = ($vendor[$r->move_id] ?? 0) + (int) $r->amount - (int) $r->tax + $over;
            unset($paid[$r->move_id][$r->vendor_id]);
        }
        foreach ($paid as $id => $rest) {
            $vendor[$id] = ($vendor[$id] ?? 0) + array_sum($rest);
        }

        $out = [];
        foreach ($moves as $m) {
            $open = $m->quotation_id && $m->status !== 'cancelled' && ! isset($billed[$m->id]);
            $basis = isset($invoiced[$m->id]) ? ($open ? 'both' : 'invoiced') : ($open ? 'quoted' : 'none');
            $income = ($invoiced[$m->id] ?? 0) + ($open ? (int) ($quoted[$m->quotation_id] ?? 0) : 0);
            $costs = ['expenses' => (int) ($expenses[$m->id] ?? 0), 'vendor' => $vendor[$m->id] ?? 0, 'labour' => (int) ($labour[$m->id] ?? 0), 'material' => (int) ($material[$m->id] ?? 0), 'claims' => (int) ($claims[$m->id] ?? 0)];
            $cost = array_sum($costs);
            $out[$m->id] = ['basis' => $basis, 'income' => $income, ...$costs, 'cost' => $cost, 'profit' => $income - $cost, 'margin' => self::margin($income, $income - $cost), 'waiting' => (int) ($waiting[$m->id] ?? 0)];
        }

        return $out;
    }

    public static function margin(int $income, int $profit): ?float
    {
        return $income > 0 ? round($profit * 100 / $income, 1) : null;
    }
}
