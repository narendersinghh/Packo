<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\CallDevice;
use App\Models\CallTag;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Services\CallQueue;
use App\Services\CallTags;
use App\Support\CallConsent;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CallTrackerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-28 12:00:00'));
    }

    private function pair(?User $user = null): string
    {
        $code = $this->on($user ?? $this->sales)->postJson('/calls/phones/code')->assertOk()->json('code');
        $this->away();

        return $this->postJson('/device/v1/pair', ['code' => $code, 'name' => 'Work phone', 'app_version' => '1.0', 'consent' => true, 'consent_version' => CallConsent::current()])->assertCreated()->json('token');
    }

    /** The phone has no session and no company until its token is read. */
    private function away(): void
    {
        auth()->logout();
        auth()->forgetGuards();
        app(Tenant::class)->set(null);
    }

    private function phone(string $token, string $method, string $path, array $data = [], array $headers = []): TestResponse
    {
        $this->away();

        return $this->json($method, "/device/v1/{$path}", $data, ['Authorization' => "Bearer {$token}", ...$headers]);
    }

    /** What the app does: hide the number, have it signed, uncover the tag. */
    private function tag(string $token, string $number): string
    {
        $key = $this->phone($token, 'GET', 'me')->assertOk()->json('key');
        $n = gmp_init($key['n'], 16);
        $e = gmp_init($key['e'], 16);
        $r = gmp_random_range(2, gmp_sub($n, 1));
        $point = gmp_init(bin2hex(CallTags::point($number)), 16);
        $hidden = gmp_mod(gmp_mul($point, gmp_powm($r, $e, $n)), $n);
        $raw = fn ($v) => hex2bin(str_pad(gmp_strval($v, 16), 512, '0', STR_PAD_LEFT));
        $signed = $this->phone($token, 'POST', 'check', ['values' => [base64_encode($raw($hidden))]])->assertOk()->json('values.0');
        $s = gmp_mod(gmp_mul(gmp_init(bin2hex(base64_decode($signed)), 16), gmp_invert($r, $n)), $n);
        $this->assertSame(0, gmp_cmp(gmp_powm($s, $e, $n), $point));

        return CallTags::fromSignature($raw($s));
    }

    private function send(string $token, array ...$calls): TestResponse
    {
        return $this->phone($token, 'POST', 'calls', ['calls' => array_map(fn ($c) => ['id' => md5($c['id']), 'tag' => $c['tag'], 'type' => $c['type'] ?? 'outgoing', 'started_at' => Carbon::parse($c['at'])->getTimestampMs(), 'duration_sec' => $c['sec'] ?? 0], $calls)]);
    }

    private function vector(): array
    {
        return parse_ini_file(base_path('android/app/src/test/resources/vector.properties'), false, INI_SCANNER_RAW);
    }

    public function test_the_tag_is_worked_out_the_same_way_as_in_the_app(): void
    {
        $v = $this->vector();
        $this->assertSame($v['point'], bin2hex(CallTags::point($v['number'])));
        $signature = gmp_strval(gmp_powm(gmp_init($v['point'], 16), gmp_init($v['d'], 16), gmp_init($v['n'], 16)), 16);
        $this->assertSame($v['tag'], CallTags::fromSignature(hex2bin(str_pad($signature, 512, '0', STR_PAD_LEFT))));
    }

    public function test_the_app_shows_the_same_text_that_packo_keeps(): void
    {
        $xml = simplexml_load_file(base_path('android/app/src/main/res/values/strings.xml'));
        $texts = [];
        foreach ($xml->string as $s) {
            if (preg_match('/^consent_\d+$/', (string) $s['name'])) {
                $texts[] = stripslashes((string) $s);
            }
        }
        $this->assertSame(CallConsent::TEXTS[CallConsent::current()], $texts);
        $this->assertStringContainsString('CONSENT_VERSION = '.CallConsent::current(), file_get_contents(base_path('android/app/src/main/java/app/packo/calls/Api.kt')));
    }

    public function test_a_code_pairs_one_phone_once_and_the_token_is_kept_as_a_hash(): void
    {
        $code = $this->on($this->sales)->postJson('/calls/phones/code')->json('code');
        $form = ['code' => strtolower($code), 'name' => 'Work phone', 'consent' => true, 'consent_version' => 1];
        $this->away();
        $this->postJson('/device/v1/pair', [...$form, 'consent' => false])->assertUnprocessable();
        $this->postJson('/device/v1/pair', [...$form, 'consent_version' => 99])->assertUnprocessable();
        $this->postJson('/device/v1/pair', [...$form, 'code' => 'AAAA AAAA'])->assertUnprocessable();
        $token = $this->postJson('/device/v1/pair', $form)->assertCreated()->assertJson(['person' => 'Sales', 'company' => 'First Movers'])->json('token');
        $this->away();
        $this->postJson('/device/v1/pair', $form)->assertUnprocessable();

        $row = DB::table('call_devices')->first();
        $this->assertSame([hash('sha256', $token), 1, '2026-12-28 12:00:00'], [$row->token_hash, $row->consent_version, $row->consent_at]);
        $this->assertStringNotContainsString($token, json_encode([DB::table('audit_logs')->get(), $row]));
        $this->phone('wrong', 'GET', 'me')->assertUnauthorized();

        $late = $this->on($this->sales)->postJson('/calls/phones/code')->json('code');
        $this->travel(11)->minutes();
        $this->away();
        $this->postJson('/device/v1/pair', [...$form, 'code' => $late])->assertUnprocessable();
    }

    public function test_phones_are_listed_and_removed_by_their_owner_or_an_admin_only(): void
    {
        $token = $this->pair();
        $device = DB::table('call_devices')->value('id');
        $manager = $this->on($this->admin)->user('manager', 'manager@first.test');
        $this->on($this->sales)->get('/calls/phones')->assertOk()->assertInertia(fn ($p) => $p->component('Calls/Phones', false)->has('mine', 1)->where('team', null)->missing('mine.0.token_hash'));
        $this->on($this->admin)->get('/calls/phones')->assertInertia(fn ($p) => $p->has('mine', 0)->has('team', 1));
        $this->on($manager)->delete("/calls/phones/{$device}")->assertForbidden();
        $this->on($this->company('Second Movers', 'admin@second.test'))->delete("/calls/phones/{$device}")->assertNotFound();
        $this->phone($token, 'GET', 'me')->assertOk();
        $this->on($this->admin)->delete("/calls/phones/{$device}")->assertSessionHas('success');
        $this->phone($token, 'GET', 'me')->assertUnauthorized();

        $token = $this->pair();
        $this->phone($token, 'DELETE', 'pair')->assertNoContent();
        $this->phone($token, 'GET', 'me')->assertUnauthorized();
        $token = $this->pair();
        $this->on($this->admin);
        $this->sales->update(['active' => false]);
        $this->phone($token, 'GET', 'me')->assertUnauthorized();
    }

    public function test_the_phone_finds_leads_without_either_side_showing_numbers(): void
    {
        $this->lead(['phone' => '+91 90000 00001', 'alt_phone' => '090000-00002']);
        $this->lead(['phone' => '9000000003']);
        $token = $this->pair();
        $response = $this->phone($token, 'GET', 'leads')->assertOk()->assertJson(['complete' => true]);
        $list = array_map(bin2hex(...), str_split(base64_decode($response->json('tags')), 16));
        $this->assertCount(3, $list);
        $this->assertStringNotContainsString('9000000', $response->getContent());
        $this->assertContains($this->tag($token, '9000000001'), $list);
        $this->assertContains($this->tag($token, '9000000002'), $list);
        $this->assertNotContains($this->tag($token, '9811111111'), $list);
        $this->phone($token, 'GET', 'leads', [], ['If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);

        // A plain hash of the number is of no use without the key, and the key never leaves the server.
        $this->assertNotContains(substr(hash('sha256', '9000000001'), 0, 32), $list);
        $this->assertStringNotContainsString('PRIVATE', json_encode(DB::table('call_keys')->get()));

        $this->on($this->admin);
        Lead::where('phone', '9000000003')->first()->delete();
        Lead::first()->update(['alt_phone' => null]);
        $this->assertSame(1, strlen(base64_decode($this->phone($token, 'GET', 'leads')->json('tags'))) / 16);
        $this->phone($token, 'POST', 'check', ['values' => ['bm90IHZhbGlk']])->assertUnprocessable();
    }

    public function test_a_phone_cannot_try_out_many_numbers(): void
    {
        $token = $this->pair();
        $value = base64_encode(CallTags::point('9811111111'));
        foreach (range(1, 20) as $i) {
            $this->phone($token, 'POST', 'check', ['values' => array_fill(0, 50, $value)])->assertOk();
        }
        $this->phone($token, 'POST', 'check', ['values' => [$value]])->assertStatus(429);
    }

    public function test_calls_are_saved_once_and_only_for_leads_and_after_consent(): void
    {
        $lead = $this->lead();
        $token = $this->pair();
        $this->phone($token, 'GET', 'leads');
        $tag = $this->tag($token, '9000000001');
        $this->travelTo(Carbon::parse('2026-12-28 15:00:00'));
        $calls = [['id' => 'a', 'tag' => $tag, 'at' => '2026-12-28 13:00:00', 'sec' => 95], ['id' => 'b', 'tag' => $tag, 'at' => '2026-12-28 14:00:00'],
            ['id' => 'old', 'tag' => $tag, 'at' => '2026-12-28 09:00:00', 'sec' => 60], ['id' => 'private', 'tag' => str_repeat('a', 32), 'at' => '2026-12-28 13:30:00', 'sec' => 60]];
        $this->assertEquals([md5('a') => 'saved', md5('b') => 'saved', md5('old') => 'ignored', md5('private') => 'ignored'], $this->send($token, ...$calls)->assertOk()->json('results'));
        $this->assertEquals([md5('a') => 'repeat', md5('b') => 'repeat'], array_intersect_key($this->send($token, ...$calls)->json('results'), [md5('a') => 1, md5('b') => 1]));

        // Paired again: the ids are new and old calls are refused, so nothing is counted twice.
        $again = $this->pair();
        $this->assertSame([md5('new') => 'ignored'], $this->send($again, ['id' => 'new', 'tag' => $tag, 'at' => '2026-12-28 13:00:00', 'sec' => 95])->json('results'));
        CallDevice::withoutGlobalScopes()->latest('id')->first()->forceFill(['counts_from' => '2026-12-28 12:00:00'])->saveQuietly();
        $this->assertSame([md5('new') => 'repeat'], $this->send($again, ['id' => 'new', 'tag' => $tag, 'at' => '2026-12-28 13:00:00', 'sec' => 95])->json('results'));
        $this->on($this->sales);
        $this->assertSame([[95, 'connected', 'outgoing'], [0, 'no_answer', 'outgoing']], Call::orderBy('started_at')->get()->map(fn ($c) => [$c->duration_sec, $c->outcome, $c->direction])->all());
        $this->assertSame([$lead->id, $this->sales->id, 'phone'], array_values(Call::first()->only('lead_id', 'user_id', 'source')));
        $this->assertSame(2, $lead->activities()->where('type', 'call')->count());
    }

    public function test_a_typed_call_and_a_phone_call_become_one_in_either_order(): void
    {
        $lead = $this->lead();
        $token = $this->pair();
        $this->phone($token, 'GET', 'leads');
        $tag = $this->tag($token, '9000000001');

        // Typed first, then the phone. An earlier attempt without an answer stays a call of its own.
        $this->travelTo(Carbon::parse('2026-12-28 13:05:00'));
        $this->on($this->sales)->post("/leads/{$lead->id}/calls", ['direction' => 'outgoing', 'outcome' => 'connected', 'result' => 'interested', 'duration_sec' => 60, 'notes' => 'Wants Friday']);
        $this->assertEquals([md5('1') => 'saved', md5('2') => 'merged'], $this->send($token, ['id' => '1', 'tag' => $tag, 'at' => '2026-12-28 12:58:00'], ['id' => '2', 'tag' => $tag, 'at' => '2026-12-28 13:00:00', 'sec' => 183])->json('results'));
        $this->on($this->sales);
        $this->assertSame(2, Call::count());
        $this->assertSame([183, 'interested', 'Wants Friday', '13:00'], [...array_values(Call::where('outcome', 'connected')->first()->only('duration_sec', 'result', 'notes')), Call::where('outcome', 'connected')->first()->started_at->format('H:i')]);

        // The phone first, then typed on the next-call screen.
        $this->travelTo(Carbon::parse('2026-12-29 12:00:00'));
        $lead->update(['next_follow_up_at' => now()->subMinute()]);
        CallQueue::next($this->sales);
        $this->send($token, ['id' => '3', 'tag' => $tag, 'at' => '2026-12-29 12:00:10', 'sec' => 40]);
        $this->travel(2)->minutes();
        $this->on($this->sales)->post("/calls/{$lead->id}/result", ['result' => 'not_interested', 'notes' => 'Too costly'])->assertRedirect();
        $this->assertSame(3, Call::count());
        $this->assertSame([40, 'not_interested', 'Too costly'], array_values(Call::latest('started_at')->first()->only('duration_sec', 'result', 'notes')));
        // Typed as a talk while the phone says nobody answered: not the same call.
        $this->travel(3)->hours();
        $this->send($token, ['id' => '4', 'tag' => $tag, 'at' => now()->subMinute()->toDateTimeString()]);
        $this->on($this->sales)->post("/leads/{$lead->id}/calls", ['direction' => 'outgoing', 'outcome' => 'connected', 'result' => 'interested']);
        $this->assertSame(5, Call::count());
    }

    public function test_a_missed_call_becomes_one_task_that_ends_when_somebody_calls_back(): void
    {
        $lead = $this->lead();
        $token = $this->pair();
        $this->phone($token, 'GET', 'leads');
        $tag = $this->tag($token, '9000000001');
        $this->travelTo(Carbon::parse('2026-12-28 13:00:00'));
        $this->send($token, ['id' => 'm1', 'tag' => $tag, 'type' => 'missed', 'at' => '2026-12-28 12:50:00'], ['id' => 'm2', 'tag' => $tag, 'type' => 'missed', 'at' => '2026-12-28 12:55:00']);
        $this->send($token, ['id' => 'm3', 'tag' => $tag, 'type' => 'missed', 'at' => '2026-12-28 12:57:00']);
        $this->on($this->sales);
        $this->assertSame([1, $this->sales->id], [Task::count(), Task::first()->assignee_id]);
        $this->assertSame(['incoming', 'missed'], array_values(Call::first()->only('direction', 'outcome')));
        $hold = CallQueue::next($this->sales);
        $this->assertSame('missed', $hold->kind);
        $this->post("/calls/{$lead->id}/result", ['result' => 'no_answer']);
        $this->assertSame(['pending', '16:00'], [Task::first()->status, Task::first()->due_at->format('H:i')]);
        $this->travelTo(Carbon::parse('2026-12-28 16:10:00'));
        $this->send($token, ['id' => 'c1', 'tag' => $tag, 'at' => '2026-12-28 16:05:00', 'sec' => 30]);
        $this->on($this->sales);
        $this->assertSame('done', Task::first()->status);

        // Already called back before the phone was online again, or the customer asked not to be called: no task.
        $this->send($token, ['id' => 'm4', 'tag' => $tag, 'type' => 'missed', 'at' => '2026-12-28 15:00:00']);
        $this->on($this->sales);
        $lead->fresh()->update(['do_not_call' => true]);
        $this->send($token, ['id' => 'm5', 'tag' => $tag, 'type' => 'missed', 'at' => '2026-12-28 16:09:00']);
        $this->on($this->sales);
        $this->assertSame(1, Task::count());
        $this->assertSame(7, Call::count());
    }

    public function test_calls_made_during_a_pause_are_never_kept(): void
    {
        $this->lead();
        $token = $this->pair();
        $this->phone($token, 'GET', 'leads');
        $tag = $this->tag($token, '9000000001');
        $this->travelTo(Carbon::parse('2026-12-28 13:00:00'));
        $this->phone($token, 'POST', 'pause', ['paused' => true])->assertJson(['paused' => true]);
        $this->send($token, ['id' => 'x', 'tag' => $tag, 'at' => '2026-12-28 13:00:00'])->assertStatus(409);
        $this->travelTo(Carbon::parse('2026-12-28 15:00:00'));
        $this->phone($token, 'POST', 'pause', ['paused' => false])->assertJson(['paused' => false]);
        $this->assertSame([md5('x') => 'ignored'], $this->send($token, ['id' => 'x', 'tag' => $tag, 'at' => '2026-12-28 14:00:00'])->json('results'));
    }

    public function test_a_phone_reaches_only_its_own_company(): void
    {
        $this->lead();
        CallTags::sync();
        $foreign = CallTag::value('tag');
        $stranger = $this->company('Second Movers', 'admin@second.test');
        $this->on($stranger);
        $token = $this->pair($stranger);
        $this->assertSame('', $this->phone($token, 'GET', 'leads')->json('tags'));
        $this->assertNotSame($foreign, $this->tag($token, '9000000001'));
        $this->assertSame([md5('x') => 'ignored'], $this->send($token, ['id' => 'x', 'tag' => $foreign, 'at' => '2026-12-28 12:01:00'])->json('results'));
        $this->assertSame(0, DB::table('calls')->count());
        $this->on($this->admin);
        $this->assertSame(0, CallDevice::count());
    }
}
