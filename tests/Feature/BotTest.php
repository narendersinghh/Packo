<?php

namespace Tests\Feature;

use App\Events\WhatsAppReceived;
use App\Jobs\AnswerChat;
use App\Models\Bot;
use App\Models\BotRun;
use App\Models\Task;
use App\Models\WaMessage;
use App\Services\BotFlow;
use App\Services\ChatAnswers;
use Illuminate\Support\Facades\Http;
use Tests\Support\WithAi;
use Tests\TestCase;

class BotTest extends TestCase
{
    use WithAi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeWhatsApp();
        Http::fake();
    }

    private function steps(): array
    {
        return [
            ['id' => 's1', 'type' => 'message', 'text' => 'Hello {name}', 'next' => 's2'],
            ['id' => 's2', 'type' => 'question', 'text' => 'Where to?', 'buttons' => [], 'field' => 'drop_city', 'next' => 's3'],
            ['id' => 's3', 'type' => 'branch', 'field' => 'drop_city', 'test' => 'contains', 'value' => 'pune', 'yes' => 's4', 'no' => 's8'],
            ['id' => 's4', 'type' => 'tag', 'tag' => 'Pune', 'next' => 's5'],
            ['id' => 's5', 'type' => 'question', 'text' => 'Lift?', 'field' => 'pickup_lift', 'buttons' => [['label' => 'Yes', 'next' => 's6'], ['label' => 'No', 'next' => 's6']]],
            ['id' => 's6', 'type' => 'wait', 'minutes' => 30, 'next' => 's7'],
            ['id' => 's7', 'type' => 'person', 'text' => 'A colleague will continue.'],
            ['id' => 's8', 'type' => 'end', 'text' => 'Sorry, we only go to Pune.'],
        ];
    }

    private function bot(array $data = []): Bot
    {
        return Bot::create(['name' => 'Welcome', 'starts' => 'new_chat', 'steps' => $this->steps(), 'active' => true, ...$data]);
    }

    public function test_a_flow_runs_from_the_first_message_to_a_person(): void
    {
        $this->bot();
        $lead = $this->lead(['drop_city' => null]);
        $chat = $this->chat($lead);
        $this->customerWrites($chat, 'Hi');
        $this->assertSame(['Hello Asha Nair', 'Where to?'], $this->texts());
        $this->assertSame('bot', $chat->fresh()->mode);
        $this->customerWrites($chat, 'Pune');
        $this->assertSame('Pune', $lead->fresh()->drop_city);
        $this->assertSame(['Pune'], $lead->fresh()->tags);
        $this->assertSame(['Yes', 'No'], $this->sender->sent[2]['buttons']);
        $this->customerWrites($chat, 'maybe');
        $this->assertStringStartsWith('Sorry, I did not understand', $this->sender->sent[3]['text']);
        $this->customerWrites($chat, '2');
        $this->assertFalse($lead->fresh()->pickup_lift);
        $this->assertCount(4, $this->sender->sent);

        // The wait: nothing happens early, and only once when the time is over.
        ChatAnswers::handle($chat->id, null);
        $this->assertCount(4, $this->sender->sent);
        $this->travel(31)->minutes();
        AnswerChat::dispatch($chat->id);
        AnswerChat::dispatch($chat->id);
        $this->assertSame('A colleague will continue.', $this->sender->sent[4]['text']);
        $this->assertCount(5, $this->sender->sent);
        $this->assertSame('person', $chat->fresh()->mode);
        $this->assertSame([$this->sales->id, $lead->id], [Task::first()->assignee_id, Task::first()->lead_id]);
        // Finished flows do not start again for the same customer.
        $this->customerWrites($chat, 'Hello?');
        $this->assertCount(5, $this->sender->sent);
        $this->assertSame(1, BotRun::count());
    }

    public function test_a_message_delivered_twice_moves_the_flow_once(): void
    {
        $this->bot();
        $chat = $this->chat($this->lead(['drop_city' => null]));
        $first = $this->customerWrites($chat, 'Hi');
        event(new WhatsAppReceived($chat->fresh(), $first));
        $this->assertCount(2, $this->sender->sent);
        $second = $this->customerWrites($chat, 'Pune');
        event(new WhatsAppReceived($chat->fresh(), $second));
        $this->assertCount(3, $this->sender->sent);
        $this->customerWrites($chat, 'Yes');
        event(new WhatsAppReceived($chat->fresh(), $first));
        $this->assertSame([1, 3], [BotRun::count(), count($this->sender->sent)]);
    }

    public function test_after_a_restart_it_continues_without_sending_twice(): void
    {
        $this->bot();
        $chat = $this->chat($this->lead(['drop_city' => null]), ['mode' => 'bot']);
        $m = WaMessage::create(['chat_id' => $chat->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'Hi']);
        // As if Packo stopped after the greeting went out and before that was saved.
        $run = BotRun::create(['bot_id' => Bot::first()->id, 'chat_id' => $chat->id, 'active_chat' => $chat->id, 'from_message_id' => $m->id, 'last_message_id' => $m->id, 'steps' => $this->steps(), 'state' => BotFlow::start($this->steps()), 'sending' => 'step 1']);
        ChatAnswers::handle($chat->id, $m->id);
        $this->assertSame(['Where to?'], $this->texts());
        $this->assertSame(['s2', 'answer'], [$run->fresh()->state['step'], $run->fresh()->state['waiting']]);
        // The schedule finds flows that stopped halfway or whose time has come.
        $this->travel(24)->hours();
        $this->artisan('schedule:test', ['--name' => 'continue-bot-flows']);
        $this->assertSame(['no_answer', 'person'], [$run->fresh()->ended_reason, $chat->fresh()->mode]);
        $this->assertCount(1, $this->sender->sent);
    }

    public function test_it_ends_when_a_person_takes_over_or_writes(): void
    {
        $this->bot();
        $one = $this->chat($this->lead(['drop_city' => null]));
        $this->customerWrites($one, 'Hi');
        $one->update(['mode' => 'person']);
        $this->customerWrites($one, 'Pune');
        $two = $this->chat(null, ['phone' => '919000000002']);
        $this->customerWrites($two, 'Hi');
        WaMessage::create(['chat_id' => $two->id, 'direction' => 'out', 'sender' => 'person', 'body' => 'Hello']);
        $this->customerWrites($two, 'Pune');
        $this->assertCount(4, $this->sender->sent);
        $this->assertSame(['person', 'person'], BotRun::orderBy('id')->pluck('ended_reason')->all());
        $this->assertSame('person', $two->fresh()->mode);
    }

    public function test_words_start_a_flow_only_when_no_person_is_talking(): void
    {
        $this->bot(['starts' => 'keyword', 'keywords' => ['Move', 'shift']]);
        $chat = $this->chat($this->lead());
        $this->customerWrites($chat, 'hello');
        $this->assertCount(0, $this->sender->sent);
        $this->customerWrites($chat, ' MOVE ');
        $this->assertCount(2, $this->sender->sent);
        $busy = $this->chat(null, ['phone' => '919000000002']);
        WaMessage::create(['chat_id' => $busy->id, 'direction' => 'out', 'sender' => 'person', 'body' => 'Hello']);
        $this->customerWrites($busy, 'move');
        $this->assertCount(2, $this->sender->sent);
    }

    public function test_dead_ends_and_endless_loops_are_found(): void
    {
        $text = fn (array $steps) => implode(' ', array_column(BotFlow::problems($steps), 'text'));
        $m = fn (string $id, ?string $next) => ['id' => $id, 'type' => 'message', 'text' => 'x', 'next' => $next];
        $q = fn (string $id, ?string $next) => ['id' => $id, 'type' => 'question', 'text' => 'x', 'buttons' => [], 'next' => $next];
        $end = ['id' => 's9', 'type' => 'end'];
        $this->assertSame([], BotFlow::problems($this->steps()));
        $this->assertStringContainsString('Step 1: choose the step', $text([$m('s1', null)]));
        $this->assertStringContainsString('Step 1: choose the step', $text([$m('s1', 'gone')]));
        $this->assertStringContainsString('circle without waiting', $text([$m('s1', 's2'), ['id' => 's2', 'type' => 'wait', 'minutes' => 5, 'next' => 's1']]));
        $this->assertStringContainsString('never leave', $text([$q('s1', 's2'), $m('s2', 's1')]));
        $this->assertStringContainsString('never used', $text([$m('s1', 's9'), $end, $m('s3', 's9')]));
        $menu = [$q('s1', 's2'), ['id' => 's2', 'type' => 'branch', 'field' => 'answer', 'test' => 'is', 'value' => 'stop', 'yes' => 's9', 'no' => 's1'], $end];
        $this->assertSame([], BotFlow::problems($menu));
        // Even if a circle got through, a chat stops after a fixed number of steps.
        $loop = [$m('s1', 's1')];
        $state = BotFlow::start($loop);
        for ($i = 0; $i <= BotFlow::MOST_STEPS; $i++) {
            [$state, $do] = BotFlow::step($loop, $state);
        }
        $this->assertSame([['do' => 'person', 'reason' => 'stuck']], $do);
    }

    public function test_the_editor_saves_checks_and_switches_on(): void
    {
        $this->post('/bots', ['name' => 'Move', 'example' => true]);
        $bot = Bot::first();
        $this->assertSame([], BotFlow::problems($bot->steps));
        $this->get('/bots')->assertOk();
        $this->get("/bots/{$bot->id}")->assertOk();
        $this->post("/bots/{$bot->id}/active", ['active' => true])->assertSessionHas('success');
        $second = $this->bot(['active' => false]);
        $this->post("/bots/{$second->id}/active", ['active' => true])->assertSessionHas('error');

        $save = ['name' => 'Move', 'starts' => 'new_chat', 'keywords' => []];
        $this->put("/bots/{$bot->id}", $save + ['steps' => [['id' => 's1', 'type' => 'message', 'text' => '']]])->assertSessionHasErrors('steps.0.text');
        $this->put("/bots/{$bot->id}", $save + ['steps' => [['id' => 's1', 'type' => 'question', 'text' => 'x', 'buttons' => [['label' => 'A'], ['label' => 'a']]]]])->assertSessionHasErrors('steps.0.buttons');
        $this->put("/bots/{$bot->id}", $save + ['steps' => [['id' => 's1', 'type' => 'question', 'text' => 'x', 'field' => 'owner_id']]])->assertSessionHasErrors('steps.0.field');
        $foreign = $this->company('Second Movers', 'admin@second.test');
        $this->on($foreign)->get("/bots/{$bot->id}")->assertNotFound();
        $this->on($this->admin);
        $this->put("/bots/{$bot->id}", $save + ['steps' => [['id' => 's1', 'type' => 'assign', 'user' => $foreign->id, 'next' => 's1']]])->assertSessionHasErrors('steps.0.user');
        // A flow that is on goes off when a change breaks it.
        $this->put("/bots/{$bot->id}", $save + ['steps' => [['id' => 's1', 'type' => 'message', 'text' => 'Hi', 'next' => null, 'evil' => 'x']]])->assertSessionHas('error');
        $this->assertFalse($bot->fresh()->active);
        $this->assertArrayNotHasKey('evil', $bot->fresh()->steps[0]);
        $this->on($this->sales)->post('/bots', ['name' => 'x'])->assertForbidden();
        $this->post('/bots/test', ['steps' => []])->assertForbidden();
    }

    public function test_the_test_chat_sends_and_saves_nothing(): void
    {
        $r = $this->postJson('/bots/test', ['steps' => $this->steps()])->assertOk();
        $this->assertSame(['Hello Asha', 'Where to?'], array_column($r->json('out'), 'text'));
        $r = $this->postJson('/bots/test', ['steps' => $this->steps(), 'state' => $r->json('state'), 'known' => $r->json('known'), 'answer' => 'Pune'])->assertOk();
        $this->assertStringContainsString('Saves Drop city: Pune', json_encode($r->json('out')));
        $r = $this->postJson('/bots/test', ['steps' => $this->steps(), 'state' => $r->json('state'), 'known' => $r->json('known'), 'answer' => 'Yes'])->assertOk();
        $this->assertTrue($r->json('over'));
        $this->assertSame([], $this->sender->sent);
        $this->assertSame([0, 0, 0], [BotRun::count(), Task::count(), \App\Models\Lead::count()]);
        // A circle ends the test instead of running forever.
        $this->postJson('/bots/test', ['steps' => [['id' => 's1', 'type' => 'tag', 'tag' => 'x', 'next' => 's1']]])->assertOk()->assertJson(['over' => true]);
        $this->postJson('/bots/check', ['steps' => [['id' => 's1', 'type' => 'tag', 'tag' => 'x', 'next' => 's1']]])->assertOk()->assertJsonPath('0.step', 's1');
    }

    public function test_the_check_keeps_up_while_a_step_is_still_empty(): void
    {
        // One empty text used to stop the check, so the page kept showing problems that were already solved.
        $steps = [['id' => 's1', 'type' => 'branch', 'field' => 'answer', 'test' => 'is', 'value' => null, 'yes' => 's2', 'no' => 's3'], ['id' => 's2', 'type' => 'message', 'text' => null, 'next' => null], ['id' => 's3', 'type' => 'end', 'text' => null]];
        $this->assertSame(['Step 1: write the value to look for.', 'Step 2: write the text.', 'Step 2: choose the step for "Then". The chat would stop here.'],
            array_column($this->postJson('/bots/check', ['steps' => $steps])->assertOk()->json(), 'text'));
        $steps[1] = ['id' => 's2', 'type' => 'question', 'text' => 'x', 'buttons' => [['label' => 'A', 'next' => 's3'], ['label' => null, 'next' => null]]];
        $this->assertSame(['Step 1: write the value to look for.', 'Step 2: every button needs a word on it.', 'Step 2: choose the step for "Button 2". The chat would stop here.'],
            array_column($this->postJson('/bots/check', ['steps' => $steps])->assertOk()->json(), 'text'));
        $this->postJson('/bots/check', ['steps' => 'x'])->assertStatus(422);
    }

    public function test_assigning_in_turn_keeps_an_owner_who_is_already_there(): void
    {
        $steps = [['id' => 's1', 'type' => 'assign', 'user' => null, 'next' => 's2'], ['id' => 's2', 'type' => 'end', 'text' => null]];
        $this->bot(['steps' => $steps]);
        $lead = $this->lead();
        $this->customerWrites($this->chat($lead), 'Hi');
        $this->assertSame($this->sales->id, $lead->fresh()->owner_id);
        $free = $this->chat(null, ['phone' => '919000000002']);
        $this->customerWrites($free, 'Hi');
        $this->assertSame([$this->sales->id, 'finished'], [$free->fresh()->assignee_id, BotRun::latest('id')->value('ended_reason')]);
    }
}
