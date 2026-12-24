<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsApp;
use App\Models\Connection;
use App\Models\Lead;
use App\Models\WaCampaign;
use App\Models\WaChat;
use App\Models\WaMessage;
use App\Models\WaRecipient;
use App\Models\WaTemplate;
use App\Services\WhatsApp;
use App\Services\WhatsAppCampaigns;
use App\Services\WhatsAppInbox;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppCampaignTest extends TestCase
{
    private WaTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Connection::create(['provider' => 'whats-app', 'active' => true, 'config' => ['token' => 't', 'phone_id' => '111', 'business_id' => '222', 'app_secret' => 's', 'verify_token' => 'v']]);
        $this->template = WaTemplate::create(['name' => 'offer', 'alias' => 'Offer', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'APPROVED', 'format' => 'POSITIONAL',
            'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, moving to {{2}}?']], 'map' => ['body_1' => ['field' => 'first_name'], 'body_2' => ['field' => 'drop_city']]]);
        $this->post('/campaigns/prices', ['marketing' => 0.8631, 'utility' => 0.115])->assertSessionHasNoErrors();
    }

    private function send(int $n): void
    {
        $this->sentIds ??= 0;
        Http::fake(['https://graph.facebook.com/v27.0/111/messages*' => fn () => Http::response(['messages' => [['id' => 'wamid.c'.++$this->sentIds]]])]);
        for ($i = 0; $i < $n; $i++) {
            $this->lead(['phone' => '90000001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'name' => "Lead {$i}"]);
        }
    }

    private ?int $sentIds = null;

    private function campaign(array $data = []): WaCampaign
    {
        $this->post('/campaigns', ['name' => 'Diwali', 'template_id' => $this->template->id, 'per_minute' => 10, 'filters' => ['owners' => [$this->sales->id], 'quiet_days' => 7], ...$data])->assertSessionHasNoErrors()->assertRedirect();

        return WaCampaign::latest('id')->first();
    }

    public function test_the_list_shows_who_is_left_out_and_why(): void
    {
        $this->send(2);
        $this->lead(['phone' => '9000000200', 'do_not_call' => true]);
        $this->lead(['phone' => '9000000201', 'drop_city' => null]);
        $this->lead(['phone' => '0'.'9000000200']); // same person, so refused too
        $this->lead(['phone' => '+91 90000 00200']);
        $this->lead(['phone' => '9000000202']);
        $this->lead(['phone' => '919000000202']);
        $this->lead(['phone' => '9000000203']);
        WaChat::create(['phone' => '919000000203', 'opted_out_at' => now()]);
        $this->lead(['phone' => '9000000204']);
        WaChat::create(['phone' => '919000000204', 'marketing_stopped_at' => now()]);
        $this->lead(['phone' => '9000000205', 'owner_id' => $this->admin->id]); // not in the filter

        $c = $this->campaign();
        $reasons = $c->recipients()->where('status', 'left_out')->selectRaw('reason, count(*) as n')->groupBy('reason')->pluck('n', 'reason')->all();
        ksort($reasons);
        $this->assertEquals(['Asked not to be contacted' => 3, 'Not on the lead: drop city' => 1, 'Same phone number as another lead in this list' => 1, 'Sent STOP' => 1, 'Stopped offers in WhatsApp' => 1], $reasons);
        $this->get("/campaigns/{$c->id}")->assertOk()->assertInertia(fn ($p) => $p->component('Campaigns/Show', false)->where('campaign.states.waiting', 3)->where('campaign.cost.estimate', 259)->where('campaign.status', 'draft')->where('sample.text', fn ($t) => str_starts_with($t, 'Hi ')));
        foreach (['left_out', 'waiting', 'failed', 'answered', 'sent'] as $show) {
            $this->get("/campaigns/{$c->id}?show={$show}")->assertOk();
        }
        $this->get('/campaigns')->assertOk();
        $this->get('/campaigns/new')->assertOk();
        $this->get('/campaigns/templates')->assertOk();
        $this->get("/campaigns/{$c->id}/edit")->assertOk();
        $this->assertSame(0, $this->sentIds);
    }

    public function test_it_sends_slowly_once_each_and_counts_the_real_cost(): void
    {
        $this->send(12);
        $c = $this->campaign();
        $this->post("/campaigns/{$c->id}/start")->assertSessionHasNoErrors();
        WhatsAppCampaigns::batch($c->id);
        WhatsAppCampaigns::batch($c->id); // the same minute
        $this->assertSame(10, $this->sentIds);
        $this->travel(1)->minutes();
        WhatsAppCampaigns::batch($c->id);
        $this->travel(1)->minutes();
        WhatsAppCampaigns::batch($c->id);
        $this->travel(1)->minutes();
        WhatsAppCampaigns::batch($c->id);
        $this->assertSame([12, 'done', 12], [$this->sentIds, $c->fresh()->status, WaMessage::distinct()->count('chat_id')]);
        // Campaign messages do not fill the inbox until someone answers.
        $this->get('/inbox')->assertInertia(fn ($p) => $p->where('chats.total', 0));

        foreach (range(1, 12) as $i) {
            WhatsAppInbox::report(['id' => "wamid.c{$i}", 'status' => 'delivered', 'pricing' => ['type' => $i <= 10 ? 'regular' : 'free_entry_point', 'category' => 'marketing']]);
        }
        $this->get("/campaigns/{$c->id}")->assertInertia(fn ($p) => $p->where('campaign.states.delivered', 12)->where('campaign.cost.actual', 863));
        WhatsAppInbox::receive(['from' => '919000000100', 'id' => 'wamid.r', 'timestamp' => now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Yes']]);
        $this->get("/campaigns/{$c->id}?show=answered")->assertInertia(fn ($p) => $p->where('answered', 1)->where('recipients.total', 1));
        // A new campaign leaves out people who just got one.
        $this->assertSame(12, $this->campaign()->recipients()->where('status', 'left_out')->count());
    }

    public function test_pausing_takes_back_what_has_not_left(): void
    {
        $this->send(3);
        $c = $this->campaign();
        $this->post("/campaigns/{$c->id}/start", ['at' => now()->addHour()->toDateTimeString()])->assertSessionHasNoErrors();
        WhatsAppCampaigns::batch($c->id);
        $this->assertSame('scheduled', $c->fresh()->status);
        $this->travel(61)->minutes();
        Queue::fake();
        WhatsAppCampaigns::batch($c->id);
        Queue::assertPushed(SendWhatsApp::class, 3);
        $first = WaMessage::orderBy('id')->first();
        (new SendWhatsApp($first->id))->handle();
        $this->post("/campaigns/{$c->id}/pause");
        $this->assertSame(['paused', 2, 1], [$c->fresh()->status, $c->recipients()->where('status', 'waiting')->count(), WaMessage::count()]);
        $this->post("/campaigns/{$c->id}/start")->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        WhatsAppCampaigns::batch($c->id);
        $this->assertSame(3, WaMessage::count());
    }

    public function test_failures_are_kept_and_only_safe_ones_are_tried_again(): void
    {
        $this->send(3);
        $c = $this->campaign();
        $this->post("/campaigns/{$c->id}/start");
        WhatsAppCampaigns::batch($c->id);
        WhatsAppInbox::report(['id' => 'wamid.c1', 'status' => 'failed', 'errors' => [['code' => 131049]]]);
        WhatsAppInbox::report(['id' => 'wamid.c2', 'status' => 'failed', 'errors' => [['code' => 131050]]]);
        WaMessage::where('wa_id', 'wamid.c3')->update(['status' => 'failed', 'error_code' => WhatsApp::UNSURE]);
        $this->get("/campaigns/{$c->id}?show=failed")->assertInertia(fn ($p) => $p->where('recipients.total', 3)->where('recipients.data.0.reason', fn ($r) => str_contains($r, 'at least a day')));
        $this->post("/campaigns/{$c->id}/retry")->assertSessionHas('success', fn ($m) => str_contains($m, '1 failed messages are tried again') && str_contains($m, '2 are not'));
        $this->travel(1)->minutes();
        WhatsAppCampaigns::batch($c->id);
        $this->assertSame(4, $this->sentIds);
    }

    public function test_an_account_problem_pauses_the_campaign(): void
    {
        $this->send(3);
        $c = $this->campaign();
        $this->post("/campaigns/{$c->id}/start");
        Queue::fake();
        WhatsAppCampaigns::batch($c->id);
        $m = WaMessage::orderBy('id')->first();
        (new SendWhatsApp($m->id))->handle();
        WhatsAppInbox::report(['id' => 'wamid.c1', 'status' => 'failed', 'errors' => [['code' => 131042]]]);
        $this->assertSame(['paused', 2], [$c->fresh()->status, $c->recipients()->where('status', 'waiting')->count()]);
        $this->assertStringContainsString('payment method', $c->fresh()->note);
    }

    public function test_only_managers_of_the_same_company(): void
    {
        $this->send(1);
        $c = $this->campaign();
        $r = WaRecipient::sole();
        $this->post("/campaigns/{$c->id}/recipients/{$r->id}")->assertSessionHasNoErrors();
        $this->assertSame('left_out', $r->fresh()->status);
        $this->post("/campaigns/{$c->id}/start")->assertSessionHasErrors('campaign');
        $this->on($this->user('manager', 'manager@first.test'))->get("/campaigns/{$c->id}")->assertOk();
        $this->post('/campaigns/prices', ['marketing' => 1])->assertForbidden();
        $this->on($this->sales)->get("/campaigns/{$c->id}")->assertForbidden();
        $this->post("/campaigns/{$c->id}/start")->assertForbidden();
        $this->on($this->company('Second Movers', 'admin@second.test'));
        $this->get("/campaigns/{$c->id}")->assertNotFound();
        $this->post("/campaigns/{$c->id}/start")->assertNotFound();
        $this->post('/campaigns', ['name' => 'X', 'template_id' => $this->template->id, 'per_minute' => 10, 'filters' => ['stages' => [Lead::withoutGlobalScopes()->value('stage_id')]]])->assertSessionHasErrors(['template_id', 'filters.stages.0']);
    }
}
