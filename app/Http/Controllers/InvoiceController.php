<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Payment;
use App\Services\Billing;
use App\Services\Pdf;
use App\Support\Seller;
use App\Support\India;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class InvoiceController extends Controller
{
    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => 'nullable|string|max:100', 'status' => ['nullable', Rule::in(['draft', 'unpaid', 'partial', 'paid', 'overdue', 'credit_note'])], 'branch' => 'nullable|integer']);
        $issued = fn () => $this->visible(Invoice::where(['type' => 'invoice', 'status' => 'issued']))->when($f['branch'] ?? null, fn ($q, $v) => $q->where('branch_id', $v));
        // What came in as money: a credit note lowers the balance too, but does not make an invoice paid.
        $received = "total_paise - balance_paise - (select coalesce(sum(n.total_paise), 0) from invoices n where n.original_invoice_id = invoices.id and n.status = 'issued')";
        $page = $this->visible(Invoice::query())->with('creditNotes:id,original_invoice_id,status,total_paise')->when($f['branch'] ?? null, fn ($q, $v) => $q->where('branch_id', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('customer_name', 'like', $this->like($v))->orWhere('number', 'like', $this->like($v))))
            ->when($f['status'] ?? null, fn ($q, $v) => match ($v) {
                'draft' => $q->where('status', 'draft'), 'credit_note' => $q->where('type', 'credit_note'),
                'paid' => $q->where(['type' => 'invoice', 'status' => 'issued'])->where('balance_paise', '<=', 0)->whereRaw("{$received} > 0"),
                'unpaid' => $q->where(['type' => 'invoice', 'status' => 'issued'])->where('balance_paise', '>', 0)->whereRaw("{$received} <= 0"),
                'partial' => $q->where(['type' => 'invoice', 'status' => 'issued'])->where('balance_paise', '>', 0)->whereRaw("{$received} > 0"),
                'overdue' => $q->where(['type' => 'invoice', 'status' => 'issued'])->where('balance_paise', '>', 0)->where('due_date', '<', today()),
            })->latest('id')->paginate(25);

        return Inertia::render('Invoices/Index', [
            'filters' => (object) $f,
            'invoices' => $this->page($page, fn ($i) => $i->only('id', 'lead_id', 'type', 'number', 'customer_name', 'issue_date', 'due_date', 'total_paise', 'balance_paise') + ['pay_status' => $i->paymentStatus()]),
            'summary' => [
                'month' => (int) $issued()->where('issue_date', '>=', today()->startOfMonth())->sum('total_paise'),
                'due' => (int) $issued()->where('balance_paise', '>', 0)->sum('balance_paise'),
                'overdue' => (int) $issued()->where('balance_paise', '>', 0)->where('due_date', '<', today())->sum('balance_paise'),
            ],
        ]);
    }

    /** Start a draft from the accepted quotation, or an empty one. */
    public function store(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $company = app(Tenant::class)->company();
        [$invoice, $made] = DB::transaction(function () use ($lead, $company) {
            // One at a time, so that pressing the button twice makes one invoice.
            Lead::lockForUpdate()->findOrFail($lead->id);
            [$quotation, $open] = $this->toBill($lead);
            if (! $quotation && $open) {
                return [$open, false];
            }
            $branch = $quotation ? $quotation->branch_id : $lead->branch_id;
            $moves = fn () => $lead->moves()->where('status', '!=', 'cancelled')->latest('id');
            $invoice = Invoice::create([
                'lead_id' => $lead->id, 'move_id' => ($quotation ? $moves()->where('quotation_id', $quotation->id)->value('id') : null) ?? $moves()->value('id'), 'quotation_id' => $quotation?->id,
                'issue_date' => today(), 'due_date' => today()->addDays((int) $company->setting('invoice_due_days')), 'customer_name' => $quotation->customer_name ?? $lead->name,
                'customer_phone' => $quotation->customer_phone ?? $lead->phone, 'customer_email' => $quotation->customer_email ?? $lead->email, 'customer_address' => $quotation->customer_address ?? $lead->address('pickup'),
                'customer_gstin' => $quotation?->customer_gstin, 'place_of_supply' => $quotation->place_of_supply ?? $lead->pickup_state ?? Seller::of($branch ? Branch::find($branch) : null)['state_code'] ?? '07', 'branch_id' => $branch,
                'terms' => $company->setting('invoice_terms'), 'created_by' => auth()->id(),
            ]);
            if ($quotation) {
                $invoice->setLines($quotation->lines->map->only('description', 'qty', 'unit', 'rate_paise', 'tax_rule_id', 'sac', 'tax_mode', 'tax_rate', 'tax_note')->all(), $quotation->discount_paise);
            }

            return [$invoice, true];
        });

        return $made ? redirect("/invoices/{$invoice->id}") : redirect("/invoices/{$invoice->id}")->with('error', 'This quotation already has an invoice.');
    }

    /** The newest accepted quotation without a working invoice, and otherwise the invoice that is already there. */
    private function toBill(Lead $lead): array
    {
        $open = null;
        foreach ($lead->quotations()->where('status', 'accepted')->with('lines')->latest('id')->get() as $i => $quotation) {
            // An older quotation whose job was cancelled has been replaced by the newer one.
            if ($i && $lead->moves()->where(['quotation_id' => $quotation->id, 'status' => 'cancelled'])->exists()) {
                continue;
            }
            $billed = Invoice::where(['quotation_id' => $quotation->id, 'type' => 'invoice'])->latest('id')->get()->first(fn ($i) => $i->status === 'draft' || $i->total_paise > $i->creditedPaise());
            if (! $billed) {
                return [$quotation, $open];
            }
            $open ??= $billed;
        }

        return [null, $open];
    }

    /** Lock a draft and look at its status again, because someone else may have just issued it. */
    private function draft(Invoice $invoice, string $message): Invoice
    {
        $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id);
        abort_unless($invoice->status === 'draft', 409, $message);

        return $invoice;
    }

    public function show(Invoice $invoice): Response
    {
        $lead = $this->allow($invoice->lead);

        return Inertia::render('Invoices/Show', [
            'invoice' => [...$invoice->load(['lines', 'original:id,number', 'creditNotes:id,original_invoice_id,number,status,total_paise', 'allocations.payment'])->toArray(), 'pay_status' => $invoice->paymentStatus()],
            'lead' => $lead->only('id', 'number', 'name', 'phone'), 'unallocated' => Billing::unallocated($lead->id),
            'taxRules' => $invoice->type === 'credit_note' ? Billing::chargedRules($invoice->original)->values() : QuotationController::taxRules(),
        ]);
    }

    public function update(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->allow($invoice->lead);
        $locked = 'An issued document cannot be changed. Use a credit note.';
        abort_unless($invoice->status === 'draft', 409, $locked);
        $data = $request->validate([...QuotationController::documentRules(), 'due_date' => 'nullable|date|after_or_equal:issue_date|'.self::DAY, 'reason' => 'nullable|string|max:200', 'branch_id' => ['nullable', $this->own('branches')]], QuotationController::MESSAGES);
        DB::transaction(function () use ($invoice, $data, $locked) {
            $invoice = $this->draft($invoice, $locked);
            // The date of issue is the day it is issued, so the tax rules of today count.
            $lines = Billing::withTax($data['lines'], today()->toDateString(), $invoice->type === 'credit_note' ? Billing::chargedRules($invoice->original) : null);
            $discount = $data['discount_paise'];
            unset($data['lines'], $data['discount_paise']);
            if ($invoice->type === 'credit_note') {
                // Tax on a credit note must reverse the original invoice, so these stay as they were.
                unset($data['place_of_supply'], $data['customer_gstin'], $data['customer_name'], $data['branch_id']);
            }
            $invoice->update($data);
            $invoice->setLines($lines, $discount);
        });

        return back()->with('success', 'Draft saved.');
    }

    public function destroy(Invoice $invoice): RedirectResponse
    {
        $lead = $this->allow($invoice->lead);
        DB::transaction(function () use ($invoice) {
            $invoice = $this->draft($invoice, 'An issued document cannot be deleted. Use a credit note.');
            $invoice->lines()->delete();
            $invoice->delete();
        });

        return redirect("/leads/{$lead->id}?tab=billing")->with('success', 'Draft deleted.');
    }

    public function issue(Invoice $invoice): RedirectResponse
    {
        $this->allow($invoice->lead);
        abort_if($invoice->type === 'credit_note' && ! auth()->user()->seesAll(), 403);
        Billing::issue($invoice);

        return back()->with('success', 'Issued.');
    }

    public function useAdvance(Invoice $invoice): RedirectResponse
    {
        $this->allow($invoice->lead);

        return back()->with('success', India::money(Billing::useAdvance($invoice)).' of the advance is now used on this invoice.');
    }

    public function credit(Invoice $invoice): RedirectResponse
    {
        abort_unless($invoice->type === 'invoice' && $invoice->status === 'issued', 409);
        $note = DB::transaction(function () use ($invoice) {
            Invoice::lockForUpdate()->findOrFail($invoice->id);
            // Pressed twice: carry on with the draft that is already there.
            if ($open = $invoice->creditNotes()->where('status', 'draft')->latest('id')->first()) {
                return $open;
            }
            $note = $invoice->replicate(['number', 'issued_at', 'due_date', 'balance_paise']);
            $note->fill(['type' => 'credit_note', 'status' => 'draft', 'original_invoice_id' => $invoice->id, 'issue_date' => today(), 'terms' => null, 'balance_paise' => 0, 'created_by' => auth()->id()])->save();
            foreach ($invoice->lines as $line) {
                $line->replicate()->fill(['document_id' => $note->id])->save();
            }

            return $note;
        });

        return redirect("/invoices/{$note->id}")->with('success', 'Credit note draft made. Lower the amounts if it is a part credit, then issue it.');
    }

    public function pdf(Invoice $invoice): HttpResponse
    {
        $this->allow($invoice->lead);
        $name = $invoice->type === 'credit_note' ? 'Credit note' : 'Invoice';

        return Pdf::response('pdf.invoice', ['doc' => $invoice->load(['lines', 'original', 'move']), 'title' => trim("{$name} {$invoice->number}"), 'watermark' => $invoice->status === 'draft' ? 'DRAFT' : null]);
    }

    public function payments(Request $request): Response
    {
        $f = $request->validate(['mode' => ['nullable', Rule::in(Payment::MODES)], 'from' => 'nullable|date', 'to' => 'nullable|date']);
        $query = fn () => $this->visible(Payment::query())->when($f['mode'] ?? null, fn ($q, $v) => $q->where('mode', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('received_on', '>=', $v))->when($f['to'] ?? null, fn ($q, $v) => $q->where('received_on', '<=', $v));

        return Inertia::render('Payments', [
            'filters' => (object) $f,
            'payments' => $this->page($query()->with(['lead:id,name', 'recorder:id,name'])->latest('received_on')->latest('id')->paginate(30), fn ($p) => $p->toArray()),
            'totals' => $query()->whereNull('voided_at')->toBase()->select('mode', 'kind', DB::raw('sum(amount_paise) as amount'))->groupBy('mode', 'kind')->get()->map(fn ($r) => ['mode' => $r->mode, 'kind' => $r->kind, 'amount' => (int) $r->amount]),
        ]);
    }

    public function pay(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $data = $request->validate(['kind' => ['required', Rule::in(['receipt', 'refund'])], 'amount_paise' => 'required|integer|min:100|max:99999999999', 'mode' => ['required', Rule::in(Payment::MODES)],
            'reference' => 'nullable|string|max:80', 'received_on' => 'required|date|before_or_equal:today|'.self::DAY, 'notes' => 'nullable|string|max:300', 'invoice_id' => ['nullable', 'prohibited_if:kind,refund', $this->own('invoices')]]);
        abort_if($data['kind'] === 'refund' && ! $request->user()->seesAll(), 403, 'Only a manager can record a refund.');
        $payment = Billing::receive($lead, $data);

        return back()->with('success', "{$payment->number} saved.");
    }

    public function void(Request $request, Payment $payment): RedirectResponse
    {
        Billing::void($payment, $request->validate(['reason' => 'required|string|max:200'])['reason']);

        return back()->with('success', 'Entry cancelled.');
    }

    public function receiptPdf(Payment $payment): HttpResponse
    {
        $this->allow($payment->lead);

        return Pdf::response('pdf.receipt', ['payment' => $payment->load('allocations.invoice'), 'title' => ($payment->kind === 'refund' ? 'Refund ' : 'Receipt ').$payment->number, 'watermark' => $payment->voided_at ? 'CANCELLED' : null]);
    }
}
