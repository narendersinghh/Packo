<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Quotation;
use App\Models\TaxRule;
use App\Services\Billing;
use App\Support\Tenant;
use Tests\TestCase;

class BillingTest extends TestCase
{
    private function quote(Lead $lead, array $data = []): Quotation
    {
        $this->post("/leads/{$lead->id}/quotations", $this->document($data))->assertSessionHasNoErrors();

        return $lead->quotations()->latest('id')->first();
    }

    private function invoice(Lead $lead): Invoice
    {
        $this->post("/leads/{$lead->id}/invoices");

        return $lead->invoices()->latest('id')->first();
    }

    private function pay(Lead $lead, int $paise, array $more = [])
    {
        return $this->post("/leads/{$lead->id}/payments", ['kind' => 'receipt', 'amount_paise' => $paise, 'mode' => 'upi', 'received_on' => today()->toDateString(), ...$more]);
    }

    public function test_the_customer_can_accept_with_the_private_link_once(): void
    {
        $lead = $this->lead();
        $q = $this->quote($lead);
        $link = $this->post("/quotations/{$q->id}/link")->getSession()->get('link');
        $path = parse_url($link, PHP_URL_PATH);
        $this->assertStringNotContainsString(basename($path), json_encode($q->fresh()->getAttributes()));

        auth()->logout();
        app(Tenant::class)->set(null);
        $this->get($path)->assertOk()->assertSee('Accept quotation');
        $this->post("{$path}/accept", ['name' => 'Asha'])->assertSessionHasErrors('agree');
        $this->post("{$path}/accept", ['name' => 'Asha Nair', 'agree' => '1'])->assertRedirect();
        $this->post("{$path}/accept", ['name' => 'Asha Nair', 'agree' => '1'])->assertSessionHasErrors('status');
        $this->get($path)->assertOk()->assertDontSee('Accept quotation');

        $this->on($this->admin);
        $lead->refresh();
        $this->assertSame('booked', $lead->stage->kind);
        $this->assertSame(1, $lead->moves()->count());
        $this->assertSame(1180000, $lead->value_paise);
    }

    public function test_wrong_replaced_and_expired_links_do_not_work(): void
    {
        $lead = $this->lead();
        $q = $this->quote($lead);
        $old = parse_url($this->post("/quotations/{$q->id}/link")->getSession()->get('link'), PHP_URL_PATH);
        $new = parse_url($this->post("/quotations/{$q->id}/link")->getSession()->get('link'), PHP_URL_PATH);
        $this->get($old)->assertNotFound();
        $this->get('/q/'.str_repeat('a', 48))->assertNotFound();
        $this->get($new)->assertOk();
        $q->fresh()->update(['valid_until' => today()->subDay()]);
        $this->get($new)->assertStatus(410);
        $this->post("{$new}/accept", ['name' => 'Asha Nair', 'agree' => '1'])->assertStatus(410);
    }

    public function test_a_sent_quotation_changes_only_through_a_new_version(): void
    {
        $lead = $this->lead();
        $q = $this->quote($lead);
        $this->post("/quotations/{$q->id}/link");
        $this->put("/quotations/{$q->id}", $this->document())->assertStatus(409);
        $this->post("/quotations/{$q->id}/revise");
        $this->assertSame('superseded', $q->fresh()->status);
        $this->assertSame(2, $lead->quotations()->latest('id')->first()->version);
        $this->assertSame(1, $lead->quotations()->latest('id')->first()->lines()->count());
    }

    public function test_totals_are_worked_out_on_the_server(): void
    {
        $q = $this->quote($this->lead(), ['total_paise' => 1, 'cgst_paise' => 0]);
        $this->assertSame(1180000, $q->total_paise);
    }

    public function test_advance_is_used_on_the_invoice_and_the_balance_follows_payments(): void
    {
        $lead = $this->lead();
        $q = $this->quote($lead);
        $this->post("/quotations/{$q->id}/accept");
        $this->pay($lead, 300000)->assertSessionHasNoErrors();
        $invoice = $this->invoice($lead);
        $this->assertNull($invoice->number);
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertStringStartsWith('INV/', $invoice->number);
        $this->assertSame(880000, $invoice->balance_paise);
        $this->pay($lead, 880001, ['invoice_id' => $invoice->id])->assertSessionHasErrors('amount_paise');
        $this->pay($lead, 880000, ['invoice_id' => $invoice->id])->assertSessionHasNoErrors();
        $this->assertSame('paid', $invoice->fresh()->paymentStatus());

        $last = $lead->payments()->latest('id')->first();
        $this->post("/payments/{$last->id}/void", ['reason' => 'Wrong entry'])->assertSessionHasNoErrors();
        $this->assertSame(880000, $invoice->fresh()->balance_paise);
    }

