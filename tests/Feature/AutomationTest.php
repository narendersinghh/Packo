<?php

namespace Tests\Feature;

use App\Jobs\StartAutomations;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\Quotation;
use App\Models\Stage;
use App\Models\Task;
use App\Services\AutomationRunner;
use App\Services\Automations;
use App\Services\Billing;
use App\Services\Leads;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AutomationTest extends TestCase
{
    private function automation(string $trigger, array $steps, array $more = []): Automation
    {
        return Automation::create(['name' => 'Test', 'trigger' => $trigger, 'steps' => $steps, 'conditions' => [], 'stops' => ['booked', 'lost'], 'settings' => [], 'active' => true, 'activated_at' => now()->subDays(30), ...$more]);
    }

    private function task(string $title = 'Call {name}'): array
    {
        return ['do' => 'task', 'title' => $title, 'type' => 'Call', 'priority' => 'high', 'hours' => 1, 'user' => 'owner'];
    }

    private const WAIT = ['do' => 'wait', 'amount' => 2, 'unit' => 'days'];

    public function test_steps_run_in_order_with_waits_and_are_logged(): void
    {
        $this->travelTo(today()->setTime(22, 0));
        $a = $this->automation('lead_created', [$this->task(), self::WAIT, ['do' => 'tag', 'tag' => 'Slow'], ['do' => 'email', 'subject' => 'Hi', 'body' => 'x'], ['do' => 'whatsapp', 'template' => 'hello', 'values' => ['{name}']], ['do' => 'assign', 'user' => $this->admin->id], ['do' => 'stage', 'stage_id' => Stage::where('position', 1)->value('id')], ['do' => 'tell', 'title' => 'Look at {number}', 'user' => $this->admin->id]]);
        $lead = $this->lead();
        $run = AutomationRun::sole();
        $this->assertSame(['waiting', 'Call Asha Nair'], [$run->status, Task::sole()->title]);
        // Ten in the evening is no time for a message, so it goes on at nine in the morning.
        $this->assertSame(today()->addDays(3)->setTime(9, 0)->toDateTimeString(), $run->next_at->toDateTimeString());
        AutomationRunner::tick();
        $this->assertSame('waiting', $run->fresh()->status);

        $this->travelTo($run->next_at->addMinute());
        AutomationRunner::tick();
        AutomationRunner::tick();
        AutomationRunner::run($run->id);
        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame(['done', 'done', 'done', 'skipped', 'skipped', 'done', 'done', 'done'], $run->log()->pluck('result')->all());
        $lead = $lead->fresh('stage');
        $this->assertSame([['Slow'], $this->admin->id, 1], [$lead->tags, $lead->owner_id, $lead->stage->position]);
        $this->assertSame(2, Task::count());
        $this->get("/automations/runs?automation={$a->id}&status=done")->assertOk()->assertSee('Asha Nair');
        $this->get("/leads/{$lead->id}")->assertOk()->assertSee('no email address');
    }

    public function test_a_run_stops_when_the_lead_is_booked_or_lost_or_by_hand(): void
    {
        $this->automation('lead_created', [self::WAIT, $this->task()]);
        $booked = $this->lead();
        $lost = $this->lead(['phone' => '9000000002']);
        $hand = $this->lead(['phone' => '9000000003']);
        $gone = $this->lead(['phone' => '9000000004']);
        Leads::reach($booked, 'booked');
        Leads::moveTo($lost, Leads::stage('lost'), LostReason::first()->id);
        $gone->delete();
        $this->on($this->sales)->post('/automations/runs/'.AutomationRun::where('lead_id', $hand->id)->value('id').'/stop')->assertForbidden();
        $this->on($this->admin)->post('/automations/runs/'.AutomationRun::where('lead_id', $hand->id)->value('id').'/stop')->assertSessionHas('success');
        $this->travel(4)->days();
        AutomationRunner::tick();
        $this->assertSame(0, Task::where('title', 'Call Asha Nair')->count());
        $this->assertSame(['The lead was booked.', 'The lead was lost.', 'Stopped by Admin.', 'The lead was deleted.'], AutomationRun::orderBy('id')->pluck('note')->all());
        $this->assertSame(['stopped'], AutomationRun::distinct()->pluck('status')->all());
    }

    public function test_the_same_happening_never_runs_twice_and_loops_end(): void
    {
        $second = Stage::where('position', 1)->value('id');
        $third = Stage::where('position', 2)->value('id');
        $this->automation('stage_changed', [['do' => 'stage', 'stage_id' => $third]], ['settings' => ['stage_id' => $second], 'repeats' => true]);
        $this->automation('stage_changed', [['do' => 'stage', 'stage_id' => $second]], ['settings' => ['stage_id' => $third], 'repeats' => true]);
        $lead = $this->lead();
        Leads::moveTo($lead, Stage::find($second));
        $this->assertSame(2, AutomationRun::count());

        Automation::query()->delete();
        $this->automation('payment_received', [$this->task()], ['repeats' => true]);
        foreach ([1, 1, 2] as $id) {
            Automations::fire('payment_received', $lead, ['key' => "payment:{$id}"]);
        }
        $this->assertSame(2, Task::count());
        for ($i = 3; $i < 30; $i++) {
            Automations::fire('payment_received', $lead, ['key' => "payment:{$i}"]);
        }
        $this->assertSame(10, Task::count());
    }

    public function test_an_interrupted_message_is_not_sent_again(): void
    {
        $this->automation('lead_created', [self::WAIT, ['do' => 'email', 'subject' => 'Hi', 'body' => 'x'], $this->task('After')]);
        $this->lead();
        $run = AutomationRun::sole();
        \App\Models\AutomationRunStep::create(['automation_run_id' => $run->id, 'position' => 1, 'result' => 'started']);
        $run->update(['status' => 'running']);
        AutomationRunner::run($run->id);
        $this->assertSame('running', $run->fresh()->status);
        $this->travel(11)->minutes();
        AutomationRunner::tick();
        $this->assertSame(['done', ['done', 'failed', 'done']], [$run->fresh()->status, $run->log()->pluck('result')->all()]);
    }

    public function test_a_delivery_and_a_low_rating_start_work_and_the_feedback_link_stays_private(): void
    {
        $ask = $this->automation('delivered', [self::WAIT, $this->task('Rate us: {feedback_link}')], ['stops' => []]);
        $this->automation('feedback', [$this->task('low')], ['stops' => [], 'settings' => ['rating' => 2], 'repeats' => true]);
        $this->automation('lead_created', [['do' => 'email', 'subject' => 'Hi', 'body' => '{feedback_link}']]);
        $lead = $this->lead();
        $this->assertStringContainsString('no feedback link', AutomationRun::sole()->log()->value('detail'));
        $this->post("/leads/{$lead->id}/quotations", $this->document());
        $move = Billing::accept(Quotation::sole(), 'Asha', null);
        $this->post("/jobs/{$move->id}/status", ['status' => 'delivered']);
        $run = AutomationRun::where('automation_id', $ask->id)->sole();
        $this->assertStringNotContainsString('/track/', $run->getRawOriginal('state'));
        $this->travelTo($run->next_at->addMinute());
        AutomationRunner::tick();
        $link = substr(Task::where('title', 'like', 'Rate us: %')->sole()->title, 9);
        $this->get($link)->assertOk();
        $this->post("{$link}/feedback", ['rating' => 2, 'comment' => 'Late'])->assertRedirect();
        $this->assertSame(1, Task::where('title', 'low')->count());
        Automations::fire('feedback', $lead->fresh(), ['rating' => 4]);
        $this->assertSame(1, Task::where('title', 'low')->count());
    }

    public function test_every_trigger_fires_from_the_real_screens(): void
    {
        foreach (['quotation_sent', 'quotation_accepted', 'payment_received'] as $trigger) {
            $this->automation($trigger, [$this->task($trigger)]);
        }
        $this->automation('job_status', [$this->task('delivered')], ['settings' => ['status' => 'delivered'], 'stops' => []]);
        $lead = $this->lead();
        $this->post("/leads/{$lead->id}/quotations", $this->document());
        $this->post('/quotations/'.Quotation::sole()->id.'/link')->assertSessionHas('link');
        $move = Billing::accept(Quotation::sole(), 'Asha', null);
        $this->post("/leads/{$lead->id}/payments", ['kind' => 'receipt', 'amount_paise' => 1000, 'mode' => 'upi', 'received_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->post("/jobs/{$move->id}/status", ['status' => 'packing']);
        $this->assertSame(0, Task::where('title', 'delivered')->count());
        $this->post("/jobs/{$move->id}/status", ['status' => 'delivered']);
        foreach (['quotation_sent', 'quotation_accepted', 'payment_received', 'delivered'] as $title) {
            $this->assertSame(1, Task::where('title', $title)->count(), $title);
        }
    }

    public function test_timed_triggers_leave_old_leads_in_peace(): void
    {
        $this->travelTo(today()->setTime(12, 0));
        $old = $this->lead(['phone' => '9000000010', 'next_follow_up_at' => now()->addHour()]);
        $this->travel(10)->days();
        $now = ['activated_at' => now()];
        $this->automation('no_activity', [$this->task('quiet')], ['settings' => ['days' => 3]] + $now);
        $this->automation('follow_up_missed', [$this->task('missed')], ['settings' => ['hours' => 1]] + $now);
        $this->automation('move_date', [$this->task('soon')], ['settings' => ['days' => 2]] + $now);
        $lead = $this->lead(['phone' => '9000000011', 'next_follow_up_at' => now()->addHours(2), 'move_date' => today()->addDays(4)]);
        AutomationRunner::look();
        $this->assertSame(0, AutomationRun::count());
        $this->travel(4)->hours();
        AutomationRunner::look();
        AutomationRunner::look();
        $this->assertSame(['missed'], Task::pluck('title')->all());
        $this->travelTo(today()->addDays(2)->setTime(12, 10));
        AutomationRunner::tick();
        $this->assertSame(['missed', 'soon'], Task::orderBy('id')->pluck('title')->all());
        $this->travelTo(today()->addDays(4)->setTime(18, 10));
        AutomationRunner::tick();
        $this->assertSame(['missed', 'soon', 'quiet'], Task::orderBy('id')->pluck('title')->all());
        $this->assertSame([$lead->id], AutomationRun::distinct()->pluck('lead_id')->all());
        $this->assertNotSame($old->id, $lead->id);
    }

    public function test_conditions(): void
    {
        $lead = $this->lead(['value_paise' => 500000, 'tags' => ['VIP'], 'email' => 'a@b.example']);
        $is = fn (string $field, string $op, mixed $value) => AutomationRunner::matches([['field' => $field, 'op' => $op, 'value' => $value]], $lead);
        $this->assertTrue($is('pickup_city', 'is', 'gurugram ') && $is('tag', 'is', 'vip') && $is('value_paise', 'at_least', 500000) && $is('email', 'is', 'yes') && $is('booked', 'is', 'no') && $is('home_size', 'is_not', 'Villa') && $is('owner_id', 'is', (string) $this->sales->id));
        $this->assertFalse($is('drop_city', 'is_not', 'Pune') || $is('value_paise', 'at_most', 1) || $is('source_id', 'is', 5));
    }

    public function test_firing_is_cheap_waits_for_the_save_and_never_throws(): void
    {
        Queue::fake();
        $lead = $this->lead();
        Queue::assertNothingPushed();
        $this->automation('lead_created', [$this->task()]);
        try {
            DB::transaction(function () {
                $this->lead(['phone' => '9000000005']);
                throw new \RuntimeException;
            });
        } catch (\RuntimeException) {
        }
        Automations::quietly(fn () => $this->lead(['phone' => '9000000006']));
        $this->postJson('/leads/import', ['rows' => [['name' => 'Old', 'phone' => '9000000007']]])->assertJson(['added' => 1]);
        Queue::assertNothingPushed();
        $this->lead(['phone' => '9000000008']);
        Queue::assertPushed(StartAutomations::class, 1);
        app(\App\Support\Tenant::class)->set(null);
        Automations::fire('lead_created', $lead);
        $this->assertTrue(true);
    }

    public function test_the_editor_checks_everything_and_is_only_for_managers(): void
    {
        $this->get('/automations')->assertOk();
        $this->get('/automations/new')->assertOk();
        foreach (Automations::examples() as $e) {
            $this->post("/automations/examples/{$e['key']}")->assertRedirect();
        }
        $this->assertSame(0, Automation::where('active', true)->count());
        foreach (Automation::all() as $a) {
            $this->get("/automations/{$a->id}")->assertOk();
            $this->put("/automations/{$a->id}", [...$a->only('name', 'trigger', 'settings', 'conditions', 'steps', 'stops', 'repeats'), 'active' => true])->assertSessionHasNoErrors();
        }
        $this->assertSame(count(Automations::examples()), Automation::where('active', true)->whereNotNull('activated_at')->count());

        $good = ['name' => 'Mine', 'trigger' => 'no_activity', 'settings' => ['days' => 2, 'status' => 'booked'], 'conditions' => [], 'steps' => [$this->task(), self::WAIT], 'stops' => [], 'repeats' => false, 'active' => false];
        $this->post('/automations', $good)->assertSessionHasNoErrors();
        $mine = Automation::where('name', 'Mine')->sole();
        $this->assertSame([['days' => 2], 1], [$mine->settings, count($mine->steps)]);
        $other = $this->company('Second Movers', 'admin@second.test');
        $foreign = Stage::first()->id;
        $this->on($other)->get("/automations/{$mine->id}")->assertNotFound();
        $this->on($this->admin);
        $lost = Stage::where('kind', 'lost')->value('id');
        // An unknown word would reach the customer as it stands.
        $this->post('/automations', [...$good, 'steps' => [['do' => 'email', 'subject' => 'Hi {name}', 'body' => 'From {from_city}'], ['do' => 'whatsapp', 'template' => 'x', 'values' => ['{name}', '{drop}']]]])
            ->assertSessionHasErrors(['steps.0.body', 'steps.1.values.1'])->assertSessionDoesntHaveErrors(['steps.0.subject', 'steps.1.values.0']);
        foreach (['settings.days' => ['settings' => []], 'steps' => ['steps' => [self::WAIT]], 'steps.0.user' => ['steps' => [['user' => $other->id] + $this->task()]], 'steps.0.stage_id' => ['steps' => [['do' => 'stage', 'stage_id' => $foreign]]],
            'steps.0.lost_reason_id' => ['steps' => [['do' => 'stage', 'stage_id' => $lost]]], 'conditions.0.op' => ['conditions' => [['field' => 'rating', 'op' => 'is', 'value' => 1]]], 'conditions.0.field' => ['conditions' => [['field' => 'company_id', 'op' => 'is', 'value' => 1]]]] as $error => $bad) {
            $this->post('/automations', [...$good, ...$bad])->assertSessionHasErrors($error);
        }
        $this->on($this->sales);
        foreach (['/automations', '/automations/new', '/automations/runs', "/automations/{$mine->id}"] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->post('/automations', $good)->assertForbidden();
    }

    public function test_switching_off_stops_what_waits(): void
    {
        $a = $this->automation('lead_created', [self::WAIT, $this->task()]);
        $this->lead();
        $this->post("/automations/{$a->id}/active", ['active' => false])->assertSessionHas('success');
        $this->assertSame('stopped', AutomationRun::sole()->status);
        $this->lead(['phone' => '9000000002']);
        $this->assertSame(1, AutomationRun::count());
        $this->delete("/automations/{$a->id}");
        $this->assertSame([0, 2], [AutomationRun::count(), Lead::count()]);
    }
}
