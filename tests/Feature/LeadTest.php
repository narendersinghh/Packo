<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\Stage;
use App\Models\Task;
use App\Services\Leads;
use Tests\TestCase;

class LeadTest extends TestCase
{
    public function test_new_leads_go_to_available_people_in_turn(): void
    {
        $b = $this->user('sales', 'b@first.test');
        $this->user('sales', 'away@first.test', ['available' => false]);
        $owners = [];
        for ($i = 0; $i < 4; $i++) {
            $owners[] = $this->lead(['phone' => '900000010'.$i, 'owner_id' => null])->owner_id;
        }
        $this->assertSame([$this->sales->id, $b->id, $this->sales->id, $b->id], $owners);
    }

    public function test_lost_needs_a_reason_and_history_is_kept(): void
    {
        $lead = $this->lead();
        $lost = Stage::where('kind', 'lost')->first();
        $this->post("/leads/{$lead->id}/stage", ['stage_id' => $lost->id])->assertSessionHasErrors('lost_reason_id');
        $this->post("/leads/{$lead->id}/stage", ['stage_id' => $lost->id, 'lost_reason_id' => LostReason::first()->id])->assertSessionHasNoErrors();
        $this->assertNotNull($lead->fresh()->closed_at);
        $this->post("/leads/{$lead->id}/stage", ['stage_id' => Stage::where('is_initial', true)->value('id')]);
        $this->assertNull($lead->fresh()->lost_reason_id);
        $this->assertSame(3, $lead->stageChanges()->count());
    }

    public function test_import_skips_repeats_and_reports_bad_rows(): void
    {
        $this->lead();
        $r = $this->postJson('/leads/import', ['rows' => [['name' => 'New One', 'phone' => '+91 90000 00055', 'source' => 'website'], ['name' => 'Again', 'phone' => '09000000055'], ['name' => 'Old', 'phone' => '9000000001'], ['name' => 'Bad', 'phone' => '12']]]);
        $r->assertOk()->assertJson(['added' => 1, 'duplicates' => 2]);
        $this->assertCount(1, $r->json('errors'));
    }

    public function test_reassigning_moves_open_tasks_too(): void
    {
        $lead = $this->lead();
        $task = Task::create(['lead_id' => $lead->id, 'assignee_id' => $this->sales->id, 'title' => 'Call', 'due_at' => now()]);
        $this->post("/leads/{$lead->id}/owner", ['owner_id' => $this->admin->id]);
        $this->assertSame($this->admin->id, $task->fresh()->assignee_id);
    }

    public function test_export_neutralises_spreadsheet_formulas(): void
    {
        $this->lead(['name' => '=HYPERLINK("http://x")']);
        $this->assertStringContainsString("'=HYPERLINK", $this->get('/leads/export')->streamedContent());
    }

    public function test_call_report_credits_the_last_person_who_spoke_to_the_customer(): void
    {
        $lead = $this->lead(['value_paise' => 2500000]);
        $second = $this->lead(['phone' => '9000000003']);
        $call = fn ($l, $user, $outcome, $ago) => Call::create(['lead_id' => $l->id, 'user_id' => $user->id, 'phone' => $l->phone, 'outcome' => $outcome, 'started_at' => now()->subHours($ago), 'duration_sec' => 60]);
        $call($lead, $this->admin, 'connected', 5);
        $call($lead, $this->sales, 'connected', 3);
        $call($lead, $this->admin, 'no_answer', 2);
        $call($second, $this->sales, 'connected', 1);
        Leads::reach($lead, 'booked');

        $people = collect($this->get('/reports?tab=calls&period=7d')->viewData('page')['props']['data']['people'])->keyBy('user_id');
        $this->assertSame([2, 2, 1, 2500000], [$people[$this->sales->id]['calls'], $people[$this->sales->id]['reached'], $people[$this->sales->id]['bookings'], $people[$this->sales->id]['value']]);
        $this->assertSame([2, 1, 0], [$people[$this->admin->id]['calls'], $people[$this->admin->id]['reached'], $people[$this->admin->id]['bookings']]);
    }

    public function test_logging_a_call_updates_the_lead(): void
    {
        $lead = $this->lead();
        $this->on($this->sales)->post("/leads/{$lead->id}/calls", ['direction' => 'outgoing', 'outcome' => 'connected', 'result' => 'do_not_call', 'duration_sec' => 30])->assertSessionHasNoErrors();
        $this->assertTrue($lead->fresh()->do_not_call);
    }

