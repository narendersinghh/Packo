<?php

namespace App\Http\Controllers;

use App\Models\Quotation;
use App\Services\Billing;
use App\Services\PayLinks;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The only pages a customer can open. The private link decides which quotation and company they see. */
class PublicQuotationController extends Controller
{
    private function find(string $token): Quotation
    {
        $quotation = Quotation::withoutGlobalScope('company')->where('token_hash', hash('sha256', $token))->with('company')->firstOrFail();
        app(Tenant::class)->set($quotation->company);
        abort_if($quotation->status === 'sent' && $quotation->isExpired(), 410);
        abort_if($quotation->status === 'accepted' && $quotation->decided_at->lt(now()->subDays(60)), 410);

        return $quotation;
    }

    public function show(Request $request, string $token): View
    {
        $quotation = $this->find($token);
        // Staff checking the link, and message apps that make a preview of it, do not count as the customer reading it.
        $preview = $request->isMethod('HEAD') || preg_match('/bot|crawl|spider|preview|externalhit|^whatsapp/i', (string) $request->userAgent());
        if (! $quotation->viewed_at && ! $request->user() && ! $preview) {
            $quotation->update(['viewed_at' => now()]);
            $quotation->lead?->log('quotation', "Customer opened quotation {$quotation->label()}");
        }

        [$due, $invoice] = PayLinks::connected() ? PayLinks::due($quotation) : [0, null];

        return view('public.quotation', ['doc' => $quotation->load('lines'), 'company' => $quotation->company, 'token' => $token, 'due' => $due, 'invoice' => $invoice]);
    }

    public function pdf(string $token): Response
    {
        return QuotationController::render($this->find($token));
    }

    /** Sends the customer to Razorpay for the advance or the invoice balance. Opening it twice gives the same payment page. */
    public function pay(string $token): RedirectResponse
    {
        $quotation = $this->find($token);
        [$due, $invoice] = PayLinks::due($quotation);
        if (! $due || ! $quotation->lead) {
            return redirect()->route('quote.public', $token);
        }
        try {
            return redirect()->away(PayLinks::create($quotation->lead, $due, $invoice, $quotation)->url);
        } catch (ValidationException) {
            // The reason is for staff. They see it next to the link on the lead.
            return redirect()->route('quote.public', $token)->withErrors(['pay' => 'The payment page did not open. Please try again in a few minutes, or call us.']);
        }
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|min:2|max:100', 'agree' => 'accepted'], ['agree.accepted' => 'Please tick the box to accept.', 'name.required' => 'Please type your name.']);
        Billing::accept($this->find($token), $data['name'], $request->ip());

        return redirect()->route('quote.public', $token);
    }

    public function reject(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate(['reason' => 'nullable|string|max:300']);
        $quotation = $this->find($token);
        DB::transaction(function () use ($quotation, $data, $request) {
            $quotation = Quotation::lockForUpdate()->findOrFail($quotation->id);
            abort_unless($quotation->status === 'sent', 409);
            $quotation->update(['status' => 'rejected', 'decided_at' => now(), 'decided_by' => 'Customer', 'decided_ip' => $request->ip()]);
            $quotation->lead?->log('quotation', "Customer declined quotation {$quotation->label()}".(! empty($data['reason']) ? ': '.$data['reason'] : ''));
        });

        return redirect()->route('quote.public', $token);
    }
}
