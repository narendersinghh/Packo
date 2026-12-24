<?php

namespace App\Services;

use App\Connections\Razorpay;
use App\Models\Connection;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Move;
use App\Models\OnlinePayment;
use App\Models\OnlineRefund;
use App\Models\PayLink;
use App\Models\Payment;
use App\Models\Quotation;
use App\Support\India;
use App\Support\Tenant;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Razorpay payment links and the money that comes in through them.
 * Everything that changes the books locks the lead first, so events that repeat, swap places or arrive together count once.
 */
class PayLinks
{
    private const DAYS = 30;

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['amount_paise' => $message]);
    }

    public static function connected(): bool
    {
        return Connection::for('razorpay') !== null;
    }

    /** The WhatsApp template payment_link gets these values, in this order. */
    public static function message(PayLink $link): array
    {
        return [$link->lead->name, self::purpose($link), India::money($link->amount_paise), $link->url];
    }

    public static function purpose(PayLink $link): string
    {
        return $link->invoice ? 'invoice '.$link->invoice->number : 'booking advance';
    }

    /** A new link, or the open one that already asks for the same thing. */
    public static function create(Lead $lead, int $amount, ?Invoice $invoice = null, ?Quotation $quotation = null): PayLink
    {
        $c = Connection::for('razorpay') ?? self::fail('Razorpay is not connected yet. An admin can connect it on the Connections page.');
        try {
            // Two quick clicks must not make two links.
            return Cache::lock("pay-link:{$lead->id}", 40)->block(25, fn () => self::make($c, $lead, $amount, $invoice, $quotation));
        } catch (LockTimeoutException) {
            self::fail('A payment link is already being made. Try again in a moment.');
        }
    }

    private static function make(Connection $c, Lead $lead, int $amount, ?Invoice $invoice, ?Quotation $quotation): PayLink
    {
        if ($amount < 100) {
            self::fail('The amount must be at least ₹1.');
        }
        if ($invoice) {
            $invoice = Invoice::where(['lead_id' => $lead->id, 'type' => 'invoice', 'status' => 'issued'])->find($invoice->id) ?? self::fail('Choose an issued invoice of this customer.');
            if ($amount > $invoice->balance_paise) {
                self::fail('This is more than the balance of '.India::money(max(0, $invoice->balance_paise)).'.');
            }
        }
        $test = Razorpay::test($c);
        $same = PayLink::where(['lead_id' => $lead->id, 'status' => 'open', 'amount_paise' => $amount, 'test' => $test, 'invoice_id' => $invoice?->id])
            // For an invoice it does not matter who made the link: a reminder and the quotation page must not give two that can both be paid.
            ->when(! $invoice, fn ($q) => $q->where('quotation_id', $quotation?->id))->where('expires_at', '>', now()->addDay())->latest('id')->first();
        if ($same) {
            return $same;
        }
        $company = app(Tenant::class)->company();
        // Saved before Razorpay is asked, so a payment can always be traced back.
        $link = PayLink::create(['lead_id' => $lead->id, 'invoice_id' => $invoice?->id, 'quotation_id' => $quotation?->id, 'reference' => 'packo_'.Str::lower(Str::random(26)),
            'amount_paise' => $amount, 'test' => $test, 'expires_at' => now()->addDays(self::DAYS), 'created_by' => auth()->id()]);
        $digits = preg_replace('/\D/', '', $lead->phone);
        $phone = strlen($digits) === 10 ? "+91{$digits}" : "+{$digits}";
        try {
            $r = Razorpay::api($c)->post('/payment_links', [
                'amount' => $amount, 'currency' => 'INR', 'accept_partial' => false, 'reference_id' => $link->reference, 'expire_by' => $link->expires_at->timestamp,
                'description' => Str::limit("{$company->name}: ".self::purpose($link), 200),
                'customer' => array_filter(['name' => $lead->name, 'email' => $lead->email, 'contact' => strlen($phone) >= 11 && strlen($phone) <= 14 ? $phone : null]),
                'notify' => ['sms' => false, 'email' => false], 'reminder_enable' => false,
            ]);
        } catch (HttpClientException) {
            // Razorpay may still have made it. The hourly check cannot find it without its id, and nobody has the address, so it can never be paid.
            $link->update(['status' => 'failed', 'note' => 'Razorpay did not answer.']);
            self::fail('Razorpay did not answer. Try again in a minute.');
        }
        if (! $r->successful() || ! str_starts_with((string) $r->json('short_url'), config('services.pay_link_start', 'https://'))) {
            $link->update(['status' => 'failed', 'note' => self::reason($r)]);
            self::fail('Razorpay said: '.self::reason($r));
        }
        $link->update(['status' => 'open', 'provider_id' => $r->json('id'), 'order_id' => $r->json('order_id'), 'url' => $r->json('short_url')]);
        $lead->log('payment', 'Payment link made for '.India::money($amount).' ('.self::purpose($link).')'.($test ? ', test mode' : ''));

        return $link;
    }

    private static function reason(Response $r): string
    {
        return mb_substr($r->json('error.description') ?: "Error {$r->status()}", 0, 250);
    }

    /** What the customer still has to pay for this quotation: the invoice balance, or before that the advance. */
    public static function due(Quotation $quotation): array
    {
        if ($quotation->status !== 'accepted') {
            return [0, null];
        }
        $invoices = Invoice::where(['quotation_id' => $quotation->id, 'type' => 'invoice', 'status' => 'issued'])->orderBy('id')->get();
        if ($invoices->isNotEmpty()) {
            $open = $invoices->first(fn ($i) => $i->balance_paise > 0);

            return [(int) $open?->balance_paise, $open];
        }

        return [self::advanceDue($quotation), null];
    }

    private static function advanceDue(Quotation $quotation): int
    {
        // Nobody should pay for a job that was cancelled, unless it was booked again.
        $jobs = Move::where('lead_id', $quotation->lead_id)->where(fn ($q) => $q->where('quotation_id', $quotation->id)->orWhereNull('quotation_id'))->pluck('status');
        if ($jobs->isNotEmpty() && $jobs->every(fn ($s) => $s === 'cancelled')) {
            return 0;
        }

        return max(0, $quotation->advance_paise - max(0, Billing::unallocated($quotation->lead_id)));
    }

    /** Ask Razorpay to close the link. Returns false when it was paid or closed in the meantime. */
    public static function cancel(PayLink $link, string $why): bool
    {
        $c = Connection::for('razorpay') ?? self::fail('Razorpay is not connected.');
        if ($link->status !== 'open') {
            return false;
        }
        if ($link->test !== Razorpay::test($c)) {
            self::fail('This link was made in '.($link->test ? 'test' : 'live').' mode. Cancel it in the Razorpay dashboard.');
        }
        try {
            $r = Razorpay::api($c)->post("/payment_links/{$link->provider_id}/cancel");
        } catch (HttpClientException) {
            self::fail('Razorpay did not answer. The link is still open. Try again in a minute.');
        }
        if ($r->successful()) {
            // A payment that arrived in the same second wins.
            if (PayLink::whereKey($link->id)->where('status', 'open')->update(['status' => 'cancelled', 'note' => mb_substr($why, 0, 300)])) {
                $link->lead?->log('payment', 'Payment link for '.India::money($link->amount_paise).' cancelled: '.$why);
            }

            return true;
        }
        self::sync($link);
        if ($link->refresh()->status === 'open') {
            $link->update(['note' => 'Could not be cancelled: '.self::reason($r)]);
            self::fail('Razorpay said: '.self::reason($r));
        }

        return false;
    }

    /** Close links that ask for more than is still owed, and try refunds that could not be entered before. */
    public static function check(int $leadId): void
    {
        foreach (OnlineRefund::where(['lead_id' => $leadId, 'status' => 'processed', 'payment_id' => null])->get() as $refund) {
            self::enterRefund($refund);
        }
        foreach (PayLink::where(['lead_id' => $leadId, 'status' => 'open'])->with(['invoice', 'quotation'])->get() as $link) {
            if (self::stillOwed($link) < $link->amount_paise && self::connected()) {
                try {
                    self::cancel($link, 'the amount was paid another way or has changed');
                } catch (ValidationException $e) {
                    // The hourly check tries again. Staff see the reason next to the link.
                    $link->update(['note' => mb_substr($e->getMessage(), 0, 300)]);
                }
            }
        }
    }

    private static function stillOwed(PayLink $link): int
    {
        if ($link->invoice_id) {
            return $link->invoice?->status === 'issued' ? (int) $link->invoice->balance_paise : 0;
        }
        if ($link->quotation && $link->quotation->advance_paise > 0) {
            // Once the invoice is out, the customer gets a link for its balance instead.
            return Invoice::where(['quotation_id' => $link->quotation_id, 'type' => 'invoice', 'status' => 'issued'])->exists() ? 0 : self::advanceDue($link->quotation);
        }
        // An advance that staff asked for: count what came in another way after the link was made, also through another link.
        $since = (int) Payment::where(['lead_id' => $link->lead_id, 'kind' => 'receipt', 'voided_at' => null])->where('created_at', '>=', $link->created_at)
            ->whereNotIn('id', OnlinePayment::where('pay_link_id', $link->id)->whereNotNull('payment_id')->select('payment_id'))->sum('amount_paise');

        return max(0, $link->amount_paise - $since);
    }

    /** One event from Razorpay. Events can repeat and can arrive in any order. */
    public static function fromHook(array $e, Connection $c): ?int
    {
        [$linkData, $payment, $refund] = [$e['link'] ?? null, $e['payment'] ?? null, $e['refund'] ?? null];
        $link = self::find($linkData, $payment, $refund, $c);
        if (! $link) {
            return null; // The company also uses Razorpay for something else.
        }
        if (! empty($linkData['order_id']) && ! $link->order_id) {
            $link->update(['order_id' => $linkData['order_id']]);
        }
        if ($payment) {
            self::take($link, $payment);
        }
        if ($refund && ! empty($refund['id'])) {
            self::refund($link, $refund);
        }
        if (in_array($e['event'], ['payment_link.cancelled', 'payment_link.expired'], true)) {
            PayLink::whereKey($link->id)->whereIn('status', ['creating', 'open'])->update(['status' => Str::after($e['event'], '.')]);
        }

        return $link->lead_id;
    }

    private static function find(?array $link, ?array $payment, ?array $refund, Connection $c): ?PayLink
    {
        $order = $link['order_id'] ?? $payment['order_id'] ?? null;
        $paid = $refund['payment_id'] ?? $payment['id'] ?? null;
        $found = (! empty($link['id']) ? PayLink::where('provider_id', $link['id'])->first() : null)
            ?? (! empty($link['reference_id']) ? PayLink::where('reference', $link['reference_id'])->first() : null)
            ?? ($paid ? OnlinePayment::where('provider_id', $paid)->first()?->link : null)
            ?? ($order ? PayLink::where('order_id', $order)->first() : null);
        // A failed payment names only its order. Ask Razorpay which link that was, if an open link has no order yet.
        if (! $found && $order && PayLink::whereNull('order_id')->where('status', 'open')->exists()) {
            try {
                $receipt = Razorpay::api($c)->get("/orders/{$order}")->json('receipt');
                $found = $receipt ? PayLink::where('reference', $receipt)->first() : null;
                $found?->update(['order_id' => $order]);
            } catch (HttpClientException) {
                // Only the note about a failed try is lost. Money that arrives always names its link.
            }
        }

        return $found;
    }

    /** Put one Razorpay payment in the books, once. */
    private static function take(PayLink $link, array $p): void
    {
        if (empty($p['id']) || strtoupper($p['currency'] ?? 'INR') !== 'INR' || ! in_array($p['status'] ?? '', ['captured', 'refunded', 'failed'], true)) {
            return;
        }
        $failed = $p['status'] === 'failed';
        // A payment that Razorpay returned by itself was never captured, so the company never had it.
        if (! $failed && array_key_exists('captured', $p) && ! $p['captured']) {
            return;
        }
        DB::transaction(function () use ($link, $p, $failed) {
            $lead = Lead::withTrashed()->lockForUpdate()->findOrFail($link->lead_id);
            $online = OnlinePayment::where('provider_id', $p['id'])->lockForUpdate()->first();
            if ($online && ($failed || $online->status === 'captured')) {
                return;
            }
            $at = isset($p['created_at']) ? Carbon::createFromTimestamp($p['created_at'], config('app.timezone')) : now();
            $online ??= new OnlinePayment(['lead_id' => $lead->id, 'pay_link_id' => $link->id, 'provider_id' => $p['id']]);
            $online->fill(['amount_paise' => (int) $p['amount'], 'method' => mb_substr((string) ($p['method'] ?? ''), 0, 20) ?: null, 'status' => $failed ? 'failed' : 'captured',
                'error' => $failed ? mb_substr((string) ($p['error_description'] ?? 'The payment did not go through.'), 0, 300) : null, 'paid_at' => $at])->save();
            if ($failed) {
                $lead->log('payment', 'Online payment of '.India::money($online->amount_paise).' failed'.($link->test ? ' (test)' : '').': '.$online->error);

                return;
            }
            $link = PayLink::lockForUpdate()->findOrFail($link->id);
            $link->update(['status' => 'paid', 'note' => null]);
            if ($link->test) {
                $lead->log('payment', 'Test payment of '.India::money($online->amount_paise).' worked. No real money, so it is not in the books.');

                return;
            }
            if ($lead->trashed()) {
                $lead->restore();
                $lead->log('system', 'Lead brought back, because an online payment arrived.');
            }
            // An advance paid after the invoice was issued belongs to that invoice.
            $invoice = $link->invoice_id ?? Invoice::where(['lead_id' => $lead->id, 'type' => 'invoice', 'status' => 'issued'])->where('balance_paise', '>', 0)
                ->when($link->quotation_id, fn ($q, $id) => $q->orderByRaw('quotation_id = ? desc', [$id]))->orderBy('id')->value('id');
            $method = $online->method;
            $payment = Billing::receive($lead, ['kind' => 'receipt', 'amount_paise' => $online->amount_paise, 'invoice_id' => $invoice, 'keep_rest' => true,
                'mode' => in_array($method, ['upi', 'card'], true) ? $method : ($method === 'emi' ? 'card' : 'bank'), 'reference' => $online->provider_id,
                'received_on' => $at->isFuture() ? today()->toDateString() : $at->toDateString(), 'notes' => 'Paid online with Razorpay'.($method ? " ({$method})" : '')]);
            $online->update(['payment_id' => $payment->id]);
        });
    }

    private static function refund(PayLink $link, array $r): void
    {
        $status = match ($r['status'] ?? '') {
            'processed' => 'processed', 'failed' => 'failed', default => 'pending'
        };
        $refund = DB::transaction(function () use ($link, $r, $status) {
            $lead = Lead::withTrashed()->lockForUpdate()->findOrFail($link->lead_id);
            $online = OnlinePayment::where('provider_id', $r['payment_id'] ?? '')->lockForUpdate()->first();
            if (! $online) {
                return null; // Returned before it was captured, so the money never arrived.
            }
            $refund = OnlineRefund::where('provider_id', $r['id'])->lockForUpdate()->first();
            // Processed and failed are final; a late "created" changes nothing.
            if ($refund && ($refund->status === $status || $refund->status !== 'pending')) {
                return $refund;
            }
            $refund ??= new OnlineRefund(['lead_id' => $lead->id, 'online_payment_id' => $online->id, 'provider_id' => $r['id']]);
            $refund->fill(['amount_paise' => (int) $r['amount'], 'status' => $status])->save();
            $lead->log('payment', 'Razorpay refund of '.India::money($refund->amount_paise).': '.$status.($link->test ? ' (test)' : ''));

            return $refund;
        });
        if ($refund?->status === 'processed') {
            self::enterRefund($refund);
        }
    }

    /** Enter the refund in the books. While the money is still on an invoice this waits for the credit note. */
    public static function enterRefund(OnlineRefund $refund): bool
    {
        return DB::transaction(function () use ($refund) {
            $lead = Lead::withTrashed()->lockForUpdate()->findOrFail($refund->lead_id);
            $refund = OnlineRefund::lockForUpdate()->findOrFail($refund->id);
            $online = $refund->online()->with('link')->first();
            // A receipt that staff cancelled is no longer in the books, so its refund must not take other money of the customer.
            if ($refund->status !== 'processed' || $refund->payment_id || $online->link->test || $online->payment?->voided_at || Billing::unallocated($lead->id) < $refund->amount_paise) {
                return false;
            }
            $payment = Billing::receive($lead, ['kind' => 'refund', 'amount_paise' => $refund->amount_paise, 'mode' => $online->payment?->mode ?? 'bank', 'reference' => $refund->provider_id,
                'received_on' => today()->toDateString(), 'notes' => 'Refunded with Razorpay']);
            $refund->update(['payment_id' => $payment->id]);

            return true;
        });
    }

    /** Read the link from Razorpay, in case one of its calls never arrived. */
    public static function sync(PayLink $link): void
    {
        $c = Connection::for('razorpay');
        if (! $c || ! $link->provider_id || $link->test !== Razorpay::test($c)) {
            return;
        }
        $r = Razorpay::api($c)->get("/payment_links/{$link->provider_id}")->throw();
        if ($r->json('order_id') && ! $link->order_id) {
            $link->update(['order_id' => $r->json('order_id')]);
        }
        foreach ($r->json('payments') ?? [] as $p) {
            self::take($link, ['id' => $p['payment_id'] ?? null, 'amount' => $p['amount'] ?? 0, 'status' => $p['status'] ?? '', 'method' => $p['method'] ?? null, 'created_at' => $p['created_at'] ?? null]);
        }
        if (in_array($r->json('status'), ['cancelled', 'expired'], true)) {
            PayLink::whereKey($link->id)->where('status', 'open')->update(['status' => $r->json('status')]);
        }
        $link->touch();
    }
}
