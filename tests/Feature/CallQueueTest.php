<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\CallHold;
use App\Models\CallList;
use App\Models\CallListItem;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\Quotation;
use App\Models\Stage;
use App\Models\Task;
use App\Services\CallQueue;
use App\Services\Leads;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CallQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-28 12:00:00'));
    }

    private function called(Lead $lead, array $data = []): Call
    {
        return Call::create(['lead_id' => $lead->id, 'user_id' => $this->sales->id, 'phone' => $lead->phone, 'outcome' => 'connected', 'started_at' => now()->subDay(), ...$data]);
    }

    private function quote(Lead $lead, array $data = []): Quotation
    {
        $this->post("/leads/{$lead->id}/quotations", $this->document());
        $q = Quotation::where('lead_id', $lead->id)->firstOrFail();
        $q->update(['status' => 'sent', 'sent_at' => now()->subDays(3), ...$data]);

        return $q;
    }

    public function test_the_queue_builds_itself_in_a_sensible_order(): void
    {
        $quoted = $this->lead(['name' => 'Quoted', 'phone' => '9000000011']);
        $this->called($quoted, ['started_at' => now()->subDays(5)]);
        $this->quote($quoted);
        $late = $this->lead(['name' => 'Late', 'phone' => '9000000012', 'next_follow_up_at' => now()->subHours(3)]);
        $new = $this->lead(['name' => 'New', 'phone' => '9000000013']);
        $back = $this->lead(['name' => 'Back', 'phone' => '9000000014', 'next_follow_up_at' => now()->subMinute()]);
        $this->called($back, ['result' => 'call_back']);
        $this->lead(['name' => 'Planned', 'phone' => '9000000015', 'next_follow_up_at' => now()->addDay()]);
        $this->lead(['name' => 'Other person', 'phone' => '9000000016', 'owner_id' => $this->admin->id]);
        $this->lead(['name' => 'Refused', 'phone' => '9000000017', 'do_not_call' => true]);
        $wrong = $this->lead(['name' => 'Wrong', 'phone' => '9000000018', 'next_follow_up_at' => now()->subHour()]);
        $this->called($wrong, ['outcome' => 'wrong_number']);

        $this->on($this->sales);
        $this->assertSame(['missed' => 0, 'callback' => 1, 'new' => 1, 'follow_up' => 1, 'list' => 0, 'quotation' => 1], CallQueue::counts($this->sales));
        $seen = [];
        while ($hold = CallQueue::next($this->sales)) {
            $seen[] = $hold->lead_id;
            $this->assertTrue(CallQueue::finish($this->sales, Lead::find($hold->lead_id), ['result' => 'no_answer']));
        }
        $this->assertSame([$back->id, $new->id, $late->id, $quoted->id], $seen);
    }

    public function test_the_screen_opens_and_saves_a_result_once(): void
    {
        $lead = $this->lead(['requirements' => 'Piano on the third floor']);
        $this->on($this->sales)->get('/calls')->assertOk()->assertInertia(fn ($p) => $p->component('Calls/Next', false)->where('current', null)->where('counts.new', 1));
        $this->assertSame(0, CallHold::count());
        $this->post('/calls/next')->assertRedirect();
        $this->get('/calls')->assertInertia(fn ($p) => $p->where('current.lead.id', $lead->id)->where('current.kind', 'new')->where('current.lead.requirements', 'Piano on the third floor'));
        $this->postJson("/calls/{$lead->id}/dial")->assertOk();
        $this->post("/calls/{$lead->id}/result", ['result' => 'call_back'])->assertSessionHasErrors('at');
        $this->post("/calls/{$lead->id}/result", ['result' => 'call_back', 'at' => '2026-12-29T16:30', 'notes' => 'After office'])->assertSessionHasNoErrors();
        $this->post("/calls/{$lead->id}/result", ['result' => 'call_back', 'at' => '2026-12-29T16:30'])->assertStatus(409);

        $this->assertSame(1, Call::count());
        $this->assertSame(['connected', 'call_back', 'After office'], array_values(Call::first()->only('outcome', 'result', 'notes')));
        $this->assertSame('2026-12-29 16:30', $lead->fresh()->next_follow_up_at->format('Y-m-d H:i'));
        $this->assertNull(CallQueue::next($this->sales));
        $this->travelTo(Carbon::parse('2026-12-29 16:31:00'));
        $this->assertSame('callback', CallQueue::next($this->sales)->kind);
    }

    public function test_each_result_plans_what_comes_next(): void
    {
        $finish = function (string $result, array $more = []) {
            Lead::query()->update(['next_follow_up_at' => now()->subHour(), 'do_not_call' => false]);
            Call::query()->delete();
            CallHold::query()->delete();
            CallQueue::next($this->sales);
            $this->post('/calls/'.Lead::value('id').'/result', ['result' => $result, ...$more])->assertSessionHasNoErrors()->assertRedirect();

            return Lead::first();
        };
        $lead = $this->lead();
        $this->on($this->sales);
        $this->assertSame('2026-12-29 11:00', $finish('interested')->next_follow_up_at->format('Y-m-d H:i'));
        $this->assertSame('2026-12-28 15:00', $finish('no_answer')->next_follow_up_at->format('Y-m-d H:i'));
        $this->assertNull($finish('not_interested')->next_follow_up_at);
        $this->assertNull($lead->fresh()->closed_at);
        $this->assertNull($finish('wrong_number')->next_follow_up_at);
        $this->assertSame(1, Task::where('title', 'like', 'Find the right number%')->count());
        Task::create(['lead_id' => $lead->id, 'assignee_id' => $this->admin->id, 'title' => 'Call', 'type' => 'Call', 'due_at' => now()->addWeek()]);
        $this->assertTrue($finish('do_not_call')->do_not_call);
        $this->assertSame(0, Task::where(['status' => 'pending', 'type' => 'Call'])->count());
        $this->assertNull(CallQueue::next($this->sales));
        $this->assertSame('lost', $finish('not_interested', ['lost_reason_id' => LostReason::value('id')])->stage->kind);
    }

    public function test_a_lost_customer_who_is_interested_again_comes_back(): void
    {
        $gone = $this->user('sales', 'gone@first.test', ['active' => false]);
        $lost = $this->lead(['phone' => '9000000021', 'owner_id' => $gone->id]);
        Leads::moveTo($lost, Stage::where('kind', 'lost')->first(), LostReason::value('id'));
        $done = $this->lead(['phone' => '9000000022']);
        Leads::moveTo($done, Stage::where('kind', 'won')->first());
        $this->post('/calls/lists', ['name' => 'Win back', 'due_on' => '2026-12-30', 'people' => [$this->sales->id], 'filters' => ['stages' => [$lost->fresh()->stage_id, $done->fresh()->stage_id]]])->assertSessionHasNoErrors();
        $this->on($this->sales);
        foreach ([1, 2] as $n) {
            $hold = CallQueue::next($this->sales);
            $this->assertTrue(CallQueue::finish($this->sales, Lead::find($hold->lead_id), ['result' => 'interested']));
        }
        $this->assertSame(['open', $this->sales->id], [$lost->fresh()->stage->kind, $lost->fresh()->owner_id]);
        $this->assertSame('won', $done->fresh()->stage->kind);
        $this->assertSame('Interested in another move: '.$done->name, Task::where('lead_id', $done->id)->value('title'));
        $this->travelTo(Carbon::parse('2026-12-29 11:01:00'));
        $this->assertSame($lost->id, CallQueue::next($this->sales)->lead_id);
    }

    public function test_two_people_never_get_the_same_lead_at_once(): void
    {
        $second = $this->user('manager', 'manager@first.test');
        $a = $this->lead(['phone' => '9000000021', 'owner_id' => $this->admin->id]);
        Lead::whereKey($a->id)->update(['owner_id' => null]);
        $this->assertSame($a->id, CallQueue::next($this->admin)->lead_id);
        $this->assertNull(CallQueue::next($second));
        $this->assertSame(0, CallQueue::counts($second)['new']);
        $this->on($second)->postJson("/calls/{$a->id}/dial")->assertStatus(409);
        $this->post("/calls/{$a->id}/result", ['result' => 'interested'])->assertStatus(409);
        // Forgotten for longer than the hold lasts: the next person may have it.
        $this->travel(21)->minutes();
        $this->assertSame($a->id, CallQueue::next($second)->lead_id);
        $this->assertNull(CallQueue::next($this->admin));
        // Skipping puts it away for everybody for a while.
        $this->post("/calls/{$a->id}/skip");
        $this->assertNull(CallQueue::next($this->admin));
        $this->travel(4)->hours();
        $this->assertNotNull(CallQueue::next($this->admin));
        $this->on($this->admin)->post('/calls/stop');
        $this->assertSame(0, CallHold::count());
    }

    public function test_do_not_call_is_respected_even_after_the_lead_was_handed_out(): void
    {
        $lead = $this->lead();
        $this->on($this->sales);
        CallQueue::next($this->sales);
        $lead->update(['do_not_call' => true]);
        $this->postJson("/calls/{$lead->id}/dial")->assertStatus(409)->assertJson(['message' => 'This customer asked not to be called.']);
        $this->get('/calls')->assertInertia(fn ($p) => $p->where('current', null));
        $this->assertNull(CallQueue::next($this->sales));
    }

    public function test_a_manager_makes_and_shares_a_list(): void
    {
        $other = $this->user('sales', 'other@first.test');
        foreach (range(1, 6) as $i) {
            $this->lead(['name' => "L{$i}", 'phone' => '900000010'.$i, 'owner_id' => $i <= 2 ? $this->sales->id : $this->admin->id, 'pickup_city' => $i === 6 ? 'Jaipur' : 'Gurugram']);
        }
        Lead::where('name', 'L5')->update(['do_not_call' => true]);
        $form = ['name' => 'Gurugram this week', 'note' => 'Offer the weekday price', 'due_on' => '2026-12-30', 'people' => [$this->sales->id, $other->id], 'keep_owner' => true, 'filters' => ['city' => 'Gurugram']];
        $this->on($this->admin)->postJson('/calls/lists/preview', $form)->assertJson(['total' => 4]);
        $this->post('/calls/lists', $form)->assertSessionHasNoErrors();
        $list = CallList::firstOrFail();
        $this->assertSame([2, 2], [$list->items()->where('user_id', $this->sales->id)->count(), $list->items()->where('user_id', $other->id)->count()]);
        $this->assertEqualsCanonicalizing(['L1', 'L2'], Lead::whereIn('id', $list->items()->where('user_id', $this->sales->id)->select('lead_id'))->pluck('name')->all());
        // The same leads cannot wait on two open lists.
        $this->post('/calls/lists', [...$form, 'name' => 'Again'])->assertSessionHasErrors('filters');
        $this->get('/calls/lists')->assertOk();
        $this->get("/calls/lists/{$list->id}")->assertOk()->assertInertia(fn ($p) => $p->component('Calls/List', false)->has('items.data', 4)->has('people', 2));

        // The other person may call a lead that is not theirs, but cannot open the whole lead.
        $this->on($other)->post('/calls/next', ['only' => 'list']);
        $this->get('/calls')->assertInertia(fn ($p) => $p->where('current.kind', 'list')->where('current.open', false)->where('current.list.note', 'Offer the weekday price'));
        $lead = Lead::find(CallHold::where('user_id', $other->id)->value('lead_id'));
        $this->get("/leads/{$lead->id}")->assertForbidden();
        $this->post("/calls/{$lead->id}/result", ['result' => 'call_back', 'at' => '2026-12-28T17:00', 'stop' => true]);
        $item = CallListItem::where('lead_id', $lead->id)->first();
        $this->assertSame(['pending', 'call_back', '17:00'], [$item->status, $item->result, $item->retry_at->format('H:i')]);

        // A promised call back stays with the person who promised it.
        $this->on($this->admin)->post("/calls/lists/{$list->id}/share", ['people' => [$this->sales->id, $other->id]])->assertSessionHas('success');
        $this->assertSame($other->id, $item->fresh()->user_id);
        $this->post("/calls/lists/{$list->id}/share", ['people' => [$this->sales->id]]);
        $this->assertSame(4, $list->items()->where('user_id', $this->sales->id)->count());
        $this->put("/calls/lists/{$list->id}", ['status' => 'closed'])->assertSessionHasNoErrors();
        $this->assertSame(0, CallQueue::counts($this->sales)['list']);
        $this->delete("/calls/lists/{$list->id}")->assertRedirect('/calls/lists');
    }

    public function test_an_unanswered_list_call_comes_back_three_times_and_then_stops(): void
    {
        $this->lead(['owner_id' => $this->admin->id]);
        $this->post('/calls/lists', ['name' => 'L', 'due_on' => '2026-12-30', 'people' => [$this->sales->id], 'filters' => []]);
        $this->on($this->sales);
        foreach ([1, 2, 3] as $try) {
            $hold = CallQueue::next($this->sales, 'list');
            $this->assertNotNull($hold, "Try {$try}");
            CallQueue::finish($this->sales, Lead::first(), ['result' => 'busy']);
            $this->assertNull(CallQueue::next($this->sales, 'list'));
            $this->travel(2)->days();
        }
        $this->assertSame(['done', 'busy', 3], array_values(CallListItem::first()->only('status', 'result', 'attempts')));
        $this->assertNull(CallQueue::next($this->sales, 'list'));
    }

    public function test_sales_staff_cannot_make_lists_and_companies_stay_apart(): void
    {
        $lead = $this->lead();
        $this->post('/calls/lists', ['name' => 'L', 'due_on' => '2026-12-30', 'people' => [$this->sales->id], 'filters' => []]);
        $list = CallList::first();
        $this->on($this->sales)->get('/calls/lists')->assertForbidden();
        $this->post('/calls/lists', [])->assertForbidden();
        $other = $this->user('sales', 'other@first.test');
        $this->on($other)->postJson("/calls/{$lead->id}/dial")->assertForbidden();

        $stranger = $this->company('Second Movers', 'admin@second.test');
        $this->on($stranger)->get("/calls/lists/{$list->id}")->assertNotFound();
        $this->postJson("/calls/{$lead->id}/dial")->assertNotFound();
        $this->post("/calls/{$lead->id}/result", ['result' => 'interested'])->assertNotFound();
        $this->assertNull(CallQueue::next($stranger));
        $this->post('/calls/lists', ['name' => 'X', 'due_on' => '2026-12-30', 'people' => [$this->sales->id], 'filters' => []])->assertSessionHasErrors('people.0');
    }
}
