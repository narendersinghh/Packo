<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Lead;
use App\Support\Tenant;
use Tests\TestCase;

class BranchTest extends TestCase
{
    /** The company is in Haryana (06). */
    private function branch(string $name, string $state, array $more = []): Branch
    {
        $this->post('/branches', ['name' => $name, 'address' => "{$name} office road", 'state_code' => $state, ...$more])->assertSessionHasNoErrors();

        return Branch::where('name', $name)->first();
    }

    private function delhi(): Branch
    {
        return $this->branch('Delhi', '07', ['gstin' => '07AAAAA0000A1Z3', 'invoice_prefix' => 'DEL', 'credit_note_prefix' => 'DELC']);
    }

    private function draft(Lead $lead, array $document = []): Invoice
    {
        $this->post("/leads/{$lead->id}/quotations", $this->document($document))->assertSessionHasNoErrors();
        $this->post("/quotations/{$lead->quotations()->latest('id')->value('id')}/accept")->assertSessionHasNoErrors();
        $this->post("/leads/{$lead->id}/invoices");

        return $lead->invoices()->latest('id')->first();
    }

    private function tax(Invoice $i): array
    {
        return [$i->cgst_paise, $i->sgst_paise, $i->igst_paise];
    }

    public function test_the_state_of_the_branch_decides_the_tax(): void
    {
        $delhi = $this->delhi();
        $lead = $this->lead();
        // Goods handed over in Haryana, billed from Delhi: another state. Billed from the main office: the same state.
        $invoice = $this->draft($lead, ['branch_id' => $delhi->id, 'place_of_supply' => '06']);
        $this->assertSame($delhi->id, $invoice->branch_id);
        $this->assertSame([0, 0, 180000], $this->tax($invoice));
        $edit = ['issue_date' => today()->toDateString(), 'customer_name' => 'Asha', 'place_of_supply' => '07', 'discount_paise' => 0, 'lines' => $this->document()['lines']];
        $this->put("/invoices/{$invoice->id}", [...$edit, 'branch_id' => $delhi->id])->assertSessionHasNoErrors();
        $this->assertSame([90000, 90000, 0], $this->tax($invoice->refresh()));
        $this->put("/invoices/{$invoice->id}", [...$edit, 'branch_id' => null]);
        $this->assertSame([0, 0, 180000], $this->tax($invoice->refresh()));
    }

    public function test_each_series_is_unbroken_and_an_issued_invoice_never_changes(): void
    {
        $delhi = $this->delhi();
        $numbers = [];
        foreach ([$delhi->id, null, $delhi->id, null] as $i => $branch) {
            $invoice = $this->draft($this->lead(['phone' => "900000010{$i}"]), ['branch_id' => $branch]);
            $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
            $numbers[] = preg_replace('~/.*/~', '/', $invoice->fresh()->number);
        }
        $this->assertSame(['DEL/0001', 'INV/0001', 'DEL/0002', 'INV/0002'], $numbers);
        $this->assertLessThanOrEqual(16, strlen(Invoice::where('number', 'like', 'DEL/%')->value('number')));

        $invoice = Invoice::where('number', 'like', 'DEL/%')->first();
        $this->assertSame('07AAAAA0000A1Z3', $invoice->issuer()['gstin']);
        $this->post('/branches', ['id' => $delhi->id, 'name' => 'Delhi', 'address' => 'New place', 'state_code' => '08', 'gstin' => '08AAAAA0000A1Z1', 'invoice_prefix' => 'DEL', 'credit_note_prefix' => 'DELC'])->assertSessionHasNoErrors();
        $this->assertSame('Delhi office road', $invoice->fresh()->issuer()['address']);
        $this->assertStringContainsString('07AAAAA0000A1Z3', view('pdf.invoice', ['doc' => $invoice->fresh(['lines', 'move']), 'company' => app(Tenant::class)->company(), 'logo' => null])->render());
        $this->assertStringStartsWith('%PDF', $this->get("/invoices/{$invoice->id}/pdf")->getContent());

        // The credit note reverses the original, with its tax and its seller, in the series of the branch.
        $this->post("/invoices/{$invoice->id}/credit");
        $note = Invoice::where('type', 'credit_note')->first();
        $this->put("/invoices/{$note->id}", ['issue_date' => today()->toDateString(), 'customer_name' => 'X', 'place_of_supply' => '08', 'branch_id' => null, 'discount_paise' => 0, 'lines' => $this->document()['lines']])->assertSessionHasNoErrors();
        $this->post("/invoices/{$note->id}/issue")->assertSessionHasNoErrors();
        $note->refresh();
        $this->assertStringStartsWith('DELC/', $note->number);
        $this->assertSame([$this->tax($invoice), '07AAAAA0000A1Z3'], [$this->tax($note), $note->issuer()['gstin']]);
    }

