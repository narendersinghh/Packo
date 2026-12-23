<?php

namespace App\Connections {
    use App\Models\Connection;
    use App\Models\HookEvent;
    use App\Services\Leads;
    use Illuminate\Http\Request;

    class TestService extends Provider
    {
        public function label(): string { return 'Test service'; }

        public function group(): string { return 'Leads'; }

        public function about(): string { return 'For tests.'; }

        public function fields(): array { return ['key' => ['label' => 'Key', 'secret' => true, 'required' => true], 'city' => ['label' => 'City']]; }

        public function hasHook(): bool { return true; }

        public function check(Connection $c): void
        {
            if ($c->get('key') === 'wrong') {
                throw new \RuntimeException('That key is not right.');
            }
        }

        public function authentic(Request $request, Connection $c): bool { return hash_equals((string) $c->get('key'), (string) $request->header('X-Key')); }

        public function events(Request $request, Connection $c): array { return array_map(fn ($e) => [$e['id'], $e], $request->input('events')); }

        public function handle(HookEvent $event, Connection $c): ?int { return Leads::create(['name' => $event->payload['name'], 'phone' => '9876500001'])->id; }
    }
}

namespace Tests\Feature {
    use App\Models\Connection;
    use App\Models\HookEvent;
    use App\Models\Lead;
    use Illuminate\Support\Facades\DB;
    use Tests\TestCase;

    class ConnectionTest extends TestCase
    {
        public function test_keys_are_encrypted_checked_and_never_sent_back(): void
        {
            $this->post('/connections/test-service', ['active' => true, 'config' => ['key' => '', 'city' => 'Pune']])->assertSessionHasErrors('config.key');
            $this->post('/connections/test-service', ['active' => true, 'config' => ['key' => 'wrong', 'city' => 'Pune']])->assertSessionHas('error', 'That key is not right.');
            $this->post('/connections/test-service', ['active' => true, 'config' => ['key' => 'very-secret', 'city' => 'Pune']])->assertSessionHas('success');
            $this->post('/connections/test-service', ['active' => true, 'config' => ['key' => '', 'city' => 'Delhi']])->assertSessionHas('success');
            $c = Connection::for('test-service');
            $this->assertSame(['very-secret', 'Delhi'], [$c->get('key'), $c->get('city')]);
            $this->assertStringNotContainsString('very-secret', json_encode(DB::table('connections')->first()).json_encode(DB::table('audit_logs')->get()));
            $this->get('/connections')->assertOk()->assertDontSee('very-secret');
            $this->on($this->sales)->get('/connections')->assertForbidden();
            $this->post('/connections/test-service', ['active' => false, 'config' => []])->assertForbidden();
        }

        public function test_a_call_is_checked_saved_once_and_handled_for_the_right_company(): void
        {
            $this->post('/connections/test-service', ['active' => true, 'config' => ['key' => 'k1']]);
            $c = Connection::for('test-service');
            $url = parse_url($c->hookUrl(), PHP_URL_PATH);
            $body = ['events' => [['id' => 'a', 'name' => 'Asha'], ['id' => 'b', 'name' => 'Ravi']]];
            $first = $this->admin->company_id;
            $this->on($this->company('Second Movers', 'admin@second.test'));
            auth()->logout();
            app(\App\Support\Tenant::class)->set(null);

            $this->postJson($url, $body, ['X-Key' => 'no'])->assertUnauthorized();
            $this->postJson($url, $body, ['X-Key' => 'k1'])->assertOk();
            $this->postJson($url, $body, ['X-Key' => 'k1'])->assertOk();
            $this->postJson('/hooks/test-service/'.str_repeat('x', 48), $body, ['X-Key' => 'k1'])->assertNotFound();

            $this->assertSame([$first, $first], DB::table('leads')->pluck('company_id')->all());
            $this->on($this->admin);
            $this->assertSame(['done', 'done'], HookEvent::pluck('status')->all());
            $this->assertStringNotContainsString('Asha', DB::table('hook_events')->value('payload'));
            $c->update(['active' => false]);
            $this->postJson($url, ['events' => [['id' => 'c', 'name' => 'X']]], ['X-Key' => 'k1'])->assertNotFound();
            $this->assertSame(2, Lead::count());
        }
    }
}
