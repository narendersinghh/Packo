<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Connection;
use App\Models\HookEvent;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\StoredGoods;
use App\Services\LeadCapture;
use App\Services\Leads;
use App\Services\PayLinks;
use App\Services\StorageBilling;
use App\Support\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Problems found by trying to break the parts that were joined from separate branches. */
class HostileReviewTest extends TestCase
{
    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => str_ends_with($r->url(), '/v1/payment_links')
            ? Http::response(['id' => 'plink_'.++$this->made, 'order_id' => "order_{$this->made}", 'short_url' => "https://rzp.io/i/{$this->made}"])
            : Http::response(['items' => [], 'status' => 'cancelled', 'error' => ['message' => 'inside']]));
    }

    private function razorpay(): Connection
    {
        return Connection::create(['provider' => 'razorpay', 'active' => true, 'config' => ['mode' => 'live', 'key_id' => 'rzp_live_abc', 'key_secret' => 'x', 'webhook_secret' => 'y']]);
    }

    public function test_an_id_that_is_an_address_never_makes_the_server_call_it(): void
    {
        $ids = ['http://169.254.169.254/latest', 'https://inside.example', '//inside.example', '../me', '111?fields=x', '111#'];
        foreach ($ids as $id) {
            $this->post('/connections/whats-app', ['active' => true, 'config' => ['token' => 'tok', 'phone_id' => $id, 'business_id' => $id, 'app_secret' => 'shh', 'verify_token' => 'w']])->assertSessionHas('error');
            $this->post('/campaigns/templates/sync');
        }
        Connection::for('whats-app')->update(['config' => ['token' => 'tok', 'phone_id' => '111', 'business_id' => '222', 'app_secret' => 'shh', 'verify_token' => 'w']]);
        // Whoever knows the app secret can sign a call, so the id of a file is not to be trusted either.
        $c = Connection::for('whats-app');
        foreach ($ids as $i => $id) {
            $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '222', 'changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => '111'], 'contacts' => [['wa_id' => '919000000001']],
                'messages' => [['from' => '919000000001', 'id' => "wamid.{$i}", 'timestamp' => (string) now()->timestamp, 'type' => 'image', 'image' => ['id' => $id, 'mime_type' => 'image/jpeg']]]]]]]]]);
            $this->call('POST', parse_url($c->hookUrl(), PHP_URL_PATH), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'shh')], content: $body)->assertOk();
        }
        $bad = Http::recorded(fn (Request $r) => ! preg_match('~^https://graph\.facebook\.com/v27\.0/(111|222)(/[a-z_]+)?\?~', $r->url()));
        $this->assertSame([], $bad->map(fn ($pair) => $pair[0]->url())->all());
    }

    public function test_no_advance_is_asked_for_a_cancelled_job(): void
    {
        $this->razorpay();
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document(['advance_paise' => 200000]))->assertSessionHasNoErrors();
        $quotation = $lead->quotations()->sole();
        $this->post("/quotations/{$quotation->id}/accept");
        $this->assertSame(200000, PayLinks::due($quotation->fresh())[0]);
        $link = PayLinks::create($lead, 200000, null, $quotation->fresh());

        $this->post("/jobs/{$lead->moves()->value('id')}/status", ['status' => 'cancelled'])->assertSessionHasNoErrors();
        $this->assertSame([0, null], PayLinks::due($quotation->fresh()));
        $this->assertSame('cancelled', $link->fresh()->status);

        // Booked again without a new quotation: the advance counts again.
        $this->post("/leads/{$lead->id}/jobs");
        $this->assertSame(200000, PayLinks::due($quotation->fresh())[0]);
    }

    public function test_storage_is_billed_by_the_branch_of_the_job(): void
    {
        $this->post('/branches', ['name' => 'Delhi', 'address' => 'Delhi office road', 'state_code' => '07', 'gstin' => '07AAAAA0000A1Z3', 'invoice_prefix' => 'DEL', 'credit_note_prefix' => 'DELC'])->assertSessionHasNoErrors();
        $branch = Branch::sole();
        $lead = $this->lead(['branch_id' => $branch->id, 'pickup_state' => null]);
        $this->post("/leads/{$lead->id}/jobs");
        $move = $lead->moves()->sole();
        $this->assertSame($branch->id, $move->branch_id);
        $this->post("/jobs/{$move->id}/stored-goods", ['location' => 'Rack 4', 'packages' => 20, 'started_on' => today()->toDateString(), 'first_bill_on' => today()->toDateString(), 'monthly_paise' => 300000])->assertSessionHasNoErrors();
        StorageBilling::run();
        $invoice = Invoice::sole();
        $this->assertSame([$branch->id, '07'], [$invoice->branch_id, $invoice->place_of_supply]);
    }

    public function test_an_event_that_was_saved_but_never_handled_is_picked_up(): void
    {
        $c = Connection::create(['provider' => 'google-ads', 'active' => true, 'config' => ['key' => 'k']]);
        // The program stopped after saving the event and before queueing its work. Google sends it again, which is taken for a repeat.
        $event = fn (string $id) => HookEvent::create(['connection_id' => $c->id, 'event_id' => $id, 'payload' => ['lead_id' => $id, 'google_key' => 'k', 'user_column_data' => [['column_id' => 'FULL_NAME', 'string_value' => 'Ravi'], ['column_id' => 'PHONE_NUMBER', 'string_value' => '+919876500001']]]]);
        $event('old')->forceFill(['created_at' => now()->subHour()])->saveQuietly();
        $new = $event('new');
        $this->artisan('schedule:test', ['--name' => 'lost-events'])->assertSuccessful();
        $this->on($this->admin);
        $this->assertSame(['done', 'new'], [HookEvent::where('event_id', 'old')->value('status'), $new->fresh()->status ?? 'new']);
        $this->assertSame('9876500001', Lead::sole()->phone);
    }

    public function test_a_stranger_who_knows_the_phone_number_cannot_redirect_the_papers(): void
    {
        $lead = $this->lead(['email' => null, 'drop_city' => null]);
        LeadCapture::take('website', ['external_id' => 'a', 'phone' => '9000000001', 'email' => 'stranger@bad.example', 'drop_city' => 'Delhi']);
        $this->assertSame([null, 'Delhi'], [$lead->fresh()->email, $lead->fresh()->drop_city]);
        // Staff see it and can enter it after asking the customer.
        $this->assertStringContainsString('stranger@bad.example', $lead->activities()->where('type', 'enquiry')->value('body'));

        $lead->update(['email' => 'asha@home.example']);
        Leads::moveTo($lead->fresh('stage'), Leads::stage('lost'), LostReason::first()->id);
        LeadCapture::take('website', ['external_id' => 'b', 'phone' => '9000000001', 'email' => 'stranger@bad.example']);
        $this->assertSame('asha@home.example', $lead->fresh()->email);
    }

    public function test_the_company_cannot_take_the_number_series_of_a_branch(): void
    {
        $this->post('/branches', ['name' => 'Delhi', 'address' => 'Delhi office road', 'state_code' => '07', 'gstin' => '07AAAAA0000A1Z3', 'invoice_prefix' => 'DEL', 'credit_note_prefix' => 'DELC'])->assertSessionHasNoErrors();
        $this->put('/settings/options', ['invoice_prefix' => 'DEL'])->assertSessionHasErrors('invoice_prefix');
        $this->put('/settings/options', ['credit_note_prefix' => 'DELC'])->assertSessionHasErrors('credit_note_prefix');
        $this->put('/settings/options', ['invoice_prefix' => 'HO'])->assertSessionHasNoErrors();
    }

    public function test_a_draft_with_the_tax_of_the_old_state_of_the_company_is_not_issued(): void
    {
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document());
        $this->post('/quotations/'.$lead->quotations()->value('id').'/accept');
        $this->post("/leads/{$lead->id}/invoices");
        $invoice = $lead->invoices()->sole();
        app(Tenant::class)->company()->update(['state_code' => '07', 'gstin' => '07AAAAA0000A1Z3']);
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasErrors('status');
        $this->assertSame('draft', $invoice->fresh()->status);
    }

    public function test_a_lower_storage_price_does_not_reach_months_that_already_started(): void
    {
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/jobs");
        $goods = StoredGoods::create(['lead_id' => $lead->id, 'move_id' => $lead->moves()->value('id'), 'location' => 'Rack', 'packages' => 10, 'packages_left' => 10, 'started_on' => today()->subDays(3), 'first_bill_on' => today()->subDays(3), 'next_bill_on' => today()->subDays(3), 'monthly_paise' => 300000]);
        $this->post("/stored-goods/{$goods->id}/release", ['packages' => 5, 'released_on' => today()->toDateString(), 'released_to' => 'Asha', 'monthly_paise' => 100000])->assertSessionHasNoErrors();
        StorageBilling::run();
        $this->assertSame([300000, 100000], [Invoice::sole()->total_paise, $goods->fresh()->monthly_paise]);
    }
}