    public function test_a_branch_in_another_state_needs_its_gstin_and_own_numbers(): void
    {
        $base = ['name' => 'Delhi', 'address' => 'Road', 'state_code' => '07'];
        $this->post('/branches', [...$base, 'gstin' => '06AAAAA0000A1Z5', 'invoice_prefix' => 'DEL', 'credit_note_prefix' => 'DELC'])->assertSessionHasErrors('gstin');
        $this->post('/branches', [...$base, 'gstin' => '07AAAAA0000A1Z3'])->assertSessionHasErrors('invoice_prefix');
        $this->post('/branches', [...$base, 'invoice_prefix' => 'INV', 'credit_note_prefix' => 'DELC'])->assertSessionHasErrors('invoice_prefix');
        $this->post('/branches', [...$base, 'invoice_prefix' => 'DEL'])->assertSessionHasErrors('credit_note_prefix');
        $branch = $this->branch('Delhi', '07');
        $invoice = $this->draft($this->lead(), ['branch_id' => $branch->id]);
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasErrors('status');
        // In the same state the company GSTIN is used, with the address of the branch.
        $near = $this->branch('Faridabad', '06');
        $invoice->update(['branch_id' => $near->id]);
        $invoice->setLines($invoice->lines->map->only('description', 'qty', 'unit', 'rate_paise', 'tax_rule_id', 'sac', 'tax_mode', 'tax_rate', 'tax_note')->all(), 0);
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame(['06AAAAA0000A1Z5', 'Faridabad office road'], [$invoice->fresh()->issuer()['gstin'], $invoice->fresh()->issuer()['address']]);
        $this->delete("/branches/{$near->id}")->assertStatus(409);
    }

    public function test_leads_and_jobs_follow_the_branch_of_their_owner_and_lists_can_be_filtered(): void
    {
        $before = $this->lead(['phone' => '9000000009']);
        $this->assertNull($before->branch_id);
        $delhi = $this->delhi();
        $this->post("/branches/people/{$this->sales->id}", ['branch_id' => $delhi->id])->assertSessionHasNoErrors();
        $lead = $this->lead();
        $this->assertSame($delhi->id, $lead->branch_id);
        $this->post("/leads/{$lead->id}/jobs");
        $this->assertSame($delhi->id, $lead->moves()->value('branch_id'));
        foreach (['/leads', '/jobs', '/invoices', '/money-reports', '/money-reports?tab=revenue'] as $url) {
            $this->get($url.(str_contains($url, '?') ? '&' : '?')."branch={$delhi->id}")->assertOk();
        }
        $this->get("/leads?branch={$delhi->id}")->assertInertia(fn ($p) => $p->where('leads.total', 1));
        $this->on($this->sales)->post("/leads/{$lead->id}/branch", ['branch_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($lead->moves()->value('branch_id'));
    }

    public function test_without_branches_nothing_changes(): void
    {
        $lead = $this->lead();
        $invoice = $this->draft($lead);
        $this->assertSame([90000, 90000, 0], $this->tax($invoice));
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        // An issued invoice keeps the details of its day, also without branches.
        $was = $invoice->fresh()->issuer();
        app(\App\Support\Tenant::class)->company()->update(['address' => 'A new office']);
        $this->assertSame($was['address'], $invoice->fresh()->issuer()['address']);
        $this->assertSame('06AAAAA0000A1Z5', $invoice->fresh()->issuer()['gstin']);
        $this->get("/leads/{$lead->id}")->assertInertia(fn ($p) => $p->where('extras.Branch', null)->where('lookups.branches', []));
    }

    public function test_only_admins_and_only_the_own_company(): void
    {
        $delhi = $this->delhi();
        $this->get('/branches')->assertOk();
        $this->on($this->sales)->get('/branches')->assertForbidden();
        $this->post('/branches', ['name' => 'X'])->assertForbidden();
        $second = $this->company('Second Movers', 'admin@second.test');
        $this->on($second)->delete("/branches/{$delhi->id}")->assertNotFound();
        $lead = $this->lead(['owner_id' => $second->id]);
        $this->post("/leads/{$lead->id}/quotations", $this->document(['branch_id' => $delhi->id]))->assertSessionHasErrors('branch_id');
        $this->post("/leads/{$lead->id}/branch", ['branch_id' => $delhi->id])->assertSessionHasErrors('branch_id');
    }
}
