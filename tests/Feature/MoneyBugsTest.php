<?php

namespace Tests\Feature;

use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\QuotationController;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Quotation;
use App\Models\TaxRule;
use App\Services\Billing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Each test here is a bug that was found and fixed. */
class MoneyBugsTest extends TestCase
{
    private function quote(Lead $lead, array $data = []): Quotation
    {
        $this->post("/leads/{$lead->id}/quotations", $this->document($data))->assertSessionHasNoErrors();

        return $lead->quotations()->latest('id')->first();
    }

    private function draft(Lead $lead): Invoice
    {
        $this->post("/leads/{$lead->id}/invoices");

        return $lead->invoices()->latest('id')->first();
    }

    private function issued(Lead $lead): Invoice
    {
        $this->post("/quotations/{$this->quote($lead)->id}/accept")->assertSessionHasNoErrors();
        $invoice = $this->draft($lead);
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();

        return $invoice->fresh();
    }

    private function note(Invoice $invoice): Invoice
    {
        $this->post("/invoices/{$invoice->id}/credit");

        return $invoice->creditNotes()->latest('id')->first();
    }

    private function pay(Lead $lead, int $paise, array $more = [])
    {
        return $this->post("/leads/{$lead->id}/payments", ['kind' => 'receipt', 'amount_paise' => $paise, 'mode' => 'upi', 'received_on' => today()->toDateString(), ...$more]);
    }

    private function invoiceHtml(Invoice $invoice): string
    {
        return preg_replace('/\s+/', ' ', strip_tags(view('pdf.invoice', ['doc' => $invoice->fresh(), 'company' => $this->admin->company, 'logo' => null])->render()));
    }

    public function test_an_advance_that_came_after_the_invoice_can_be_used_on_it(): void
    {
        $lead = $this->lead(['owner_id' => $this->sales->id]);
        $invoice = $this->issued($lead);
        $total = $invoice->total_paise;
        $this->pay($lead, 5000)->assertSessionHasNoErrors();
        $this->assertSame($total, $invoice->fresh()->balance_paise);
        $this->on($this->user('sales', 'third@first.test'))->post("/invoices/{$invoice->id}/advance")->assertForbidden();
        $this->on($this->sales)->post("/invoices/{$invoice->id}/advance")->assertSessionHasNoErrors();
        $this->assertSame([$total - 5000, 0], [$invoice->fresh()->balance_paise, Billing::unallocated($lead->id)]);
        $this->post("/invoices/{$invoice->id}/advance")->assertSessionHasErrors('status');
        // More than is needed: the rest stays an advance.
        $this->pay($lead, $total);
        $this->post("/invoices/{$invoice->id}/advance")->assertSessionHasNoErrors();
        $this->assertSame([0, 5000], [$invoice->fresh()->balance_paise, Billing::unallocated($lead->id)]);
    }

    public function test_the_invoice_pdf_never_counts_credit_or_a_draft_as_money_received(): void
    {
        $lead = $this->lead();
        $this->post("/quotations/{$this->quote($lead)->id}/accept");
        $invoice = $this->draft($lead);
        $this->assertStringContainsString('Received: ₹0 ', $this->invoiceHtml($invoice), 'A draft without any payment.');
        $this->post("/invoices/{$invoice->id}/issue");
        $note = $this->note($invoice);
        $this->put("/invoices/{$note->id}", $this->document(['lines' => [['description' => 'Part', 'qty' => 1, 'rate_paise' => 100000, 'tax_rule_id' => $this->rule()->id]]]))->assertSessionHasNoErrors();
        $this->post("/invoices/{$note->id}/issue")->assertSessionHasNoErrors();
        $this->pay($lead, 200000, ['invoice_id' => $invoice->id])->assertSessionHasNoErrors();
        $html = $this->invoiceHtml($invoice);
        $this->assertStringContainsString('Received: ₹2,000 ', $html);
        $this->assertStringContainsString('Credited: ₹1,180 ', $html);
        $this->assertStringContainsString('Balance: ₹8,620', $html);
    }

    public function test_a_quotation_is_not_billed_twice_after_a_credit_note(): void
    {
        $lead = $this->lead();
        $first = $this->issued($lead);
        $this->post("/invoices/{$this->note($first)->id}/issue")->assertSessionHasNoErrors();
        $second = $this->draft($lead);
        $this->assertNotSame($first->id, $second->id);
        $this->post("/leads/{$lead->id}/invoices")->assertRedirect("/invoices/{$second->id}");
        $this->assertSame(2, $lead->invoices()->where('type', 'invoice')->count());
    }

