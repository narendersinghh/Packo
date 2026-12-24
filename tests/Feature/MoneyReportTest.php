<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\RateCard;
use Tests\TestCase;

class MoneyReportTest extends TestCase
{
    private function invoice(string $number, array $data): Invoice
    {
        static $n = 0;
        $lead = $this->lead(['phone' => '90000100'.str_pad((string) ++$n, 2, '0', STR_PAD_LEFT), 'owner_id' => $data['owner'] ?? $this->sales->id]);
        unset($data['owner']);

        return Invoice::create(['lead_id' => $lead->id, 'type' => 'invoice', 'status' => 'issued', 'number' => $number, 'issue_date' => today(), 'customer_name' => 'Asha', 'place_of_supply' => '06', 'total_paise' => 11800, 'balance_paise' => 11800, ...$data]);
    }

    public function test_ageing_groups_have_exact_edges(): void
    {
        foreach ([-1 => 1, 0 => 2, 30 => 4, 31 => 8, 60 => 16, 61 => 32, 90 => 64, 91 => 128] as $late => $amount) {
            $this->invoice("A{$late}", ['due_date' => today()->subDays($late), 'balance_paise' => $amount]);
        }
        $this->invoice('Paid', ['due_date' => today()->subDays(5), 'balance_paise' => 0]);
        $this->invoice('Draft', ['due_date' => today()->subDays(5), 'status' => 'draft', 'balance_paise' => 512]);
        $this->get('/money-reports')->assertInertia(fn ($p) => $p->where('data.totals', ['not_due' => 1, 'd0_30' => 6, 'd31_60' => 24, 'd61_90' => 96, 'd90_plus' => 128, 'total' => 255, 'invoices' => 8])->where('data.customers.total', 8));
        $csv = $this->get('/money-reports/export')->assertOk()->streamedContent();
        $this->assertStringContainsString(',30,"0 to 30"', $csv);
        $this->assertStringContainsString(',91,"Over 90"', $csv);
    }

    public function test_revenue_takes_credit_notes_off_in_their_own_month(): void
    {
        $this->travelTo('2026-12-15 12:00');
        $split = ['taxable_paise' => 10000, 'cgst_paise' => 900, 'sgst_paise' => 900];
        $first = $this->invoice('I1', ['issue_date' => '2026-11-30', ...$split]);
        $this->invoice('I2', ['issue_date' => '2026-12-01', 'taxable_paise' => 10000, 'igst_paise' => 1800]);
        $this->invoice('Old', ['issue_date' => '2026-03-31', ...$split]);
        Invoice::create([...$first->only('lead_id', 'customer_name', 'place_of_supply'), 'type' => 'credit_note', 'status' => 'issued', 'number' => 'C1', 'issue_date' => '2026-12-10', 'original_invoice_id' => $first->id, 'total_paise' => 5900, 'taxable_paise' => 5000, 'cgst_paise' => 450, 'sgst_paise' => 450]);
        $this->get('/money-reports?tab=revenue')->assertInertia(fn ($p) => $p->has('data.months', 12)->where('data.months.0.month', '2026-04')->where('data.months.0.total_paise', 0)
            ->where('data.months.7.total_paise', 11800)->where('data.months.7.cgst_paise', 900)
            ->where('data.months.8.billed', 11800)->where('data.months.8.credited', 5900)->where('data.months.8.total_paise', 5900)->where('data.months.8.cgst_paise', -450)->where('data.months.8.igst_paise', 1800));
        $csv = $this->get('/money-reports/export?tab=revenue')->streamedContent();
        $this->assertStringContainsString("2026-12,1,1,118.00,59.00,50.00,-4.50,-4.50,18.00,0.00,59.00\n", $csv);
        $this->assertStringContainsString('-59.00', $this->get('/money-reports/export?tab=revenue&documents=1')->streamedContent());
    }

    public function test_the_file_is_safe_to_open_and_people_see_only_their_leads(): void
    {
        $this->invoice('X1', ['customer_name' => '=HYPERLINK("http://bad.example")', 'due_date' => today()]);
        $this->invoice('X2', ['owner' => $this->admin->id, 'customer_phone' => '+919000000001', 'due_date' => today()]);
        $csv = $this->get('/money-reports/export')->streamedContent();
        $this->assertStringContainsString("\"'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+91", $csv);
        $this->on($this->sales)->get('/money-reports/export')->assertForbidden();
        $this->get('/money-reports')->assertInertia(fn ($p) => $p->where('data.totals.invoices', 1));
        $this->on($this->company('Second Movers', 'admin@second.test'))->get('/money-reports')->assertInertia(fn ($p) => $p->where('data.totals.invoices', 0));
    }

    public function test_a_wrong_rate_is_named_in_plain_words(): void
    {
        $this->post('/rate-cards', ['name' => 'Local', 'rates' => ['base_charge' => 99999999999], 'vehicles' => []])->assertSessionHasErrors(['rates.base_charge' => 'The "Base charge for every move" field must be between 0 and 9999999.']);
    }

    public function test_rate_cards_drive_the_calculator_and_say_what_has_no_price(): void
    {
        $in = ['cft' => 100, 'km' => 150, 'stair_floors' => 2, 'cars' => 0, 'bikes' => 1, 'declared_value' => 100000, 'workers' => 3, 'days' => 2, 'vehicle' => 0, 'trips' => 2];
        $this->get('/rate-cards')->assertOk()->assertInertia(fn ($p) => $p->where('cards', []));
        $this->postJson('/quotations/calculate', $in)->assertJsonPath('lines', []);
        $this->post('/rate-cards', ['name' => 'Local', 'rates' => ['packing_per_cft' => 2.5, 'floor_per_cft' => 1, 'labour_per_day' => 700, 'insurance_percent' => 1.5], 'vehicles' => [['name' => '14 ft truck', 'cft' => 500, 'charge' => 4000, 'included_km' => 50, 'per_km' => 20]]])->assertSessionHasNoErrors();
        $r = $this->postJson('/quotations/calculate', $in)->assertOk();
        $this->assertSame(['Vehicle: 14 ft truck (2 trips)' => 1200000, 'Packing material and packing' => 25000, 'Carrying by stairs (2 floors)' => 20000, 'Workers (3 for 2 days)' => 420000, 'Transit risk cover on declared value' => 150000], array_column($r->json('lines'), 'rate_paise', 'description'));
        $this->assertSame(['Loading', 'Unloading', 'Bike transport'], $r->json('missing'));

        $this->post('/rate-cards', ['name' => 'City to city', 'is_default' => true, 'rates' => ['transport_per_cft' => 30], 'vehicles' => []])->assertSessionHasNoErrors();
        $this->assertSame(['City to city'], RateCard::where('is_default', true)->pluck('name')->all());
        $this->assertSame(300000, $this->postJson('/quotations/calculate', ['vehicle' => null] + $in)->json('lines.0.rate_paise'));
        $id = RateCard::where('name', 'Local')->value('id');
        $lead = $this->lead();
        $this->on($this->sales)->get("/leads/{$lead->id}/quotations/new")->assertOk()->assertDontSee('labour_per_day');
        $this->get('/rate-cards')->assertForbidden();
        $this->on($this->company('Second Movers', 'admin@second.test'))->postJson('/quotations/calculate', [...$in, 'card_id' => $id])->assertNotFound();
    }
}
