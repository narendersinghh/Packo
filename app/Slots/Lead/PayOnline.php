<?php

namespace App\Slots\Lead;

use App\Connections\Razorpay;
use App\Models\Connection;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\PayLink;
use App\Services\PayLinks;
use App\Services\WhatsApp;

class PayOnline
{
    public static function data(Lead $lead): ?array
    {
        $c = Connection::for('razorpay');
        $links = PayLink::where('lead_id', $lead->id)->with(['invoice:id,number', 'payments.refunds', 'payments.payment:id,number'])->latest('id')->limit(20)->get();
        if (! $c && $links->isEmpty()) {
            return null;
        }
        $quotation = $lead->quotations()->where('status', 'accepted')->latest('id')->first();
        [$due, $invoice] = $quotation ? PayLinks::due($quotation) : [0, null];

        return [
            'connected' => (bool) $c, 'test' => $c && Razorpay::test($c), 'whatsapp' => WhatsApp::connected(),
            'invoices' => Invoice::where(['lead_id' => $lead->id, 'type' => 'invoice', 'status' => 'issued'])->where('balance_paise', '>', 0)->orderBy('id')->get(['id', 'number', 'balance_paise']),
            'advance' => $quotation && ! $invoice && $due > 0 ? ['quotation_id' => $quotation->id, 'amount' => $due] : null,
            'links' => $links->map(fn ($l) => [...$l->only('id', 'amount_paise', 'status', 'test', 'note', 'created_at', 'expires_at'), 'url' => $l->status === 'open' ? $l->url : null, 'for' => $l->invoice?->number,
                'payments' => $l->payments->map(fn ($p) => [...$p->only('id', 'provider_id', 'amount_paise', 'method', 'status', 'error', 'paid_at', 'payment_id'), 'receipt' => $p->payment?->number, 'refunds' => $p->refunds->map->only('id', 'amount_paise', 'status', 'payment_id', 'created_at')])]),
        ];
    }
}
