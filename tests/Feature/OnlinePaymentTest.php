<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\HookEvent;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\OnlinePayment;
use App\Models\OnlineRefund;
use App\Models\PayLink;
use App\Services\Billing;
use App\Services\PayLinks;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OnlinePaymentTest extends TestCase
{
    private int $made = 0;

    private int $calls = 0;

    /** Status that the pretend Razorpay gives to a cancel request. */
    private int $cancelStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            $path = parse_url($r->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/cancel') => $this->cancelStatus === 200 ? Http::response(['status' => 'cancelled']) : Http::response(['error' => ['description' => 'Payment Link cannot be cancelled']], $this->cancelStatus),
                $path === '/v1/payment_links' => Http::response(['id' => 'plink_'.++$this->made, 'order_id' => "order_{$this->made}", 'short_url' => "https://rzp.io/i/{$this->made}", 'status' => 'created']),
                str_starts_with($path, '/v1/payment_links/') => Http::response(['id' => basename($path), 'status' => 'created', 'payments' => null]),
                default => Http::response(['items' => []]),
            };
        });
    }

    private function connect(string $mode = 'live'): Connection
    {
        $this->post('/connections/razorpay', ['active' => true, 'config' => ['mode' => $mode, 'key_id' => "rzp_{$mode}_abc123", 'key_secret' => 'shh', 'webhook_secret' => 'hook-secret']])->assertSessionHas('success');

        return Connection::for('razorpay');
    }

    private function issued(Lead $lead, array $document = []): Invoice
    {
        $this->post("/leads/{$lead->id}/quotations", $this->document($document))->assertSessionHasNoErrors();
        $this->post("/quotations/{$lead->quotations()->latest('id')->value('id')}/accept");
        $this->post("/leads/{$lead->id}/invoices");
        $invoice = $lead->invoices()->latest('id')->first();
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();

        return $invoice->refresh();
    }

    private function link(Lead $lead, int $amount, ?Invoice $invoice = null): PayLink
    {
        $this->post("/leads/{$lead->id}/pay-links", ['amount_paise' => $amount, 'invoice_id' => $invoice?->id])->assertSessionHasNoErrors();

        return PayLink::latest('id')->first();
    }

    private function payment(PayLink $link, array $more = []): array
    {
        return ['id' => 'pay_1', 'order_id' => $link->order_id, 'amount' => $link->amount_paise, 'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'method' => 'card', 'error_description' => null, 'created_at' => now()->timestamp,
            'card' => ['last4' => '4242', 'network' => 'Visa'], 'contact' => '+919000000001', 'vpa' => 'asha@bank', ...$more];
    }

    private function hook(string $event, array $parts, ?string $secret = 'hook-secret', ?string $id = null)
    {
        $c = Connection::withoutGlobalScopes()->where('provider', 'razorpay')->first();
        $body = json_encode(['event' => $event, 'payload' => array_map(fn ($p) => ['entity' => $p], $parts)]);

        return $this->call('POST', parse_url($c->hookUrl(), PHP_URL_PATH), server: ['HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, $secret), 'HTTP_X_RAZORPAY_EVENT_ID' => $id ?? 'ev_'.++$this->calls, 'CONTENT_TYPE' => 'application/json'], content: $body);
    }

    private function paid(PayLink $link, array $more = [])
    {
        return $this->hook('payment_link.paid', ['payment_link' => ['id' => $link->provider_id, 'order_id' => $link->order_id, 'reference_id' => $link->reference, 'status' => 'paid'], 'payment' => $this->payment($link, $more)]);
    }

    public function test_the_key_must_match_the_chosen_mode(): void
    {
        $this->post('/connections/razorpay', ['active' => true, 'config' => ['mode' => 'live', 'key_id' => 'rzp_test_abc', 'key_secret' => 'x', 'webhook_secret' => 'y']])->assertSessionHas('error', 'This is a test key, but the mode is set to live. Change one of them.');
    }

    public function test_a_payment_is_booked_once_however_often_and_in_whatever_order_events_arrive(): void
    {
        $this->connect();
        $lead = $this->lead();
        $invoice = $this->issued($lead);
        $link = $this->link($lead, 500000, $invoice);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.razorpay.com/v1/payment_links' && $r['amount'] === 500000 && $r['accept_partial'] === false && $r['reference_id'] === $link->reference && $r['customer']['contact'] === '+919000000001');

        $this->hook('payment.captured', ['payment' => $this->payment($link)], 'wrong-secret')->assertUnauthorized();
        $this->assertSame(0, $lead->payments()->count());

        // payment.captured before payment_link.paid, a late failure note, and repeats with the same and with new event ids.
        $this->hook('payment.captured', ['payment' => $this->payment($link)], id: 'same')->assertOk();
        $this->hook('payment.captured', ['payment' => $this->payment($link)], id: 'same')->assertOk();
        $this->paid($link)->assertOk();
        $this->paid($link)->assertOk();
        $this->hook('payment.failed', ['payment' => $this->payment($link, ['status' => 'failed', 'captured' => false])])->assertOk();

        $this->assertSame(1, $lead->payments()->count());
        $payment = $lead->payments()->first();
        $this->assertSame([500000, 'card', 'pay_1'], [$payment->amount_paise, $payment->mode, $payment->reference]);
        $this->assertSame(680000, $invoice->fresh()->balance_paise);
        $this->assertSame('paid', $link->fresh()->status);
        $this->assertSame('captured', OnlinePayment::first()->status);

        // After staff cancel the receipt, a repeated event must not bring it back.
        $this->post("/payments/{$payment->id}/void", ['reason' => 'Test'])->assertSessionHasNoErrors();
        $this->paid($link);
        $this->assertSame(1, $lead->payments()->count());

        $saved = json_encode([HookEvent::all()->pluck('payload'), DB::table('online_payments')->get()]);
        foreach (['4242', 'Visa', 'asha@bank', '9000000001'] as $private) {
            $this->assertStringNotContainsString($private, $saved);
        }
    }

    public function test_a_failed_try_is_shown_and_the_next_try_counts(): void
    {
        $this->connect();
        $lead = $this->lead();
        $link = $this->link($lead, 200000);
        $this->hook('payment.failed', ['payment' => $this->payment($link, ['id' => 'pay_bad', 'status' => 'failed', 'captured' => false, 'error_description' => 'The bank said no'])]);
        $this->assertSame(0, $lead->payments()->count());
        $this->assertSame('open', $link->fresh()->status);
        $this->get("/leads/{$lead->id}?tab=billing")->assertInertia(fn ($p) => $p->where('extras.PayOnline.links.0.payments.0.error', 'The bank said no'));
        $this->paid($link, ['method' => 'upi']);
        $this->assertSame(200000, Billing::unallocated($lead->id));
    }

    public function test_links_close_when_the_money_comes_another_way(): void
    {
        $this->connect();
        $lead = $this->lead();
        $invoice = $this->issued($lead);
        $link = $this->link($lead, 1180000, $invoice);
        // The same request again gives the same link.
        $this->assertSame($link->id, $this->link($lead, 1180000, $invoice)->id);
        $this->post("/leads/{$lead->id}/payments", ['kind' => 'receipt', 'amount_paise' => 100000, 'mode' => 'cash', 'received_on' => today()->toDateString(), 'invoice_id' => $invoice->id])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $link->fresh()->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), "/payment_links/{$link->provider_id}/cancel"));

        // A link that still fits the balance stays, and money that arrives on a closing link is never lost.
        $part = $this->link($lead, 80000, $invoice);
        $this->cancelStatus = 400;
        $this->post("/leads/{$lead->id}/payments", ['kind' => 'receipt', 'amount_paise' => 1000000, 'mode' => 'cash', 'received_on' => today()->toDateString(), 'invoice_id' => $invoice->id]);
        $this->assertSame('open', $part->fresh()->status);
        $this->post("/leads/{$lead->id}/payments", ['kind' => 'receipt', 'amount_paise' => 50000, 'mode' => 'cash', 'received_on' => today()->toDateString(), 'invoice_id' => $invoice->id]);
        $this->assertStringContainsString('cannot be cancelled', $part->fresh()->note);
        $this->paid($part);
        $this->assertSame(0, $invoice->fresh()->balance_paise);
        $this->assertSame(50000, Billing::unallocated($lead->id));
    }

    public function test_refunds_wait_for_the_credit_note_and_are_entered_once(): void
    {
        $this->connect();
        $lead = $this->lead();
        $invoice = $this->issued($lead);
        $link = $this->link($lead, 1180000, $invoice);
        $refund = ['id' => 'rfnd_1', 'payment_id' => 'pay_1', 'amount' => 1180000, 'status' => 'processed'];
        // The refund is the first thing Packo hears about this payment.
        $this->hook('refund.processed', ['refund' => $refund, 'payment' => $this->payment($link, ['status' => 'refunded'])])->assertOk();
        $this->hook('refund.created', ['refund' => [...$refund, 'status' => 'pending'], 'payment' => $this->payment($link)])->assertOk();
        $this->assertSame(0, $invoice->fresh()->balance_paise);
        $this->assertSame('processed', OnlineRefund::first()->status);
        $this->assertNull(OnlineRefund::first()->payment_id);

        $this->post("/invoices/{$invoice->id}/credit");
        $this->post('/invoices/'.$lead->invoices()->where('type', 'credit_note')->value('id').'/issue')->assertSessionHasNoErrors();
        $this->hook('refund.processed', ['refund' => $refund, 'payment' => $this->payment($link)]);
        $this->assertSame(1, $lead->payments()->where('kind', 'refund')->count());
        $this->assertSame(0, Billing::unallocated($lead->id));
    }

    public function test_test_payments_never_reach_the_books(): void
    {
        $this->connect('test');
        $lead = $this->lead();
        $link = $this->link($lead, 200000);
        $this->paid($link);
        $this->assertTrue($link->fresh()->test);
        $this->assertSame('paid', $link->fresh()->status);
        $this->assertSame(0, $lead->payments()->count());
        $this->get("/leads/{$lead->id}?tab=billing")->assertInertia(fn ($p) => $p->where('extras.PayOnline.test', true));
    }

    public function test_the_customer_pays_the_advance_and_then_the_balance_from_the_quotation_page(): void
    {
        $this->connect();
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document(['advance_paise' => 300000]));
        $q = $lead->quotations()->first();
        $path = parse_url($this->post("/quotations/{$q->id}/link")->getSession()->get('link'), PHP_URL_PATH);
        auth()->logout();
        app(Tenant::class)->set(null);
        $this->get("{$path}/pay")->assertRedirect($path);
        $this->post("{$path}/accept", ['name' => 'Asha Nair', 'agree' => '1']);
        $this->get($path)->assertOk()->assertSee('Pay the advance')->assertSee('₹3,000');
        $this->get("{$path}/pay")->assertRedirect('https://rzp.io/i/1');
        $this->get("{$path}/pay")->assertRedirect('https://rzp.io/i/1');
        $this->assertSame(1, DB::table('pay_links')->count());

        $this->on($this->admin);
        $this->paid(PayLink::first());
        $this->on($this->admin);
        $this->get($path)->assertDontSee('Pay the advance');
        $this->post("/leads/{$lead->id}/invoices");
        $invoice = $lead->invoices()->first();
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $this->get($path)->assertSee("Pay invoice {$invoice->fresh()->number}")->assertSee('₹8,800');
        $this->get("{$path}/pay")->assertRedirect('https://rzp.io/i/2');
        $this->assertSame($invoice->id, PayLink::latest('id')->value('invoice_id'));
    }

    public function test_staff_and_the_quotation_page_give_the_same_link_for_an_invoice_and_the_customer_sees_that_it_is_paid(): void
    {
        $this->connect();
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document(['advance_paise' => 300000, 'notes' => 'Mind the piano']))->assertSessionHasNoErrors();
        $path = parse_url($this->post("/quotations/{$lead->quotations()->value('id')}/link")->getSession()->get('link'), PHP_URL_PATH);
        $this->get($path)->assertSee('Mind the piano');
        $this->post("{$path}/accept", ['name' => 'Asha Nair', 'agree' => '1']);
        $this->get($path)->assertDontSee('We have received your advance');
        Billing::receive($lead, ['kind' => 'receipt', 'amount_paise' => 300000, 'mode' => 'cash', 'received_on' => today()->toDateString()]);
        $this->get($path)->assertSee('We have received your advance of ₹3,000');
        $this->post("/leads/{$lead->id}/invoices");
        $invoice = $lead->invoices()->first();
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $link = $this->link($lead, 880000, $invoice->refresh());
        $this->get("{$path}/pay")->assertRedirect($link->url);
        $this->assertSame(1, PayLink::where('status', 'open')->count());
        $this->paid($link);
        $this->on($this->admin);
        $this->get($path)->assertSee("Invoice {$invoice->number} is fully paid");
    }

    public function test_only_the_right_people_and_company_reach_a_link(): void
    {
        $this->connect();
        $lead = $this->lead();
        $link = $this->link($lead, 200000);
        $other = $this->user('sales', 'other@first.test');
        $this->on($other)->post("/pay-links/{$link->id}/cancel")->assertForbidden();
        $this->on($other)->post("/leads/{$lead->id}/pay-links", ['amount_paise' => 1000])->assertForbidden();
        $second = $this->company('Second Movers', 'admin@second.test');
        $this->on($second)->post("/pay-links/{$link->id}/cancel")->assertNotFound();
        $this->on($this->sales)->post("/pay-links/{$link->id}/cancel")->assertSessionHas('success');
        $this->assertSame('cancelled', $link->fresh()->status);
    }

    public function test_the_hourly_check_finds_a_payment_whose_call_was_lost(): void
    {
        $this->connect();
        $lead = $this->lead();
        $link = $this->link($lead, 200000);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['status' => 'paid', 'order_id' => $link->order_id, 'payments' => [['payment_id' => 'pay_1', 'amount' => 200000, 'status' => 'captured', 'method' => 'upi', 'created_at' => now()->timestamp]]])]);
        PayLinks::sync($link);
        PayLinks::sync($link->fresh());
        $this->paid($link);
        $this->assertSame(200000, Billing::unallocated($lead->id));
        $this->assertSame('paid', $link->fresh()->status);
    }

    public function test_a_refund_of_a_cancelled_receipt_takes_no_other_money(): void
    {
        $this->connect();
        $lead = $this->lead();
        $link = $this->link($lead, 200000);
        $this->paid($link);
        $this->post('/payments/'.$lead->payments()->value('id').'/void', ['reason' => 'Returned']);
        // The customer brings cash instead, and only then does Razorpay report the refund.
        $this->post("/leads/{$lead->id}/payments", ['kind' => 'receipt', 'amount_paise' => 200000, 'mode' => 'cash', 'received_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->hook('refund.processed', ['refund' => ['id' => 'rfnd_1', 'payment_id' => 'pay_1', 'amount' => 200000, 'status' => 'processed'], 'payment' => $this->payment($link, ['status' => 'refunded'])])->assertOk();
        PayLinks::check($lead->id);
        $this->assertSame(200000, Billing::unallocated($lead->id));
        $this->assertSame(0, $lead->payments()->where('kind', 'refund')->count());
    }

    public function test_events_of_another_company_or_in_another_currency_book_nothing(): void
    {
        $this->connect();
        $lead = $this->lead();
        $link = $this->link($lead, 200000);
        $this->paid($link, ['currency' => 'USD'])->assertOk();
        // The other company signs with its own secret, but names the link of the first one.
        $this->on($this->company('Second Movers', 'admin@second.test'));
        $c = Connection::create(['provider' => 'razorpay', 'active' => true, 'config' => ['mode' => 'live', 'key_id' => 'rzp_live_b', 'key_secret' => 'b', 'webhook_secret' => 'b']]);
        $body = json_encode(['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['id' => $link->provider_id, 'order_id' => $link->order_id, 'reference_id' => $link->reference]], 'payment' => ['entity' => $this->payment($link)]]]);
        $this->call('POST', parse_url($c->hookUrl(), PHP_URL_PATH), server: ['HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'b'), 'CONTENT_TYPE' => 'application/json'], content: $body)->assertOk();
        $this->on($this->admin);
        $this->assertSame([0, 0, 'open'], [$lead->payments()->count(), OnlinePayment::count(), $link->fresh()->status]);
    }
}
