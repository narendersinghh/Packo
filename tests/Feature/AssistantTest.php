<?php

namespace Tests\Feature;

use App\Models\AssistantAction;
use App\Models\AssistantMessage;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Quotation;
use App\Models\Task;
use App\Services\AssistantTools;
use Illuminate\Support\Facades\Http;
use Tests\Support\WithAi;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use WithAi;

    private Lead $mine;

    private Lead $hidden;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectAi();
        $this->fakeWhatsApp();
        $this->mine = $this->lead(['name' => 'Asha Nair', 'value_paise' => 1000000]);
        $this->hidden = $this->lead(['name' => 'Hidden Person', 'phone' => '9222222222', 'owner_id' => $this->admin->id, 'value_paise' => 9900000]);
        foreach ([$this->mine, $this->hidden] as $i => $lead) {
            Quotation::create(['lead_id' => $lead->id, 'number' => "QT/{$i}", 'status' => 'sent', 'issue_date' => today(), 'valid_until' => today()->addDays(5), 'customer_name' => $lead->name, 'place_of_supply' => '06', 'total_paise' => 500000]);
            Payment::create(['lead_id' => $lead->id, 'number' => "REC/{$i}", 'amount_paise' => 200000, 'mode' => 'upi', 'received_on' => today()]);
        }
    }

    private static function calls(array ...$tools): array
    {
        return ['stop_reason' => 'tool_use', 'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'abc'], ...array_map(fn ($t, $i) => ['type' => 'tool_use', 'id' => "toolu_{$i}", 'name' => $t[0], 'input' => (object) ($t[1] ?? [])], $tools, array_keys($tools))]];
    }

    private function tool(string $name, array $in = []): array
    {
        [$json, $error] = (new AssistantTools(auth()->user()))->run($name, $in);

        return ['error' => $error] + json_decode($json, true);
    }

    public function test_every_tool_shows_only_what_the_person_may_see(): void
    {
        $this->on($this->sales);
        foreach (['find_leads' => [], 'find_quotations' => [], 'find_jobs' => [], 'find_invoices' => [], 'find_payments' => [], 'my_tasks' => []] as $name => $in) {
            $this->assertStringNotContainsString('Hidden Person', json_encode($this->tool($name, $in)), $name);
        }
        $this->assertSame([1, '₹10,000'], array_values(array_intersect_key($this->tool('find_leads'), ['total_found' => 1, 'total_amount' => 1])));
        $this->assertSame(1, $this->tool('find_quotations', ['status' => 'sent'])['total_found']);
        $this->assertSame('₹2,000', $this->tool('find_payments')['received']);
        $this->assertSame(0, $this->tool('find_leads', ['text' => 'Hidden'])['total_found']);
        $this->assertSame(0, $this->tool('find_payments', ['text' => 'Hidden'])['total_found']);
        // A hidden lead and a missing one look the same.
        $this->assertSame($this->tool('lead_details', ['lead_id' => 999999]), $this->tool('lead_details', ['lead_id' => $this->hidden->id]));
        $this->assertTrue($this->tool('propose_action', ['lead_id' => $this->hidden->id, 'action' => 'note', 'text' => 'x'])['error']);

        $this->on($this->admin);
        $this->assertSame(2, $this->tool('find_leads')['total_found']);
        $this->assertSame('Hidden Person', $this->tool('lead_details', ['lead_id' => $this->hidden->id])['customer']['name']);
        $this->on($this->company('Second Movers', 'admin@second.test'));
        $this->assertSame(0, $this->tool('find_leads')['total_found']);
        $this->assertTrue($this->tool('lead_details', ['lead_id' => $this->mine->id])['error']);
    }

    public function test_tools_are_limited_in_size_and_refuse_strange_input(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->mine->log('note', str_repeat('long text ', 400));
            $this->lead(['name' => "Lead {$i}", 'phone' => '98000000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)]);
        }
        $all = $this->tool('find_leads', ['sort' => 'value']);
        $this->assertSame([22, 15], [$all['total_found'], count($all['leads'])]);
        [$json] = (new AssistantTools($this->admin))->run('lead_details', ['lead_id' => $this->mine->id]);
        $this->assertLessThan(15000, strlen($json));
        $this->assertTrue($this->tool('find_leads', ['created_from' => "2026-01-01' or 1=1"])['error']);
        $this->assertTrue($this->tool('find_leads', ['stage' => 'Nowhere'])['error']);
        $this->assertTrue($this->tool('delete_leads')['error']);
        $this->assertSame(0, $this->tool('find_leads', ['text' => "' or 1=1 --"])['total_found']);
    }

    public function test_a_question_uses_tools_and_proposes_without_changing_anything(): void
    {
        $this->on($this->sales);
        $this->claudeSays(self::calls(['find_leads', ['text' => 'Asha']], ['my_tasks']), self::calls(['propose_action', ['lead_id' => $this->mine->id, 'action' => 'note', 'text' => 'Wants evening calls']], ['propose_action', ['lead_id' => $this->hidden->id, 'action' => 'note', 'text' => 'x']]),
            "Here is [Asha Nair](/leads/{$this->mine->id}).");
        $r = $this->postJson('/assistant', ['question' => 'Note that Asha wants evening calls'])->assertOk();
        $this->assertCount(1, $r->json('actions'));
        $this->assertSame(0, $this->mine->activities()->where('type', 'note')->count());

        $sent = Http::recorded()->map(fn ($p) => $p[0])->values();
        $last = json_decode($sent[2]->body());
        // The model's own turn goes back unchanged, and an empty input stays an object.
        $this->assertSame(['thinking', 'abc'], [$last->messages[1]->content[0]->type, $last->messages[1]->content[0]->signature]);
        $this->assertStringContainsString('"name":"my_tasks","input":{}', $sent[2]->body());
        $this->assertCount(2, $last->messages[2]->content);
        $this->assertTrue($last->messages[4]->content[1]->is_error);
        $this->assertSame(json_decode($sent[0]->body())->tools == $last->tools, true);
        $this->assertStringNotContainsString('Hidden Person', $sent[2]->body());

        $id = $r->json('actions.0.id');
        $this->on($this->admin)->postJson("/assistant/actions/{$id}")->assertForbidden();
        $this->on($this->sales)->postJson("/assistant/actions/{$id}", ['text' => 'Call after 6 pm'])->assertOk();
        $this->postJson("/assistant/actions/{$id}")->assertStatus(422);
        $this->assertSame(['Call after 6 pm'], $this->mine->activities()->where('type', 'note')->pluck('body')->all());
        $this->get('/assistant')->assertInertia(fn ($p) => $p->has('messages', 2)->where('messages.1.actions.0.status', 'done'));
        $this->on($this->admin)->get('/assistant')->assertInertia(fn ($p) => $p->has('messages', 0));
    }

    private function action(string $type, array $data, ?Lead $lead = null): AssistantAction
    {
        $m = AssistantMessage::create(['user_id' => auth()->id(), 'role' => 'assistant', 'body' => 'x']);

        return AssistantAction::create(['user_id' => auth()->id(), 'message_id' => $m->id, 'lead_id' => ($lead ?? $this->mine)->id, 'type' => $type, 'data' => $data]);
    }

    public function test_permission_and_values_are_checked_again_when_the_button_is_pressed(): void
    {
        $this->on($this->sales);
        $note = $this->action('note', ['text' => 'x']);
        $old = $this->action('follow_up', ['when' => '2020-01-01 10:00']);
        $lost = $this->action('stage', ['stage' => 'Lost']);
        $this->mine->update(['owner_id' => $this->admin->id]);
        $this->postJson("/assistant/actions/{$note->id}")->assertStatus(422)->assertJson(['message' => 'There is no such lead.']);
        $this->assertSame('waiting', $note->fresh()->status);
        $this->mine->update(['owner_id' => $this->sales->id]);
        $this->postJson("/assistant/actions/{$old->id}")->assertStatus(422);
        $this->postJson("/assistant/actions/{$lost->id}")->assertStatus(422);
        $this->assertSame('open', $this->mine->fresh()->stage->kind);

        $task = $this->action('task', ['text' => 'Call Asha', 'when' => now()->addDay()->format('Y-m-d H:i')]);
        $this->postJson("/assistant/actions/{$task->id}", ['text' => 'Call Asha at 6', 'when' => 'ignored'])->assertOk();
        $this->assertSame(['Call Asha at 6', $this->sales->id], [Task::first()->title, Task::first()->assignee_id]);
        $this->postJson("/assistant/actions/{$note->id}/dismiss")->assertOk();
        $this->postJson("/assistant/actions/{$note->id}")->assertStatus(422);
    }

    public function test_messages_are_sent_only_when_whatsapp_and_email_allow_it(): void
    {
        $this->on($this->sales);
        $wa = $this->action('whatsapp', ['text' => 'Hello Asha']);
        $this->postJson("/assistant/actions/{$wa->id}")->assertStatus(422);
        $chat = $this->chat($this->mine, ['last_in_at' => now()->subDays(2)]);
        $this->postJson("/assistant/actions/{$wa->id}")->assertStatus(422);
        $chat->update(['last_in_at' => now()]);
        $this->postJson("/assistant/actions/{$wa->id}", ['text' => 'Hello Asha ji'])->assertOk();
        $this->postJson("/assistant/actions/{$wa->id}")->assertStatus(422);
        $this->assertSame([['text' => 'Hello Asha ji', 'by' => 'person', 'buttons' => []]], $this->sender->sent);
        $mail = $this->action('email', ['subject' => 'Your move', 'text' => 'Hello']);
        $this->postJson("/assistant/actions/{$mail->id}")->assertStatus(422);
        $this->assertSame('waiting', $mail->fresh()->status);
    }

    public function test_a_question_that_goes_round_and_round_stops(): void
    {
        $this->claudeSays(...array_fill(0, 6, self::calls(['find_leads', []])));
        $this->postJson('/assistant', ['question' => 'x'])->assertStatus(422);
        Http::assertSentCount(6);
        $this->assertSame(0, AssistantMessage::count());
    }
}
