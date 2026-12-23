<?php

namespace Tests\Feature;

use App\Models\ErrorLog;
use App\Models\Event;
use App\Models\SavedView;
use App\Models\Source;
use App\Models\Stage;
use App\Models\Survey;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Tries every address that names a record, as people who must not reach it. New addresses are tried by themselves, and one with an unknown kind of record fails until it is added here. */
class EveryRouteTest extends TestCase
{
    private array $ids;

    /** Other ids for addresses that start like this. */
    private array $others;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document())->assertSessionHasNoErrors();
        $quotation = $lead->quotations()->first();
        $this->post("/quotations/{$quotation->id}/accept");
        $move = $lead->moves()->first();
        $this->post("/jobs/{$move->id}/lrs", ['issue_date' => today()->toDateString(), 'consignor_name' => 'Asha', 'consignee_name' => 'Asha', 'origin' => 'Gurugram', 'destination' => 'Pune', 'vehicle_number' => 'HR55AB1234', 'packages' => 3,
            'goods_description' => 'Goods', 'gross_weight_kg' => 900, 'freight_terms' => 'paid', 'freight_paise' => 0, 'declared_value_paise' => 0, 'risk' => 'owner', 'tax_payable_by' => 'transporter'])->assertSessionHasNoErrors();
        $this->post("/leads/{$lead->id}/invoices");
        $this->post("/leads/{$lead->id}/payments", ['kind' => 'receipt', 'amount_paise' => 1000, 'mode' => 'cash', 'received_on' => today()->toDateString()]);
        $this->post("/leads/{$lead->id}/files", ['files' => [UploadedFile::fake()->image('a.jpg', 20, 20)]]);
        $this->ids = [
            'lead' => $lead->id, 'quotation' => $quotation->id, 'move' => $move->id, 'lr' => $move->lrs()->value('id'), 'invoice' => $lead->invoices()->value('id'), 'payment' => $lead->payments()->value('id'),
            'attachment' => $lead->attachments()->value('id'), 'survey' => Survey::create(['lead_id' => $lead->id])->id,
            'task' => Task::create(['lead_id' => $lead->id, 'assignee_id' => $this->sales->id, 'title' => 'T', 'due_at' => now()])->id,
            'event' => Event::create(['lead_id' => $lead->id, 'user_id' => $this->sales->id, 'title' => 'E', 'starts_at' => now(), 'ends_at' => now()])->id,
            'view' => SavedView::create(['user_id' => $this->sales->id, 'name' => 'V', 'filters' => []])->id,
            'user' => $this->sales->id,
        ];
        $this->moreRecords();
    }

    /** Records of the parts that were added later, each with the smallest details it can have. */
    private function moreRecords(): void
    {
        [$lead, $move, $me] = [$this->ids['lead'], $this->ids['move'], $this->sales->id];
        $on = ['lead_id' => $lead, 'move_id' => $move];
        $day = today()->toDateString();
        $photo = UploadedFile::fake()->image('a.jpg', 20, 20)->store('x', 'local');
        $id = fn (string $model, array $data) => ('App\\Models\\'.$model)::create($data)->id;

        $vendor = $id('Vendor', ['name' => 'Fast Carriers', 'kind' => 'transporter']);
        $vehicle = $id('Vehicle', ['number' => 'HR55AB1234', 'type' => 'Truck']);
        $id('VehicleDocument', ['vehicle_id' => $vehicle, 'kind' => 'rc', 'path' => $photo, 'mime' => 'image/jpeg']);
        $worker = $id('Worker', ['name' => 'Mohan', 'role' => 'driver']);
        $item = $id('MaterialItem', ['name' => 'Box', 'unit' => 'piece']);
        $money = ['move_id' => $move, 'amount_paise' => 1000, 'mode' => 'cash'];
        $report = $id('ConditionReport', ['move_id' => $move, 'kind' => 'car', 'model' => 'Swift']);
        $goods = $id('StoredGoods', [...$on, 'location' => 'Rack', 'packages' => 2, 'packages_left' => 2, 'started_on' => $day, 'monthly_paise' => 1000, 'first_bill_on' => $day]);
        $chat = $id('WaChat', ['phone' => '919000000001', 'lead_id' => $lead]);
        $message = $id('WaMessage', ['chat_id' => $chat, 'direction' => 'in', 'sender' => 'customer', 'type' => 'image', 'media_path' => $photo, 'media_mime' => 'image/jpeg']);
        $template = $id('WaTemplate', ['name' => 'offer', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => []]);
        $campaign = $id('WaCampaign', ['template_id' => $template, 'name' => 'C', 'filters' => []]);
        $automation = $id('Automation', ['name' => 'A', 'trigger' => 'lead_created', 'conditions' => [], 'steps' => [], 'stops' => []]);
        $link = $id('PayLink', ['lead_id' => $lead, 'reference' => 'r1', 'amount_paise' => 1000]);
        $online = $id('OnlinePayment', ['lead_id' => $lead, 'pay_link_id' => $link, 'provider_id' => 'pay_1', 'amount_paise' => 1000, 'status' => 'captured']);

        $this->ids += [
            'vendor' => $vendor, 'vehicle' => $vehicle, 'worker' => $worker, 'item' => $item, 'report' => $report, 'goods' => $goods, 'chat' => $chat, 'message' => $message, 'campaign' => $campaign, 'automation' => $automation,
            'charge' => $id('VendorCharge', ['vendor_id' => $vendor, 'move_id' => $move, 'description' => 'Hire', 'amount_paise' => 1000, 'charged_on' => $day]),
            'jobVehicle' => $id('JobVehicle', ['move_id' => $move, 'vehicle_id' => $vehicle, 'from_date' => $day, 'to_date' => $day]),
            'expense' => $id('TripExpense', [...$money, 'kind' => 'diesel', 'spent_on' => $day, 'status' => 'pending', 'path' => $photo, 'mime' => 'image/jpeg']),
            'advance' => $id('TripAdvance', [...$money, 'worker_id' => $worker, 'given_on' => $day]),
            'settlement' => $id('TripSettlement', ['move_id' => $move, 'worker_id' => $worker, 'advance_paise' => 0, 'expense_paise' => 0, 'balance_paise' => 0, 'settled_on' => $day]),
            'entry' => $id('MaterialEntry', ['material_item_id' => $item, 'kind' => 'purchase', 'qty' => 1, 'value_paise' => 100, 'entry_date' => $day]),
            'photo' => $id('JobPhoto', ['move_id' => $move, 'stage' => 'loading', 'source' => 'staff', 'path' => $photo, 'size' => 1]),
            'proof' => $id('DeliveryProof', ['move_id' => $move, 'receiver_name' => 'Asha', 'relation' => 'self', 'signed_at' => now()]),
            'cover' => $id('RiskCover', [...$on, 'kind' => 'fov', 'items' => [], 'declared_paise' => 1000, 'percent' => 1, 'charge_paise' => 10]),
            'claim' => $id('Claim', [...$on, 'number' => 'C1', 'source' => 'staff', 'items' => []]),
            'bill' => $id('StorageBill', ['stored_goods_id' => $goods, 'period_from' => $day, 'period_to' => $day, 'amount_paise' => 1000]),
            'link' => $id('MoveLink', ['move_id' => $move, 'kind' => 'crew', 'token_hash' => str_repeat('a', 64), 'expires_at' => now()->addDay()]),
            'reply' => $id('WaReply', ['title' => 'Hello', 'body' => 'Hello']),
            'recipient' => $id('WaRecipient', ['campaign_id' => $campaign, 'lead_id' => $lead, 'status' => 'failed']),
            'template' => $id('EmailTemplate', ['name' => 'T', 'subject' => 'S', 'body' => 'B']),
            'email' => $id('Email', ['lead_id' => $lead, 'to' => 'a@b.test', 'subject' => 'S', 'body' => 'B', 'status' => 'failed']),
            'rule' => $id('ReminderRule', ['days' => 3, 'channel' => 'email']),
            'refund' => $id('OnlineRefund', ['lead_id' => $lead, 'online_payment_id' => $online, 'provider_id' => 'rfnd_1', 'amount_paise' => 1000, 'status' => 'processed']),
            'form' => $id('WebForm', ['name' => 'F', 'title' => 'F', 'button' => 'Send', 'thanks' => 'Thanks', 'fields' => []]),
            'captured' => $id('CapturedLead', ['via' => 'google-ads', 'data' => ['phone' => '1']]),
            'run' => $id('AutomationRun', ['automation_id' => $automation, 'lead_id' => $lead, 'run_key' => 'k', 'steps' => [], 'stops' => [], 'state' => []]),
            'bot' => $id('Bot', ['name' => 'B', 'steps' => []]),
            'turn' => $id('AiTurn', ['chat_id' => $chat, 'message_id' => $message]),
            'action' => $id('AssistantAction', ['user_id' => $me, 'lead_id' => $lead, 'type' => 'note', 'data' => ['text' => 'x']]),
            'device' => $id('CallDevice', ['user_id' => $me, 'name' => 'Phone', 'token_hash' => str_repeat('b', 64), 'consent_version' => 1]),
            'list' => $id('CallList', ['name' => 'L', 'filters' => [], 'due_on' => $day]),
            'branch' => $id('Branch', ['name' => 'Delhi', 'address' => 'Delhi', 'state_code' => '07']),
            'card' => $id('RateCard', ['name' => 'R', 'rates' => [], 'vehicles' => []]),
            'error' => ErrorLog::create(['company_id' => $this->admin->company_id, 'fingerprint' => str_repeat('c', 40), 'kind' => 'code', 'type' => 'X', 'message' => 'X'])->id,
            // Not records, but part of the address of one.
            'stage' => 'pickup', 'kind' => 'rc',
        ];
        // The same word means another record at these addresses.
        $this->others = [
            'vendor-payments/' => ['payment' => $id('VendorPayment', ['vendor_id' => $vendor, 'amount_paise' => 1000, 'mode' => 'cash', 'paid_on' => $day])],
            'condition-photos/' => ['photo' => $shot = $id('ConditionPhoto', ['condition_report_id' => $report, 'stage' => 'pickup', 'path' => $photo]), 'id' => $shot],
            'inbox/media/' => ['id' => $message], 'pay-links/' => ['link' => $link], 'campaigns/templates/' => ['template' => $template],
            'settings/stages/' => ['stage' => Stage::where('kind', 'open')->where('is_initial', false)->value('id')], 'settings/list/{list}/' => ['list' => 'sources', 'id' => Source::value('id')],
        ];
    }

    /** Addresses with a word in them that is not a record of the company. */
    private const NO_RECORD = ['automations/examples/{key}', 'connections/{provider}', 'connections/{provider}/retry', 'settings/list/{list}'];

    private function assertRefused(User $user, array $allowed): void
    {
        $this->on($user);
        $tried = 0;
        foreach (Route::getRoutes() as $route) {
            $names = $route->parameterNames();
            if (! $names || ! in_array('auth', $route->gatherMiddleware(), true) || in_array($route->uri(), self::NO_RECORD, true)) {
                continue;
            }
            $ids = $this->ids;
            foreach ($this->others as $start => $other) {
                $ids = str_starts_with($route->uri(), $start) ? [...$ids, ...$other] : $ids;
            }
            $this->assertSame([], array_diff($names, array_keys($ids)), "Add a record for {$route->uri()} to this test.");
            $path = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $ids[$m[1]], $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $status = $this->call($method, $path)->getStatusCode();
                $this->assertContains($status, $allowed, "{$method} {$path} answered {$status} to {$user->email}.");
                $tried++;
            }
        }
        $this->assertGreaterThan(150, $tried);
    }

    public function test_another_company_reaches_nothing(): void
    {
        $this->assertRefused($this->company('Second Movers', 'admin@second.test'), [404]);
    }

    public function test_another_sales_person_reaches_nothing(): void
    {
        $this->assertRefused($this->user('sales', 'other@first.test'), [403]);
    }
}
