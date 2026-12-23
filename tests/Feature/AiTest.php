<?php

namespace Tests\Feature;

use App\Models\AiCall;
use App\Models\Connection;
use App\Models\LeadSummary;
use App\Services\Ai;
use App\Support\AiProblem;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\WithAi;
use Tests\TestCase;

class AiTest extends TestCase
{
    use WithAi;

    private function ask(array $o = []): object
    {
        return Ai::ask('summary', 'Be short.', [['role' => 'user', 'content' => 'Hello']], $o);
    }

    private function kind(callable $do): string
    {
        try {
            $do();
        } catch (AiProblem $e) {
            return $e->kind;
        }

        return 'none';
    }

    public function test_the_key_is_tested_with_a_free_request_and_kept_secret(): void
    {
        Http::fake(['api.anthropic.com/v1/models/*' => Http::sequence()->push(['id' => 'x'])->push(['error' => ['type' => 'authentication_error']], 401)]);
        $form = fn (array $c = []) => ['active' => true, 'config' => ['key' => 'sk-ant-hidden', 'model' => 'claude-sonnet-5-6', 'limit' => '2000', 'rate' => '90', ...$c]];
        $this->post('/connections/claude', $form(['model' => 'gpt']))->assertSessionHasErrors('config.model');
        $this->post('/connections/claude', $form(['limit' => 'a lot']))->assertSessionHas('error');
        Http::assertNothingSent();
        $this->post('/connections/claude', $form())->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.anthropic.com/v1/models/claude-sonnet-5-6' && $r->hasHeader('x-api-key', 'sk-ant-hidden') && $r->hasHeader('anthropic-version'));
        $this->assertStringContainsString('did not accept', $this->post('/connections/claude', $form())->getSession()->get('error'));
        $this->get('/connections')->assertOk()->assertSee('Claude AI')->assertDontSee('sk-ant-hidden');
        $this->on($this->sales)->post('/connections/claude', $form())->assertForbidden();
    }

    public function test_a_request_follows_the_current_api_and_its_cost_is_logged(): void
    {
        $this->connectAi();
        $this->claudeSays('Hi', ['x' => 1]);
        $this->assertSame('Hi', $this->ask()->text);
        $body = $this->lastPrompt();
        $this->assertSame(['claude-opus-5-6', 'default', 'low', 'ephemeral'], [$body['model'], $body['fallbacks'], $body['output_config']['effort'], $body['system'][0]['cache_control']['type']]);
        foreach (['temperature', 'top_p', 'tool_choice', 'thinking'] as $old) {
            $this->assertArrayNotHasKey($old, $body);
        }
        Http::assertSent(fn (Request $r) => $r->hasHeader('anthropic-beta', 'server-side-fallback-2026-07-01'));
        $call = AiCall::first();
        // 1000 tokens in at $4 and 100 out at $20 a million, at 90 rupees: 0.54 rupees.
        $this->assertSame([540000, 1000, 100, $this->admin->id, 'done'], [$call->cost_micros, $call->input_tokens, $call->output_tokens, $call->user_id, $call->status]);
        $this->assertSame(['x' => 1], $this->ask(['schema' => ['type' => 'object']])->data);
    }

    public function test_each_model_that_took_part_is_charged_at_its_own_price(): void
    {
        $this->connectAi();
        $this->claudeSays(['content' => [['type' => 'text', 'text' => 'Hi']], 'model' => 'claude-opus-4-8', 'usage' => ['input_tokens' => 1000, 'output_tokens' => 100, 'iterations' => [
            ['type' => 'message', 'model' => 'claude-opus-5-6', 'input_tokens' => 1000, 'output_tokens' => 0], ['type' => 'fallback_message', 'model' => 'claude-opus-4-8', 'input_tokens' => 1000, 'output_tokens' => 100]]]]);
        $this->ask();
        $this->assertSame([360000 + 675000, 'claude-opus-4-8'], [AiCall::first()->cost_micros, AiCall::first()->model]);
    }