    public function test_issued_invoices_are_locked_and_corrected_with_credit_notes(): void
    {
        $lead = $this->lead();
        $this->post("/quotations/{$this->quote($lead)->id}/accept");
        $this->pay($lead, 1180000);
        $invoice = $this->invoice($lead);
        $this->post("/invoices/{$invoice->id}/issue");
        $this->put("/invoices/{$invoice->id}", $this->document())->assertStatus(409);
        $this->delete("/invoices/{$invoice->id}")->assertStatus(409);

        $this->post("/invoices/{$invoice->id}/credit");
        $note = $lead->invoices()->where('type', 'credit_note')->first();
        $this->post("/invoices/{$note->id}/issue")->assertSessionHasNoErrors();
        $this->assertStringStartsWith('CN/', $note->fresh()->number);
        $this->assertSame(0, $invoice->fresh()->balance_paise);
        $this->assertSame(1180000, Billing::unallocated($lead->id));

        // Credit cannot exceed the invoice, and the freed money can be refunded once.
        $this->post("/invoices/{$invoice->id}/credit");
        $second = $lead->invoices()->where('type', 'credit_note')->latest('id')->first();
        $this->post("/invoices/{$second->id}/issue")->assertSessionHasErrors('status');
        $this->pay($lead, 1180000, ['kind' => 'refund'])->assertSessionHasNoErrors();
        $this->pay($lead, 100, ['kind' => 'refund'])->assertSessionHasErrors('amount_paise');
        $receipt = $lead->payments()->where('kind', 'receipt')->first();
        $this->post("/payments/{$receipt->id}/void", ['reason' => 'x'])->assertSessionHasErrors('reason');
    }

