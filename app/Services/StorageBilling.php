<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\StorageBill;
use App\Models\StoredGoods;
use App\Models\Task;
use App\Support\Seller;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Makes a draft invoice for each month of storage. Staff choose the tax rule and issue it. */
class StorageBilling
{
    /** For the current company, every morning. Safe to run any number of times. */
    public static function run(): int
    {
        $made = 0;
        foreach (StoredGoods::where('status', 'active')->where('next_bill_on', '<=', today())->pluck('id') as $id) {
            try {
                $made += self::bill($id, today());
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $made;
    }

    /** Every month that has started up to this day and is not billed yet. */
    public static function bill(int $id, Carbon $until): int
    {
        return DB::transaction(function () use ($id, $until) {
            $goods = StoredGoods::lockForUpdate()->findOrFail($id);
            $made = 0;
            while ($goods->status === 'active' && $goods->next_bill_on?->lte($until)) {
                $from = self::month($goods, $goods->months_billed);
                $next = self::month($goods, $goods->months_billed + 1);
                // A free month is passed over, so a charge that starts later never bills it.
                if ($goods->monthly_paise > 0) {
                    self::draft(StorageBill::create(['stored_goods_id' => $goods->id, 'period_from' => $from, 'period_to' => $next->copy()->subDay(), 'amount_paise' => $goods->monthly_paise]), $goods);
                    $made++;
                }
                $goods->update(['months_billed' => $goods->months_billed + 1, 'next_bill_on' => $next]);
            }

            return $made;
        });
    }

    /** Counted from the first bill, so storage that starts on the 31st returns to the 31st after February. */
    public static function month(StoredGoods $goods, int $n): Carbon
    {
        return $goods->first_bill_on->copy()->addMonthsNoOverflow($n);
    }

    public static function draft(StorageBill $bill, StoredGoods $goods): Invoice
    {
        $company = app(Tenant::class)->company();
        $lead = $goods->lead()->withTrashed()->first();
        $quotation = $goods->move->quotation;
        $branch = $quotation->branch_id ?? $goods->move->branch_id ?? $lead->branch_id;
        $invoice = Invoice::create([
            'lead_id' => $goods->lead_id, 'move_id' => $goods->move_id, 'issue_date' => today(), 'due_date' => today()->addDays((int) $company->setting('invoice_due_days')),
            'customer_name' => $quotation->customer_name ?? $lead->name, 'customer_phone' => $quotation->customer_phone ?? $lead->phone, 'customer_email' => $quotation->customer_email ?? $lead->email,
            'customer_address' => $quotation->customer_address ?? $lead->address('pickup'), 'customer_gstin' => $quotation?->customer_gstin,
            'place_of_supply' => $quotation->place_of_supply ?? $lead->pickup_state ?? Seller::of($branch ? Branch::find($branch) : null)['state_code'] ?? '07', 'branch_id' => $branch, 'terms' => $company->setting('invoice_terms'), 'created_by' => auth()->id(),
        ]);
        // No tax rule yet. An invoice without one cannot be issued, so a person has to choose.
        $invoice->setLines([['description' => 'Storage of household goods, '.$bill->period_from->format('d M Y').' to '.$bill->period_to->format('d M Y'), 'qty' => 1, 'unit' => 'month', 'rate_paise' => $bill->amount_paise,
            'tax_rule_id' => null, 'sac' => null, 'tax_mode' => 'forward', 'tax_rate' => 0, 'tax_note' => null]], 0);
        $bill->update(['invoice_id' => $invoice->id]);
        $lead->log('invoice', "Draft invoice made for storage from {$bill->period_from->format('d M Y')}");
        if ($who = $lead->owner_id ?? Moving::manager()?->id) {
            Task::create(['lead_id' => $lead->id, 'assignee_id' => $who, 'title' => 'Choose the tax rule and issue the storage invoice', 'type' => 'Payment', 'priority' => 'medium', 'due_at' => today()->setTime(11, 0)]);
        }

        return $invoice;
    }
}
