<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\JobWorker;
use App\Models\MaterialEntry;
use App\Models\MaterialItem;
use App\Models\Move;
use App\Models\Task;
use App\Models\TripAdvance;
use App\Models\TripExpense;
use App\Models\TripSettlement;
use App\Models\Vendor;
use App\Models\VendorCharge;
use App\Models\VendorPayment;
use App\Models\Worker;
use App\Services\JobClaims;
use App\Services\Profit;
use App\Services\TripMoney;
use App\Services\VendorAccounts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OperationsMoneyTest extends TestCase
{
    private Move $job;

    private Worker $driver;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $lead = $this->lead();
        // 10,000 rupees without GST, 11,800 with it.
        $this->post("/leads/{$lead->id}/quotations", $this->document())->assertSessionHasNoErrors();
        $this->post('/quotations/'.$lead->quotations()->value('id').'/accept', ['name' => 'Asha Nair'])->assertSessionHasNoErrors();
        $this->job = $lead->moves()->sole();
        $this->job->update(['loading_date' => today(), 'delivery_date' => today()->addDays(2)]);
        $this->driver = Worker::create(['name' => 'Mohan', 'role' => 'driver', 'day_rate_paise' => 80000]);
        $this->vendor = Vendor::create(['name' => 'Fast Carriers', 'kind' => 'transporter']);
    }

    private function expense(array $data = []): array
    {
        return ['kind' => 'diesel', 'amount_paise' => 100000, 'mode' => 'cash', 'spent_on' => today()->toDateString(), ...$data];
    }

    private function profit(): array
    {
        return Profit::of(Move::whereKey($this->job->id))[$this->job->id];
    }

    public function test_expenses_above_the_set_amount_wait_for_a_manager(): void
    {
        $url = "/jobs/{$this->job->id}/expenses";
        $this->put('/expenses/limit', ['limit_paise' => 150000])->assertSessionHasNoErrors();
        $this->on($this->sales);
        $this->put('/expenses/limit', ['limit_paise' => 1])->assertForbidden();
        $this->post($url, $this->expense())->assertSessionHasNoErrors();
        $this->post($url, $this->expense(['amount_paise' => 150001, 'kind' => 'toll']))->assertSessionHasNoErrors();
        $this->assertSame(['approved', 'pending'], TripExpense::orderBy('id')->pluck('status')->all());
        $waiting = TripExpense::latest('id')->first();
        $this->assertSame(100000, $this->profit()['expenses']);
        $asked = Task::where('title', 'like', 'Approve expense%')->sole();
        $this->assertSame($this->admin->id, $asked->assignee_id);
        $this->post("/expenses/{$waiting->id}/decide", ['approve' => true])->assertForbidden();
        $this->post($url, $this->expense(['kind' => 'vendor', 'vendor_id' => $this->vendor->id]))->assertSessionHasErrors('kind');

        $this->on($this->admin)->post("/expenses/{$waiting->id}/decide", ['approve' => false])->assertSessionHasErrors('note');
        $this->post("/expenses/{$waiting->id}/decide", ['approve' => true])->assertSessionHasNoErrors();
        $this->post("/expenses/{$waiting->id}/decide", ['approve' => false, 'note' => 'x'])->assertSessionHasErrors('expense');
        $this->assertSame([250001, 'done'], [$this->profit()['expenses'], $asked->fresh()->status]);
        $this->on($this->sales)->post("/expenses/{$waiting->id}/cancel")->assertForbidden();
        $this->on($this->admin)->post("/expenses/{$waiting->id}/cancel")->assertSessionHasNoErrors();
        $this->assertSame(100000, $this->profit()['expenses']);
    }

    public function test_a_button_pressed_twice_saves_money_once(): void
    {
        Storage::fake('local');
        for ($i = 0; $i < 2; $i++) {
            $this->post("/jobs/{$this->job->id}/expenses", $this->expense(['request_key' => 'aaa-1', 'file' => UploadedFile::fake()->image('bill.jpg')]))->assertSessionHasNoErrors();
            $this->post("/jobs/{$this->job->id}/advances", ['worker_id' => $this->driver->id, 'amount_paise' => 500000, 'mode' => 'cash', 'given_on' => today()->toDateString(), 'request_key' => 'aaa-2'])->assertSessionHasNoErrors();
            $this->post("/vendors/{$this->vendor->id}/charges", ['move_id' => $this->job->id, 'description' => 'Truck', 'amount_paise' => 300000, 'charged_on' => today()->toDateString(), 'request_key' => 'aaa-3'])->assertSessionHasNoErrors();
            $this->post("/vendors/{$this->vendor->id}/payments", ['move_id' => $this->job->id, 'amount_paise' => 200000, 'mode' => 'upi', 'paid_on' => today()->toDateString(), 'request_key' => 'aaa-4'])->assertSessionHasNoErrors();
        }
        $this->assertSame([1, 1, 1, 1], [TripExpense::count(), TripAdvance::count(), VendorCharge::count(), VendorPayment::count()]);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->get('/expenses/'.TripExpense::value('id').'/bill')->assertOk();
        $this->on($this->user('sales', 'second@first.test'))->get('/expenses/'.TripExpense::value('id').'/bill')->assertForbidden();
    }

    public function test_driver_advance_is_settled_against_what_was_spent(): void
    {
        $this->post("/jobs/{$this->job->id}/advances", ['worker_id' => $this->driver->id, 'amount_paise' => 500000, 'mode' => 'cash', 'given_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->post("/jobs/{$this->job->id}/expenses", $this->expense(['worker_id' => $this->driver->id, 'amount_paise' => 320000]))->assertSessionHasNoErrors();
        $this->on($this->sales)->post("/jobs/{$this->job->id}/expenses", $this->expense(['worker_id' => $this->driver->id, 'amount_paise' => 210000]))->assertSessionHasNoErrors();
        $form = ['worker_id' => $this->driver->id, 'balance_paise' => 180000, 'mode' => 'cash', 'settled_on' => today()->toDateString()];
        $this->post("/jobs/{$this->job->id}/settlements", $form)->assertForbidden();
        $this->on($this->admin)->post("/jobs/{$this->job->id}/settlements", $form)->assertSessionHasErrors('worker_id');
        $this->post('/expenses/'.TripExpense::where('status', 'pending')->value('id').'/decide', ['approve' => true]);
        $this->post("/jobs/{$this->job->id}/settlements", $form)->assertSessionHasErrors('worker_id');
        $this->post("/jobs/{$this->job->id}/settlements", [...$form, 'balance_paise' => -30000])->assertSessionHasNoErrors();
        $this->post("/jobs/{$this->job->id}/settlements", [...$form, 'balance_paise' => -30000])->assertSessionHasErrors('worker_id');
        $this->assertSame([], TripMoney::balances($this->job));
        $expense = TripExpense::first();
        $this->post("/expenses/{$expense->id}/cancel")->assertStatus(409);
        $this->delete('/settlements/'.TripSettlement::value('id'))->assertSessionHasNoErrors();
        $this->assertSame(-30000, TripMoney::balances($this->job)[0]['balance']);
        // The advance itself is not a cost. Only what was spent is.
        $this->assertSame(530000, $this->profit()['cost']);
    }

    public function test_vendor_balance_counts_every_way_of_paying_once(): void
    {
        $pay = fn (int $amount, ?int $job) => $this->post("/vendors/{$this->vendor->id}/payments", ['move_id' => $job, 'amount_paise' => $amount, 'mode' => 'bank', 'paid_on' => today()->toDateString()]);
        $this->post("/vendors/{$this->vendor->id}/charges", ['move_id' => $this->job->id, 'description' => 'Truck', 'amount_paise' => 420000, 'tax_paise' => 20000, 'charged_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->post("/jobs/{$this->job->id}/expenses", $this->expense(['kind' => 'vendor', 'vendor_id' => $this->vendor->id, 'amount_paise' => 100000]))->assertSessionHasNoErrors();
        $pay(320001, $this->job->id)->assertSessionHasErrors('amount_paise');
        $pay(320000, $this->job->id)->assertSessionHasNoErrors();
        $this->assertSame(['owed' => 420000, 'paid' => 420000, 'left' => 0], VendorAccounts::totals('vendor_id')[$this->vendor->id]);
        // The bill without the GST that is claimed back, and the driver's payment is not a second cost.
        $this->assertSame([400000, 0], [$this->profit()['vendor'], $this->profit()['expenses']]);
        // More than agreed was paid on the way: the job cost that much more.
        $this->post("/jobs/{$this->job->id}/expenses", $this->expense(['kind' => 'vendor', 'vendor_id' => $this->vendor->id, 'amount_paise' => 50000]))->assertSessionHasNoErrors();
        $this->assertSame(450000, $this->profit()['vendor']);
        $this->get("/vendors/{$this->vendor->id}")->assertInertia(fn ($p) => $p->has('entries.data', 4)->where('jobs.0.left', -50000));
        $this->post('/vendor-payments/'.VendorPayment::value('id').'/cancel', ['reason' => 'Wrong vendor'])->assertSessionHasNoErrors();
        $this->post('/vendor-payments/'.VendorPayment::value('id').'/cancel', ['reason' => 'Again'])->assertSessionHasErrors('reason');
        $this->assertSame(270000, VendorAccounts::left($this->vendor->id, $this->job->id));
        $this->delete("/vendors/{$this->vendor->id}")->assertStatus(409);
    }

    public function test_material_cost_reaches_the_job_once(): void
    {
        $this->post('/materials', ['name' => 'Carton, large', 'unit' => 'pieces', 'low_stock' => 20])->assertSessionHasNoErrors();
        $item = MaterialItem::sole();
        $buy = fn (float $qty, int $cost, array $more = []) => $this->post("/materials/{$item->id}/purchases", ['qty' => $qty, 'cost_paise' => $cost, 'entry_date' => today()->toDateString(), ...$more])->assertSessionHasNoErrors();
        $buy(50, 200000);
        $buy(50, 300001, ['vendor_id' => $this->vendor->id, 'owed' => true]);
        // Buying is a debt to the vendor, not a cost of any job.
        $this->assertSame(300001, VendorAccounts::totals('vendor_id')[$this->vendor->id]['left']);
        $this->assertSame(0, $this->profit()['cost']);

        $take = fn (string $kind, float $qty, ?string $key = null) => $this->post("/jobs/{$this->job->id}/materials", ['kind' => $kind, 'lines' => [['item_id' => $item->id, 'qty' => $qty]], 'entry_date' => today()->toDateString(), 'request_key' => $key]);
        $this->on($this->sales);
        $take('issue', 101)->assertSessionHasErrors('lines');
        $take('issue', 85, 'k1')->assertSessionHasNoErrors();
        $take('issue', 85, 'k1')->assertSessionHasNoErrors();
        $this->assertSame(15.0, $item->fresh()->stock_qty);
        $this->assertSame(1, Task::where('title', 'like', 'Buy Carton%')->count());
        $this->assertStringNotContainsString('stock_value', $this->get("/jobs/{$this->job->id}")->getContent());
        $this->assertSame(425001, $this->profit()['material']);
        $take('return', 86)->assertSessionHasErrors('lines');
        $take('return', 25)->assertSessionHasNoErrors();
        $this->assertSame(300001, $this->profit()['material']);
        $take('issue', 40)->assertSessionHasNoErrors();
        // Every paisa that was paid is on the job, and none is left in the empty store.
        $this->assertSame([0.0, 0, 500001], [$item->fresh()->stock_qty, $item->fresh()->stock_value_paise, $this->profit()['material']]);

        $this->on($this->admin);
        $buy(10, 50000);
        $this->post("/materials/{$item->id}/count", ['qty' => 8, 'notes' => 'Two torn'])->assertSessionHasNoErrors();
        $this->assertSame([8.0, 40000], [$item->fresh()->stock_qty, $item->fresh()->stock_value_paise]);
        $bought = MaterialEntry::where('kind', 'purchase')->latest('id')->value('id');
        $this->post("/materials/entries/{$bought}/cancel", ['reason' => 'x'])->assertSessionHasErrors('reason');
        $this->get("/materials/{$item->id}")->assertOk();
        $this->on($this->sales)->get("/materials/{$item->id}")->assertForbidden();
    }

    public function test_job_profit_uses_the_quotation_until_there_is_an_invoice(): void
    {
        JobWorker::create(['move_id' => $this->job->id, 'worker_id' => $this->driver->id, 'from_date' => today(), 'to_date' => today()->addDays(2), 'days' => 2.5, 'day_rate_paise' => 80000]);
        $this->post("/jobs/{$this->job->id}/expenses", $this->expense());
        $p = $this->profit();
        $this->assertSame(['quoted', 1000000, 200000, 300000, 700000, 70.0], [$p['basis'], $p['income'], $p['labour'], $p['cost'], $p['profit'], $p['margin']]);

        // An agreed damage claim is a cost of the job; one that is only reported is not.
        $claim = JobClaims::report($this->job, ['items' => [['name' => 'Fridge', 'problem' => 'damaged']]], 'staff', 'Office');
        $this->assertSame(700000, $this->profit()['profit']);
        $claim->update(['status' => 'approved', 'settled_paise' => 100000]);
        $this->assertSame([100000, 600000], [$this->profit()['claims'], $this->profit()['profit']]);
        $claim->delete();

        $lead = $this->job->lead;
        $this->post("/leads/{$lead->id}/invoices");
        $invoice = Invoice::sole();
        $this->put("/invoices/{$invoice->id}", $this->document(['lines' => [['description' => 'Transport', 'qty' => 1, 'rate_paise' => 1200000, 'tax_rule_id' => $this->rule()->id]]]))->assertSessionHasNoErrors();
        $this->assertSame('quoted', $this->profit()['basis']);
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame(['invoiced', 1200000], [$this->profit()['basis'], $this->profit()['income']]);
        $this->post("/invoices/{$invoice->id}/credit");
        $note = Invoice::where('type', 'credit_note')->sole();
        $this->post("/invoices/{$note->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame([0, -300000, null], [$this->profit()['income'], $this->profit()['profit'], $this->profit()['margin']]);

        $this->get('/profit')->assertInertia(fn ($page) => $page->component('Operations/Profit', false)->has('months', 12)->where('months.0.cost', 300000)->where('jobs.data.0.profit', -300000));
        $this->get('/profit?month='.today()->subMonths(30)->format('Y-m'))->assertOk();
        $this->get('/profit?month='.today()->addMonths(3)->format('Y-m'))->assertOk();
        $this->on($this->sales);
        $this->get('/profit')->assertForbidden();
        $this->get("/jobs/{$this->job->id}")->assertInertia(fn ($page) => $page->where('extras.JobProfit', null)->where('extras.JobVendors', null));
    }

    public function test_a_storage_invoice_does_not_replace_the_price_of_the_move(): void
    {
        $lead = $this->job->lead;
        $line = fn (int $paise) => $this->document(['lines' => [['description' => 'Storage', 'qty' => 1, 'rate_paise' => $paise, 'tax_rule_id' => $this->rule()->id]]]);
        $storage = Invoice::create(['lead_id' => $lead->id, 'move_id' => $this->job->id, 'issue_date' => today(), 'customer_name' => 'Asha Nair', 'place_of_supply' => '07']);
        $this->put("/invoices/{$storage->id}", $line(150050))->assertSessionHasNoErrors();
        $this->post("/invoices/{$storage->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame(['both', 1150050], [$this->profit()['basis'], $this->profit()['income']]);

        // Once the move itself is invoiced, the quotation does not count any more.
        $this->post("/leads/{$lead->id}/invoices");
        $move = Invoice::latest('id')->first();
        $this->assertSame($this->job->quotation_id, $move->quotation_id);
        $this->post("/invoices/{$move->id}/issue")->assertSessionHasNoErrors();
        $this->assertSame(['invoiced', 1150050], [$this->profit()['basis'], $this->profit()['income']]);
    }

    public function test_money_of_another_company_is_out_of_reach(): void
    {
        $this->post("/jobs/{$this->job->id}/expenses", $this->expense());
        $this->post('/materials', ['name' => 'Tape', 'unit' => 'rolls', 'low_stock' => 0]);
        [$expense, $item] = [TripExpense::value('id'), MaterialItem::value('id')];
        $this->on($this->company('Second Movers', 'admin@second.test'));
        foreach (["/expenses/{$expense}/bill", "/materials/{$item}", "/vendors/{$this->vendor->id}"] as $url) {
            $this->get($url)->assertNotFound();
        }
        $this->post("/expenses/{$expense}/cancel")->assertNotFound();
        $this->post("/jobs/{$this->job->id}/expenses", $this->expense())->assertNotFound();
        $this->post("/vendors/{$this->vendor->id}/payments", [])->assertNotFound();
        $this->get('/expenses')->assertInertia(fn ($p) => $p->has('expenses.data', 0));
        $this->get('/profit')->assertInertia(fn ($p) => $p->where('months.0.income', 0));
        $this->get('/materials')->assertInertia(fn ($p) => $p->where('empty', true));
    }
}