    public function test_nothing_is_sent_once_the_monthly_limit_could_be_passed(): void
    {
        $this->connectAi(['limit' => '20']);
        $this->claudeSays('One', 'Two', 'Three');
        $this->assertSame('One', $this->ask()->text);
        // 20 rupees less 0.54 leaves room for one more request of at most about 11 rupees, but not beside one that is still running.
        AiCall::create(['feature' => 'summary', 'model' => 'claude-opus-5-6', 'cost_micros' => 10_000_000]);
        $this->assertSame('limit', $this->kind(fn () => $this->ask()));
        AiCall::create(['feature' => 'summary', 'model' => 'claude-opus-5-6', 'cost_micros' => 10_000_000]);
        $this->assertStringContainsString('₹20', Ai::problem());
        Http::assertSentCount(1);
        $this->travelTo(now()->startOfMonth()->addMonth()->addHour());
        $this->assertNull(Ai::problem());
        $this->assertSame('Two', $this->ask()->text);
    }

    public function test_one_company_does_not_use_the_key_or_limit_of_another(): void
    {
        $this->connectAi(['limit' => '1']);
        AiCall::create(['feature' => 'summary', 'model' => 'x', 'cost_micros' => 5_000_000]);
        $this->on($this->company('Second Movers', 'admin@second.test'));
        Http::fake();
        $this->assertSame('off', $this->kind(fn () => $this->ask()));
        Http::assertNothingSent();
        $this->assertSame(0, Ai::spent());
        $this->get('/ai/usage')->assertOk()->assertInertia(fn ($p) => $p->where('spent', 0));
    }

