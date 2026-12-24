<?php

namespace App\Services;

use App\Jobs\CheckPayLinks;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Move;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Quotation;
use App\Models\Task;
use App\Models\TaxRule;
use App\Support\India;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Billing
{
    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /** Copy the chosen tax rule onto each line, so later rule changes never alter an old document. */
    public static function withTax(array $lines, string $date, ?Collection $charged = null): array
    {
        $rules = $charged ?? TaxRule::validOn($date)->get()->keyBy('id');
        $message = $charged ? 'Use only the tax rules that are on the original invoice.' : 'Choose a tax rule that applies on the document date for every line.';

        return array_map(function ($line) use ($rules, $message) {
            $rule = $rules->get($line['tax_rule_id'] ?? 0) ?? self::fail('lines', $message);

            return [
                'description' => $line['description'], 'qty' => $line['qty'], 'unit' => $line['unit'] ?? null, 'rate_paise' => (int) $line['rate_paise'],
                'tax_rule_id' => $rule->id, 'sac' => $rule->sac, 'tax_mode' => $rule->mode, 'tax_rate' => $rule->rate, 'tax_note' => $rule->note,
            ];
        }, array_values($lines));
    }

    /** The tax as it was charged on an issued invoice. A credit note must reverse exactly that, even when the rule has changed since. */
    public static function chargedRules(Invoice $invoice): Collection
    {
        $lines = $invoice->lines()->whereNotNull('tax_rule_id')->get()->unique('tax_rule_id');
        $names = TaxRule::whereIn('id', $lines->pluck('tax_rule_id'))->pluck('name', 'id');

        return $lines->map(fn ($l) => (object) ['id' => $l->tax_rule_id, 'name' => $names[$l->tax_rule_id] ?? $l->tax_note, 'sac' => $l->sac, 'rate' => $l->tax_rate, 'mode' => $l->tax_mode, 'note' => $l->tax_note, 'confirmed' => true])->keyBy('id');
    }

    public static function accept(Quotation $quotation, string $name, ?string $ip): Move
    {
        $name = mb_substr($name, 0, 120);

        return DB::transaction(function () use ($quotation, $name, $ip) {
            $lead = Lead::lockForUpdate()->findOrFail($quotation->lead_id);
            $quotation = Quotation::lockForUpdate()->findOrFail($quotation->id);
            if (! in_array($quotation->status, ['draft', 'sent'], true) || $quotation->isExpired()) {
                self::fail('status', 'This quotation can no longer be accepted.');
            }
            $quotation->update(['status' => 'accepted', 'decided_at' => now(), 'decided_by' => $name, 'decided_ip' => $ip]);
            Quotation::where('lead_id', $lead->id)->whereKeyNot($quotation->id)->whereIn('status', ['draft', 'sent'])
                ->update(['status' => 'superseded', 'token_hash' => null]);
            $lead->update(['value_paise' => $quotation->total_paise]);
            $lead->log('quotation', "Quotation {$quotation->label()} accepted by {$name}");
            Leads::reach($lead, 'booked');

            $move = Move::create([
                'lead_id' => $lead->id, 'quotation_id' => $quotation->id, 'number' => Numbers::next('job'),
                'loading_date' => $quotation->move_date ?? $lead->move_date,
            ]);
            $lead->log('job', "Job {$move->number} created");
            if ($lead->owner_id) {
                Task::create([
                    'lead_id' => $lead->id, 'assignee_id' => $lead->owner_id, 'title' => 'Quotation accepted: confirm date and advance',
                    'type' => 'Call', 'priority' => 'high', 'due_at' => now()->addHour(),
                ]);
            }
            Automations::fire('quotation_accepted', $lead, ['key' => "quotation:{$quotation->id}"]);

            return $move;
        });
    }

    public static function issue(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            // The lead first, as everywhere that money moves, so that nobody uses the same advance or credits the same invoice at this moment.
            Lead::lockForUpdate()->findOrFail($invoice->lead_id);
            $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status !== 'draft') {
                self::fail('status', 'This document is already issued.');
            }
            $branch = $invoice->branch_id ? Branch::findOrFail($invoice->branch_id) : null;
            $seller = $invoice->issuer();
            if (! $seller['state_code'] || ! $seller['address']) {
                self::fail('status', 'Add your company address and state in Settings first.');
            }
            if ($invoice->total_paise <= 0) {
                self::fail('status', 'The total must be more than zero.');
            }
            // A credit note repeats the tax of an invoice that was checked when it was issued.
            if ($invoice->type === 'invoice') {
                $rules = $invoice->lines()->pluck('tax_rule_id')->unique();
                if ($rules->contains(null) || TaxRule::whereIn('id', $rules)->where('confirmed', false)->exists()) {
                    self::fail('status', 'A tax rule on this document is not confirmed yet. An admin can confirm it in Settings, Tax rules, after checking with your accountant.');
                }
                if (TaxRule::validOn(today()->toDateString())->whereIn('id', $rules)->count() < $rules->count()) {
                    self::fail('status', 'A tax rule on this invoice does not apply today. Choose a current one and save the draft first.');
                }
            }
            if (! $seller['gstin'] && $invoice->cgst_paise + $invoice->sgst_paise + $invoice->igst_paise > 0) {
                self::fail('status', $branch ? "GST cannot be charged from {$branch->name} without its own GSTIN. Add it in Settings, Branches." : 'GST cannot be charged without a company GSTIN. Add it in Settings.');
            }
            // The company or the branch may have moved to another state since the draft was saved.
            if ($invoice->type === 'invoice' && ($seller['state_code'] === $invoice->place_of_supply ? $invoice->igst_paise : $invoice->cgst_paise + $invoice->sgst_paise) > 0) {
                self::fail('status', 'The state of this '.($branch ? 'branch' : 'company').' has changed since this draft was saved. Save the draft again, check the tax, then issue it.');
            }

            if ($invoice->type === 'credit_note') {
                $original = Invoice::lockForUpdate()->findOrFail($invoice->original_invoice_id);
                if ($invoice->total_paise > $original->total_paise - $original->creditedPaise()) {
                    self::fail('status', 'A credit note cannot be more than what is left on the invoice.');
                }
            }
            // A draft that waited keeps the same number of days to pay.
            if ($invoice->due_date?->lt(today())) {
                $invoice->due_date = today()->addDays(max(0, (int) $invoice->issue_date->diffInDays($invoice->due_date)));
            }
            // The number and date are fixed together, so numbers stay in date order.
            $invoice->update(['status' => 'issued', 'issued_at' => now(), 'issue_date' => today(), 'balance_paise' => $invoice->type === 'invoice' ? $invoice->total_paise : 0,
                'number' => Numbers::next($invoice->type, today(), $branch), 'seller' => $seller]); // A copy, so a later change of address or GSTIN never alters this document.
            $label = $invoice->type === 'invoice' ? 'Invoice' : 'Credit note';
            $invoice->lead->log('invoice', "{$label} {$invoice->number} issued for ".India::money($invoice->total_paise));

            if ($invoice->type === 'invoice') {
                self::useAdvances($invoice);
            } else {
                self::releaseExcess($original);
            }
            CheckPayLinks::dispatch($invoice->lead_id);
        });
    }

    /** Money received and not yet matched to an invoice or refunded. */
    public static function unallocated(int $leadId): int
    {
        $paid = (int) Payment::where('lead_id', $leadId)->whereNull('voided_at')->where('kind', 'receipt')->sum('amount_paise');
        $refunded = (int) Payment::where('lead_id', $leadId)->whereNull('voided_at')->where('kind', 'refund')->sum('amount_paise');
        $used = (int) PaymentAllocation::whereHas('payment', fn ($q) => $q->where('lead_id', $leadId)->whereNull('voided_at'))->sum('amount_paise');

        return $paid - $refunded - $used;
    }

    /** For money that came in as an advance after the invoice was issued. Returns how much was used. */
    public static function useAdvance(Invoice $invoice): int
    {
        return DB::transaction(function () use ($invoice) {
            Lead::lockForUpdate()->findOrFail($invoice->lead_id);
            $invoice = Invoice::where(['type' => 'invoice', 'status' => 'issued'])->lockForUpdate()->findOrFail($invoice->id);
            $before = $invoice->balance_paise;
            self::useAdvances($invoice);
            $used = $before - $invoice->balance_paise;
            if ($used <= 0) {
                self::fail('status', 'There is no advance left to use on this invoice.');
            }
            $invoice->lead->log('payment', India::money($used)." of the advance used on {$invoice->number}");
            CheckPayLinks::dispatch($invoice->lead_id);

            return $used;
        });
    }

    private static function useAdvances(Invoice $invoice): void
    {
        $free = self::unallocated($invoice->lead_id);
        $payments = Payment::where('lead_id', $invoice->lead_id)->whereNull('voided_at')->where('kind', 'receipt')
            ->withSum('allocations', 'amount_paise')->orderBy('received_on')->orderBy('id')->get();
        $need = $invoice->balance_paise;
        foreach ($payments as $payment) {
            $amount = min($need, $free, $payment->amount_paise - (int) $payment->allocations_sum_amount_paise);
            if ($amount > 0) {
                PaymentAllocation::create(['payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'amount_paise' => $amount]);
                $need -= $amount;
                $free -= $amount;
            }
        }
        $invoice->refreshBalance();
    }

    /** After a credit note, money that no longer belongs to the invoice becomes available again. */
    private static function releaseExcess(Invoice $invoice): void
    {
        $invoice->refreshBalance();
        $over = -$invoice->balance_paise;
        foreach ($invoice->allocations()->latest('id')->get() as $allocation) {
            if ($over <= 0) {
                break;
            }
            $take = min($over, $allocation->amount_paise);
            $take === $allocation->amount_paise ? $allocation->delete() : $allocation->update(['amount_paise' => $allocation->amount_paise - $take]);
            $over -= $take;
        }
        $invoice->refreshBalance();
    }

    /** With keep_rest, money above the invoice balance stays as an advance. Online payments need it: that money has already arrived. */
    public static function receive(Lead $lead, array $data): Payment
    {
        return DB::transaction(function () use ($lead, $data) {
            $lead = Lead::lockForUpdate()->findOrFail($lead->id);
            $invoice = null;
            if (! empty($data['invoice_id'])) {
                $invoice = Invoice::where(['lead_id' => $lead->id, 'type' => 'invoice', 'status' => 'issued'])->lockForUpdate()->findOrFail($data['invoice_id']);
                if ($data['amount_paise'] > $invoice->balance_paise && empty($data['keep_rest'])) {
                    self::fail('amount_paise', 'This is more than the balance of '.India::money($invoice->balance_paise).'.');
                }
            }
            if ($data['kind'] === 'refund' && $data['amount_paise'] > self::unallocated($lead->id)) {
                self::fail('amount_paise', 'Only money that is not used on an invoice can be refunded. Issue a credit note first.');
            }
            $payment = Payment::create([
                ...collect($data)->only(['kind', 'amount_paise', 'mode', 'reference', 'received_on', 'notes'])->all(),
                'lead_id' => $lead->id, 'move_id' => $invoice?->move_id ?? $lead->moves()->latest('id')->value('id'),
                'number' => Numbers::next('receipt', new \DateTimeImmutable($data['received_on'])), 'recorded_by' => auth()->id(),
            ]);
            if ($invoice && ($use = min($payment->amount_paise, (int) $invoice->balance_paise)) > 0) {
                PaymentAllocation::create(['payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'amount_paise' => $use]);
                $invoice->refreshBalance();
            }
            $lead->log('payment', ($payment->kind === 'refund' ? 'Refunded ' : 'Received ').India::money($payment->amount_paise)." ({$payment->number})");
            if ($payment->kind === 'receipt') {
                Automations::fire('payment_received', $lead, ['key' => "payment:{$payment->id}"]);
            }
            CheckPayLinks::dispatch($lead->id);

            return $payment;
        });
    }

    public static function void(Payment $payment, string $reason): void
    {
        DB::transaction(function () use ($payment, $reason) {
            Lead::withTrashed()->lockForUpdate()->findOrFail($payment->lead_id);
            $payment = Payment::lockForUpdate()->findOrFail($payment->id);
            if ($payment->voided_at) {
                self::fail('reason', 'This entry is already cancelled.');
            }
            if ($payment->kind === 'receipt') {
                $unused = $payment->amount_paise - (int) $payment->allocations()->sum('amount_paise');
                if ($unused > self::unallocated($payment->lead_id)) {
                    self::fail('reason', 'Part of this money was refunded. Cancel the refund first.');
                }
            }
            $invoices = $payment->allocations()->pluck('invoice_id');
            $payment->allocations()->delete();
            $payment->update(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason]);
            Invoice::whereIn('id', $invoices)->get()->each->refreshBalance();
            $payment->lead?->log('payment', ($payment->kind === 'refund' ? 'Refund' : 'Receipt')." {$payment->number} cancelled: {$reason}");
            AuditLog::record('payment cancelled', $payment, null, "{$payment->number}: {$reason}");
        });
    }
}
