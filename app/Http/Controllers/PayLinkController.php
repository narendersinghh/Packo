<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Lead;
use App\Models\OnlineRefund;
use App\Models\PayLink;
use App\Models\Quotation;
use App\Services\PayLinks;
use App\Services\WhatsApp;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PayLinkController extends Controller
{
    public function store(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $data = $request->validate(['amount_paise' => 'required|integer|min:100|max:99999999999', 'invoice_id' => ['nullable', $this->own('invoices')], 'quotation_id' => ['nullable', $this->own('quotations')]]);
        $quotation = ! empty($data['quotation_id']) ? Quotation::where(['lead_id' => $lead->id, 'status' => 'accepted'])->findOrFail($data['quotation_id']) : null;
        PayLinks::create($lead, $data['amount_paise'], ! empty($data['invoice_id']) ? Invoice::find($data['invoice_id']) : null, $quotation);

        return back()->with('success', 'The payment link is ready. Copy it or send it by WhatsApp.');
    }

    public function send(PayLink $link): RedirectResponse
    {
        $lead = $this->allow($link->lead);
        abort_unless($link->status === 'open', 409, 'This link is closed.');
        if (! WhatsApp::template($lead, 'payment_link', PayLinks::message($link), 'person')) {
            return back()->with('error', 'WhatsApp could not send it. Check that WhatsApp is connected, that the template payment_link is approved, and that the customer did not opt out. You can still copy the link.');
        }
        $lead->log('payment', 'Payment link sent by WhatsApp');

        return back()->with('success', 'Sent by WhatsApp.');
    }

    public function cancel(PayLink $link): RedirectResponse
    {
        $this->allow($link->lead);

        return PayLinks::cancel($link, 'cancelled by '.auth()->user()->name) ? back()->with('success', 'The link is cancelled.') : back()->with('error', 'The link was already paid or closed.');
    }

    /** Ask Razorpay now, for a customer who says that they have paid. */
    public function check(PayLink $link): RedirectResponse
    {
        $this->allow($link->lead);
        try {
            PayLinks::sync($link);
        } catch (HttpClientException) {
            return back()->with('error', 'Razorpay did not answer. Try again in a minute.');
        }

        return back()->with('success', $link->refresh()->status === 'paid' ? 'It is paid.' : 'Not paid yet.');
    }

    public function refund(OnlineRefund $refund): RedirectResponse
    {
        $this->allow(Lead::find($refund->lead_id));

        return PayLinks::enterRefund($refund) ? back()->with('success', 'The refund is in the books.') : back()->with('error', 'This money is still used on an invoice. Issue a credit note first, then try again.');
    }
}