    public function test_busy_is_tried_again_but_a_wrong_key_and_a_timeout_are_not(): void
    {
        Sleep::fake();
        $c = $this->connectAi();
        Http::fake(['*' => Http::sequence()->push(['error' => ['type' => 'overloaded_error']], 529)->push(['error' => []], 429, ['retry-after' => '3'])->push(self::message('Hi'))
            ->push(['error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401)]);
        $this->assertSame('Hi', $this->ask()->text);
        Sleep::assertSleptTimes(2);
        $this->assertSame('failed', $this->kind(fn () => $this->ask()));
        Http::assertSentCount(4);
        $this->assertStringContainsString('did not accept', $c->fresh()->last_error);
        $this->assertSame(['done', 'failed'], AiCall::orderBy('id')->pluck('status')->all());
        $this->assertSame(0, AiCall::latest('id')->value('cost_micros'));
    }

    public function test_a_timeout_stays_counted_and_no_connection_does_not(): void
    {
        $this->connectAi();
        $errors = ['cURL error 28: Operation timed out', 'cURL error 6: Could not resolve host'];
        Http::fake(function () use (&$errors) {
            throw new \Illuminate\Http\Client\ConnectionException(array_shift($errors));
        });
        $this->assertSame('busy', $this->kind(fn () => $this->ask()));
        $this->assertGreaterThan(1_000_000, Ai::spent());
        AiCall::query()->delete();
        $this->assertSame('busy', $this->kind(fn () => $this->ask()));
        $this->assertSame(0, Ai::spent());
    }

    public function test_unfinished_and_declined_answers_are_never_used(): void
    {
        $this->connectAi();
        $this->claudeSays(self::message('half an ans', 'max_tokens'), self::message('', 'refusal'), self::message('{"a":', 'schema_enforcement_failed'), ['a' => 1], self::message('not json'));
        $this->assertSame('failed', $this->kind(fn () => $this->ask()));
        $this->assertSame('refused', $this->kind(fn () => $this->ask()));
        $this->assertSame(['a' => 1], $this->ask(['schema' => ['type' => 'object']])->data);
        $this->assertSame('failed', $this->kind(fn () => $this->ask(['schema' => ['type' => 'object']])));
    }

    public function test_haiku_gets_no_second_model(): void
    {
        $this->connectAi(['model' => 'claude-haiku-5-5']);
        $this->claudeSays('Hi');
        $this->ask();
        $this->assertArrayNotHasKey('fallbacks', $this->lastPrompt());
        $this->assertSame(['claude-opus-5-6', 540000], [AiCall::first()->model, AiCall::first()->cost_micros]);
    }

    public function test_pages_open_without_a_key_and_only_for_the_right_people(): void
    {
        Http::fake();
        $lead = $this->lead();
        foreach (['/ai', '/ai/log', '/ai/usage', '/ai/usage?month=2026-01', '/replies', '/assistant', '/bots', "/leads/{$lead->id}"] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/ai')->assertInertia(fn ($p) => $p->component('Ai/Agent', false)->where('problem', fn ($t) => str_contains($t, 'not connected')));
        $this->get("/leads/{$lead->id}")->assertInertia(fn ($p) => $p->where('extras.AiSummary.problem', fn ($t) => str_contains($t, 'not connected'))->where('extras.SuggestedReply', null));
        $this->post("/leads/{$lead->id}/ai-summary")->assertSessionHas('error');
        $this->postJson('/assistant', ['question' => 'Hello'])->assertStatus(422);
        $this->on($this->sales);
        foreach (['/ai', '/ai/log', '/ai/usage', '/bots'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->get('/assistant')->assertOk();
        $this->get('/replies')->assertOk();
        $this->on($this->user('manager', 'm@first.test'))->get('/ai')->assertOk();
        $this->post('/ai/agent', [])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_a_summary_is_made_only_when_asked_and_only_for_leads_the_person_may_see(): void
    {
        $this->connectAi();
        $this->claudeSays(['summary' => 'Asha moves from Gurugram to Pune.', 'next_step' => 'Call about the date.']);
        $lead = $this->lead();
        $other = $this->user('sales', 'other@first.test');
        $this->get("/leads/{$lead->id}")->assertOk();
        Http::assertNothingSent();
        $this->on($other)->post("/leads/{$lead->id}/ai-summary")->assertForbidden();
        $this->on($this->sales)->post("/leads/{$lead->id}/ai-summary")->assertSessionMissing('error');
        $this->get("/leads/{$lead->id}")->assertInertia(fn ($p) => $p->where('extras.AiSummary.made.next_step', 'Call about the date.'));
        $this->assertSame(1, LeadSummary::count());
        $this->assertSame($lead->id, AiCall::first()->lead_id);
        $this->assertStringNotContainsString('sk-ant', json_encode(DB::table('ai_calls')->get()));
    }

    public function test_the_agent_settings_are_checked(): void
    {
        $data = ['active' => true, 'mode' => 'auto', 'hours' => 'open', 'days' => [1, 2], 'opens' => '09:00', 'closes' => '18:00', 'max_replies' => 5, 'facts' => 'x', 'handover_text' => ''];
        $this->post('/ai/agent', [...$data, 'closes' => '08:00'])->assertSessionHasErrors('closes');
        $this->post('/ai/agent', [...$data, 'handover_text' => 'We will send the price.'])->assertSessionHasErrors('handover_text');
        $this->post('/ai/agent', $data)->assertSessionHas('success');
        $this->post('/ai/agent', [...$data, 'max_replies' => 6])->assertSessionHas('success');
        $this->assertSame([1, 6], [\App\Models\AiAgent::count(), \App\Models\AiAgent::first()->max_replies]);
        $this->travelTo('2026-12-28 10:00:00'); // a Monday
        $this->assertTrue(\App\Models\AiAgent::current()->onDuty());
        $this->travelTo('2026-12-28 20:00:00');
        $this->assertFalse(\App\Models\AiAgent::current()->onDuty());
        $this->assertNull(Connection::for('claude'));
    }
}