    public function test_a_call_saved_on_the_lead_page_plans_what_comes_next(): void
    {
        $this->travelTo('2026-12-28 12:00:00');
        $lead = $this->lead();
        $call = function (array $data) use ($lead) {
            return $this->post("/leads/{$lead->id}/calls", ['direction' => 'outgoing', 'outcome' => 'connected', ...$data]);
        };
        $next = fn () => $lead->fresh()->next_follow_up_at?->format('Y-m-d H:i');
        $this->on($this->sales);
        $call(['result' => 'interested'])->assertSessionHas('success', 'Call saved. Next follow-up: 29 Dec, 11:00 am.');
        $this->assertSame('2026-12-29 11:00', $next());
        $lead->update(['next_follow_up_at' => '2027-01-03 10:00']);
        $call(['result' => 'interested'])->assertSessionHas('success', 'Call saved.');
        $call(['outcome' => 'no_answer']);
        $this->assertSame('2027-01-03 10:00', $next());
        $lead->update(['next_follow_up_at' => now()->subDay()]);
        $call(['outcome' => 'no_answer']);
        $this->assertSame('2026-12-28 15:00', $next());
        $call(['result' => 'call_back'])->assertSessionHasErrors(['next_follow_up_at' => 'Choose when to call back.']);
        $call(['result' => 'not_interested'])->assertSessionHasNoErrors();
        $this->assertNull($next());
        Leads::moveTo($lead->fresh(), Stage::where('kind', 'lost')->first(), LostReason::value('id'));
        $call(['result' => 'interested']);
        $this->assertSame(['open', '2026-12-29 11:00'], [$lead->fresh()->stage->kind, $next()]);
    }

    public function test_late_and_today_are_shown_together_and_an_unknown_source_is_named(): void
    {
        $this->travelTo('2026-12-28 12:00:00');
        foreach (['2026-12-27 10:00', '2026-12-28 18:00', '2026-12-29 10:00'] as $n => $at) {
            $this->lead(['phone' => '900000002'.$n, 'next_follow_up_at' => $at]);
        }
        $this->get('/leads?follow=due')->assertInertia(fn ($p) => $p->where('leads.total', 2));
        $this->postJson('/leads/import', ['rows' => [['name' => 'A', 'phone' => '9000000055', 'source' => 'Newspaper'], ['name' => 'B', 'phone' => '9000000056', 'source' => 'Website']]])->assertJson(['added' => 2, 'sources' => ['Newspaper']]);
    }

    public function test_stage_rules_protect_the_pipeline(): void
    {
        $this->lead();
        $initial = Stage::where('is_initial', true)->first();
        $this->delete("/settings/stages/{$initial->id}")->assertStatus(409);
        $this->delete('/settings/stages/'.Stage::where('kind', 'won')->value('id'))->assertStatus(409);
        $this->post('/settings/list/stages', ['id' => $initial->id, 'name' => 'New', 'color' => '#000000', 'kind' => 'lost', 'is_initial' => true])->assertStatus(409);
    }

    public function test_dates_in_imported_sheets_are_read_day_first(): void
    {
        $row = fn ($phone, $date) => ['name' => 'Someone', 'phone' => $phone, 'move_date' => $date];
        $this->postJson('/leads/import', ['rows' => [$row('9000000061', '05/01/2027'), $row('9000000062', '5-1-27'), $row('9000000063', '2027-01-05'), $row('9000000064', '31/02/2027')]])->assertJson(['added' => 3]);
        $this->assertSame(['2027-01-05'], Lead::whereNotNull('move_date')->get()->map(fn ($l) => $l->move_date->format('Y-m-d'))->unique()->values()->all());
    }

    public function test_bulk_actions_work_on_several_leads_at_once(): void
    {
        $ids = collect(range(1, 3))->map(fn ($n) => $this->lead(['phone' => '900000007'.$n])->id)->all();
        $stage = Stage::where('kind', 'open')->where('is_initial', false)->first();
        $this->post('/leads/bulk', ['ids' => $ids, 'action' => 'owner', 'owner_id' => $this->admin->id])->assertSessionHasNoErrors()->assertRedirect();
        $this->post('/leads/bulk', ['ids' => $ids, 'action' => 'stage', 'stage_id' => $stage->id])->assertRedirect();
        $this->post('/leads/bulk', ['ids' => $ids, 'action' => 'tag', 'tag' => 'VIP'])->assertRedirect();
        $this->assertSame(3, Lead::where(['owner_id' => $this->admin->id, 'stage_id' => $stage->id])->whereJsonContains('tags', 'VIP')->count());
        $this->post('/leads/bulk', ['ids' => $ids, 'action' => 'delete'])->assertRedirect();
        $this->assertSame(0, Lead::count());
    }

    public function test_switching_someone_off_shares_out_their_leads(): void
    {
        $b = $this->user('sales', 'b@first.test');
        foreach (range(1, 4) as $n) {
            $this->lead(['phone' => '900000008'.$n, 'owner_id' => $this->sales->id]);
        }
        $this->post("/team/{$this->sales->id}/deactivate", ['to' => [$b->id, $this->admin->id]])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([2, 2], [Lead::where('owner_id', $b->id)->count(), Lead::where('owner_id', $this->admin->id)->count()]);
        $this->assertFalse($this->sales->fresh()->active);
    }
}