    public function test_every_accepted_quotation_of_a_lead_can_be_billed(): void
    {
        $lead = $this->lead();
        $a = $this->quote($lead);
        $this->post("/quotations/{$a->id}/accept");
        $b = $this->quote($lead);
        $this->post("/quotations/{$b->id}/accept");
        $this->post("/leads/{$lead->id}/invoices");
        $this->post("/leads/{$lead->id}/invoices");
        $made = $lead->invoices()->with('move')->get();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $made->pluck('quotation_id')->all());
        foreach ($made as $invoice) {
            $this->assertSame($invoice->quotation_id, $invoice->move->quotation_id);
        }
    }

    public function test_a_credit_note_reverses_the_tax_that_was_charged_even_after_the_rule_changed(): void
    {
        $lead = $this->lead();
        $invoice = $this->issued($lead);
        $this->rule()->update(['rate' => 5, 'confirmed' => false, 'effective_to' => today()->subDay()]);
        $rule = $invoice->lines()->first()->tax_rule_id;
        $note = $this->note($invoice);
        $this->get("/invoices/{$note->id}")->assertInertia(fn ($p) => $p->where('taxRules.0.id', $rule)->where('taxRules.0.rate', 18));
        // The screen always saves the draft before issuing it.
        $this->put("/invoices/{$note->id}", $this->document(['lines' => [['description' => 'Transport', 'qty' => 1, 'rate_paise' => 1000000, 'tax_rule_id' => $rule]]]))->assertSessionHasNoErrors();
        $this->assertSame(1180000, $note->fresh()->total_paise);
        $this->post("/invoices/{$note->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame(0, $invoice->fresh()->balance_paise);
        $other = TaxRule::whereKeyNot($rule)->where('mode', 'forward')->first();
        $again = $this->note($this->issued($this->lead(['phone' => '9000000031'])));
        $this->put("/invoices/{$again->id}", $this->document(['lines' => [['description' => 'X', 'qty' => 1, 'rate_paise' => 100, 'tax_rule_id' => $other->id]]]))->assertSessionHasErrors('lines');
    }

    public function test_an_invoice_uses_a_tax_rule_that_applies_on_the_day_it_is_issued(): void
    {
        $lead = $this->lead();
        $this->post("/quotations/{$this->quote($lead)->id}/accept");
        $invoice = $this->draft($lead);
        $old = $this->rule();
        $old->update(['effective_to' => today()]);
        $new = TaxRule::create([...$old->only('sac', 'mode'), 'name' => 'New rate', 'rate' => 12, 'effective_from' => today()->addDay(), 'confirmed' => true]);
        $this->travel(1)->days();
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasErrors('status');
        $this->assertSame('draft', $invoice->fresh()->status);
        $this->put("/invoices/{$invoice->id}", $this->document(['issue_date' => $invoice->issue_date->toDateString(), 'lines' => [['description' => 'Transport', 'qty' => 1, 'rate_paise' => 1000000, 'tax_rule_id' => $new->id]]]))->assertSessionHasNoErrors();
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame(1120000, $invoice->fresh()->total_paise);
    }

    public function test_an_invoice_issued_late_is_not_overdue_at_once(): void
    {
        $lead = $this->lead();
        $this->post("/quotations/{$this->quote($lead)->id}/accept");
        $invoice = $this->draft($lead);
        $this->travel(20)->days();
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame(today()->addDays(7)->toDateString(), $invoice->fresh()->due_date->toDateString());
    }

    public function test_a_refund_cannot_be_put_on_an_invoice(): void
    {
        $lead = $this->lead();
        $invoice = $this->issued($lead);
        $this->pay($lead, 100000);
        $this->pay($lead, 100000, ['kind' => 'refund', 'invoice_id' => $invoice->id])->assertSessionHasErrors('invoice_id');
        $this->assertSame(1180000, $invoice->fresh()->balance_paise);
    }

    public function test_quantities_that_would_be_rounded_when_saved_are_refused(): void
    {
        $lead = $this->lead();
        $line = fn ($qty) => $this->document(['lines' => [['description' => 'Boxes', 'qty' => $qty, 'rate_paise' => 1000000, 'tax_rule_id' => $this->rule()->id]]]);
        $this->post("/leads/{$lead->id}/quotations", $line('2.345'))->assertSessionHasErrors('lines.0.qty');
        $this->post("/leads/{$lead->id}/quotations", $line('2.35'))->assertSessionHasNoErrors();
        $quote = $lead->quotations()->first();
        $this->post("/quotations/{$quote->id}/accept");
        $this->assertSame($quote->total_paise, $this->draft($lead)->total_paise);
    }

    public function test_invoices_and_credit_notes_cannot_share_a_prefix(): void
    {
        $this->put('/settings/options', ['credit_note_prefix' => 'INV'])->assertSessionHasErrors('credit_note_prefix');
        $this->put('/settings/options', ['invoice_prefix' => 'A', 'credit_note_prefix' => 'A'])->assertSessionHasErrors('credit_note_prefix');
        $this->put('/settings/options', ['invoice_prefix' => 'CN', 'credit_note_prefix' => 'C'])->assertSessionHasNoErrors();
    }

    public function test_years_typed_with_two_digits_are_refused_not_a_server_error(): void
    {
        $lead = $this->lead();
        $this->pay($lead, 1000, ['received_on' => '0026-12-01'])->assertSessionHasErrors('received_on');
        $this->post("/leads/{$lead->id}/quotations", $this->document(['issue_date' => '0026-12-01']))->assertSessionHasErrors('issue_date');
        $this->post("/leads/{$lead->id}/quick", ['next_follow_up_at' => '0026-12-01T10:00'])->assertSessionHasErrors('next_follow_up_at');
        $this->post('/tasks', ['title' => 'T', 'type' => 'Call', 'priority' => 'low', 'due_at' => '2060-01-01T10:00'])->assertSessionHasErrors('due_at');
        $this->post('/events', ['title' => 'T', 'starts_at' => '0026-01-01T10:00', 'ends_at' => '2027-01-01T10:00'])->assertSessionHasErrors('starts_at');
        $this->post("/leads/{$lead->id}/surveys", ['mode' => 'visit', 'scheduled_at' => '0026-01-01T10:00'])->assertSessionHasErrors('scheduled_at');
    }

    public function test_a_document_cannot_change_while_someone_else_issues_or_accepts_it(): void
    {
        $lead = $this->lead();
        $quote = $this->quote($lead);
        $late = Quotation::find($quote->id);
        $request = Request::create('/', 'PUT', $this->document(['discount_paise' => 500000]));
        $request->setUserResolver(fn () => $this->admin);
        $this->post("/quotations/{$quote->id}/accept");
        $this->refused(fn () => app(QuotationController::class)->update($request, $late));
        $this->refused(fn () => app(QuotationController::class)->destroy($late));
        $this->refused(fn () => app(QuotationController::class)->revise($late));
        $this->refused(fn () => app(QuotationController::class)->link($late));
        $this->refused(fn () => app(QuotationController::class)->reject($late));
        $this->assertSame(['accepted', 1180000], [$quote->fresh()->status, $quote->fresh()->total_paise]);

        $invoice = $this->draft($lead);
        $late = Invoice::find($invoice->id);
        $this->post("/invoices/{$invoice->id}/issue");
        $this->refused(fn () => app(InvoiceController::class)->update($request, $late));
        $this->refused(fn () => app(InvoiceController::class)->destroy($late));
        $this->assertSame(1180000, $invoice->fresh()->total_paise);
    }

    private function refused(callable $action): void
    {
        try {
            $action();
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());

            return;
        }
        $this->fail('This should have been refused.');
    }

    /** Refunds, receipts and new credit notes lock the lead first, so issuing must too. */
    public function test_issuing_waits_for_other_money_work_on_the_same_lead(): void
    {
        $lead = $this->lead();
        $this->post("/quotations/{$this->quote($lead)->id}/accept");
        $invoice = $this->draft($lead);
        $locks = [];
        DB::listen(function ($q) use (&$locks) {
            if (str_contains($q->sql, 'for update')) {
                $locks[] = preg_match('/from `(\w+)`/', $q->sql, $m) ? $m[1] : '?';
            }
        });
        Billing::issue($invoice);
        $this->assertSame(['leads', 'invoices'], array_slice($locks, 0, 2));
    }

    public function test_pressing_new_version_twice_makes_one_version(): void
    {
        $lead = $this->lead();
        $quote = $this->quote($lead);
        $link = parse_url($this->post("/quotations/{$quote->id}/link")->getSession()->get('link'), PHP_URL_PATH);
        $this->post("/quotations/{$quote->id}/revise");
        $second = $lead->quotations()->latest('id')->first();
        $this->post("/quotations/{$quote->id}/revise")->assertRedirect("/quotations/{$second->id}");
        $this->assertSame(2, $lead->quotations()->count());
        $this->get($link)->assertNotFound();

        // A third version made from the first one also ends the link of the second.
        $link = parse_url($this->post("/quotations/{$second->id}/link")->getSession()->get('link'), PHP_URL_PATH);
        $this->post("/quotations/{$quote->id}/revise");
        $this->assertSame(3, $lead->quotations()->max('version'));
        $this->get($link)->assertNotFound();
        $this->assertSame('superseded', $second->fresh()->status);
    }

    public function test_pressing_book_or_credit_note_twice_makes_one(): void
    {
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/jobs");
        $this->post("/leads/{$lead->id}/jobs")->assertRedirect("/jobs/{$lead->moves()->first()->id}");
        $this->assertSame(1, $lead->moves()->count());
        $lead->moves()->first()->update(['status' => 'cancelled']);
        $this->post("/leads/{$lead->id}/jobs");
        $this->assertSame(2, $lead->moves()->count(), 'A cancelled job can be booked again.');

        $invoice = $this->issued($this->lead(['phone' => '9000000032']));
        $note = $this->note($invoice);
        $this->post("/invoices/{$invoice->id}/credit")->assertRedirect("/invoices/{$note->id}");
        $this->assertSame(1, $invoice->creditNotes()->count());
    }

    public function test_a_message_app_making_a_preview_is_not_the_customer_reading_it(): void
    {
        $lead = $this->lead();
        $quote = $this->quote($lead);
        $path = parse_url($this->post("/quotations/{$quote->id}/link")->getSession()->get('link'), PHP_URL_PATH);
        auth()->logout();
        foreach (['WhatsApp/2.23.20.0', 'facebookexternalhit/1.1', 'TelegramBot (like TwitterBot)'] as $agent) {
            $this->get($path, ['User-Agent' => $agent])->assertOk();
        }
        $this->on($this->admin);
        $this->assertNull($quote->fresh()->viewed_at);
        auth()->logout();
        $this->get($path, ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/130 Mobile'])->assertOk();
        $this->on($this->admin);
        $this->assertNotNull($quote->fresh()->viewed_at);
    }

    public function test_the_owner_gets_a_task_when_a_customer_declines(): void
    {
        $quote = $this->quote($this->lead(['owner_id' => $this->sales->id]));
        $path = parse_url($this->post("/quotations/{$quote->id}/link")->getSession()->get('link'), PHP_URL_PATH);
        $this->post("{$path}/reject", ['reason' => 'Too costly'])->assertRedirect();
        $this->assertSame(1, \App\Models\Task::where(['lead_id' => $quote->lead_id, 'assignee_id' => $this->sales->id, 'status' => 'pending'])->where('title', 'like', 'Quotation declined%')->count());
    }

    public function test_a_customer_cannot_decline_after_the_quotation_was_accepted(): void
    {
        $quote = $this->quote($this->lead());
        $path = parse_url($this->post("/quotations/{$quote->id}/link")->getSession()->get('link'), PHP_URL_PATH);
        $done = false;
        // The acceptance arrives after the decline has started.
        Quotation::retrieved(function (Quotation $q) use (&$done) {
            if (! $done && $q->status === 'sent') {
                $done = true;
                DB::table('quotations')->where('id', $q->id)->update(['status' => 'accepted', 'decided_at' => now()]);
            }
        });
        $this->post("{$path}/reject")->assertStatus(409);
        $this->assertSame('accepted', $quote->fresh()->status);
    }

    public function test_a_long_staff_name_does_not_stop_an_acceptance(): void
    {
        $this->admin->update(['name' => str_repeat('N', 120)]);
        $quote = $this->quote($this->lead());
        $this->on($this->admin->fresh())->post("/quotations/{$quote->id}/accept")->assertSessionHasNoErrors();
        $this->assertSame('accepted', $quote->fresh()->status);
    }

    public function test_overdue_money_is_counted_by_the_indian_date(): void
    {
        $lead = $this->lead();
        $invoice = $this->issued($lead);
        $this->travelTo($invoice->due_date->copy()->addDay()->setTime(0, 30));
        $this->get('/reports?tab=money')->assertInertia(fn ($p) => $p->where('data.ageing.1_7.amount', 1180000)->missing('data.ageing.not_due'));
        $this->assertSame('+05:30', DB::selectOne('select @@session.time_zone as zone')->zone);
    }

    public function test_the_last_valid_day_counts_in_full(): void
    {
        $lead = $this->lead();
        $quote = $this->quote($lead, ['valid_until' => today()->toDateString()]);
        $path = parse_url($this->post("/quotations/{$quote->id}/link")->getSession()->get('link'), PHP_URL_PATH);
        $this->travelTo(today()->setTime(23, 59));
        $this->get($path)->assertOk();
        $this->travel(2)->minutes();
        $this->get($path)->assertStatus(410);
        $this->post("/quotations/{$quote->id}/accept")->assertSessionHasErrors('status');
    }

    public function test_numbers_start_again_at_midnight_on_the_first_of_april_in_india(): void
    {
        $this->travelTo('2027-03-31 23:59:00');
        $a = $this->issued($this->lead());
        $this->travelTo('2027-04-01 00:01:00');
        $b = $this->issued($this->lead(['phone' => '9000000033']));
        $this->assertSame(['INV/26-27/0001', 'INV/27-28/0001'], [$a->number, $b->number]);
    }
}