    public function test_a_credit_note_is_not_shown_as_money_received(): void
    {
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document());
        $this->post("/quotations/{$lead->quotations()->value('id')}/accept");
        $this->post("/leads/{$lead->id}/invoices");
        $invoice = $lead->invoices()->first();
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $credit = function (int $rate) use ($invoice) {
            $this->post("/invoices/{$invoice->id}/credit");
            $note = $invoice->creditNotes()->latest('id')->first();
            $this->put("/invoices/{$note->id}", $this->document(['lines' => [['description' => 'Transport', 'qty' => 1, 'rate_paise' => $rate, 'tax_rule_id' => $this->rule()->id]]]))->assertSessionHasNoErrors();
            $this->post("/invoices/{$note->id}/issue")->assertSessionHasNoErrors();
        };
        $listed = fn (string $status) => collect($this->get("/invoices?status={$status}")->viewData('page')['props']['invoices']['data'])->pluck('id')->contains($invoice->id);
        $credit(200000);
        $this->assertSame('unpaid', $invoice->fresh()->paymentStatus());
        $this->assertSame([true, false, false], array_map($listed, ['unpaid', 'partial', 'paid']));
        Billing::receive($lead, ['kind' => 'receipt', 'amount_paise' => 100000, 'mode' => 'cash', 'received_on' => today()->toDateString(), 'invoice_id' => $invoice->id]);
        $this->assertSame('partial', $invoice->fresh()->paymentStatus());
        $this->assertSame([false, true, false], array_map($listed, ['unpaid', 'partial', 'paid']));
        $credit(800000);
        $this->assertSame('credited', $invoice->fresh()->paymentStatus());
        $this->assertSame([false, false, false], array_map($listed, ['unpaid', 'partial', 'paid']));
    }

    public function test_the_advance_cannot_be_more_than_the_total(): void
    {
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document(['advance_paise' => 1180001]))->assertSessionHasErrors('advance_paise');
        $this->assertSame(0, $lead->quotations()->count());
        $this->post("/leads/{$lead->id}/quotations", $this->document(['advance_paise' => 1180000]))->assertSessionHasNoErrors();
    }

    public function test_unconfirmed_tax_rules_block_real_invoices(): void
    {
        $lead = $this->lead();
        $this->post("/quotations/{$this->quote($lead)->id}/accept");
        $invoice = $this->invoice($lead);
        TaxRule::query()->update(['confirmed' => false]);
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasErrors('status');
        $this->assertSame('draft', $invoice->fresh()->status);
    }

    public function test_invoice_numbers_have_no_gaps(): void
    {
        $numbers = [];
        foreach (range(1, 3) as $i) {
            $lead = $this->lead(['phone' => '900000020'.$i]);
            $this->post("/quotations/{$this->quote($lead)->id}/accept");
            $invoice = $this->invoice($lead);
            if ($i === 2) {
                $this->delete("/invoices/{$invoice->id}");

                continue;
            }
            $this->post("/invoices/{$invoice->id}/issue");
            $numbers[] = substr($invoice->fresh()->number, -4);
        }
        $this->assertSame(['0001', '0002'], $numbers);
    }

    public function test_job_lr_packing_and_every_pdf(): void
    {
        $lead = $this->lead(['name' => 'आशा नायर']);
        $q = $this->quote($lead, ['customer_name' => 'आशा नायर']);
        $this->post("/quotations/{$q->id}/accept");
        $job = $lead->moves()->first();
        $this->put("/jobs/{$job->id}/packing", ['items' => [['contents' => 'Books', 'qty' => 3, 'material' => 'Carton']]])->assertSessionHasNoErrors();
        $lr = ['issue_date' => today()->toDateString(), 'consignor_name' => 'Asha', 'consignee_name' => 'Asha', 'origin' => 'Gurugram', 'destination' => 'Pune', 'vehicle_number' => 'HR55AB1234', 'packages' => 3, 'goods_description' => 'Used household goods',
            'gross_weight_kg' => 900, 'freight_terms' => 'paid', 'freight_paise' => 0, 'declared_value_paise' => 0, 'risk' => 'owner', 'tax_payable_by' => 'transporter'];
        $this->post("/jobs/{$job->id}/lrs", [...$lr, 'gross_weight_kg' => ''])->assertSessionHasErrors('gross_weight_kg');
        $this->post("/jobs/{$job->id}/lrs", $lr)->assertSessionHasNoErrors();
        $this->pay($lead, 100000);
        $invoice = $this->invoice($lead);
        $this->post("/invoices/{$invoice->id}/issue");
        foreach (["/quotations/{$q->id}/pdf", "/jobs/{$job->id}/packing/pdf", "/lrs/{$job->lrs()->first()->id}/pdf", "/invoices/{$invoice->id}/pdf", "/payments/{$lead->payments()->first()->id}/pdf"] as $url) {
            $this->assertStringStartsWith('%PDF', $this->get($url)->assertOk()->getContent());
        }
        foreach (["/jobs/{$job->id}", "/quotations/{$q->id}", "/invoices/{$invoice->id}"] as $url) {
            $this->get($url)->assertOk();
        }
        $this->post("/jobs/{$job->id}/status", ['status' => 'cancelled'])->assertSessionHas('error');
        $this->post("/jobs/{$job->id}/status", ['status' => 'delivered']);
        $this->assertSame('won', $lead->fresh()->stage->kind);
        $this->delete("/leads/{$lead->id}")->assertSessionHas('error');
    }

    public function test_survey_volume_and_rate_calculator(): void
    {
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/surveys", ['mode' => 'visit']);
        $survey = $lead->surveys()->first();
        $this->put("/surveys/{$survey->id}", ['mode' => 'visit', 'status' => 'done', 'items' => [['room' => 'Bedroom', 'name' => 'Bed', 'qty' => 2, 'cft' => 70.5]]])->assertSessionHasNoErrors();
        $this->assertSame(141.0, $survey->fresh()->total_cft);
        $in = ['cft' => 100, 'km' => 50, 'stair_floors' => 2, 'cars' => 0, 'bikes' => 1, 'declared_value' => 100000];
        $this->postJson('/quotations/calculate', $in)->assertJsonPath('lines', []);
        $this->put('/settings/options', ['rates' => ['base_charge' => 1000, 'included_km' => 20, 'per_km' => 10, 'transport_per_cft' => 2, 'packing_per_cft' => 0, 'loading_per_cft' => 0, 'unloading_per_cft' => 0, 'floor_per_cft' => 1, 'car' => 0, 'bike' => 500, 'insurance_percent' => 1]])->assertSessionHasNoErrors();
        $this->assertSame([150000, 20000, 50000, 100000], array_column($this->postJson('/quotations/calculate', $in)->json('lines'), 'rate_paise'));
    }
}
