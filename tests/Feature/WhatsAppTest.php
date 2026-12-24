<?php

namespace Tests\Feature;

use App\Events\WhatsAppReceived;
use App\Jobs\SendWhatsApp;
use App\Models\Connection;
use App\Models\Lead;
use App\Models\Quotation;
use App\Models\WaChat;
use App\Models\WaMessage;
use App\Models\WaReply;
use App\Models\WaTemplate;
use App\Services\WhatsApp;
use App\Services\WhatsAppInbox;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WhatsAppTest extends TestCase
{
    private const API = 'https://graph.facebook.com/v27.0/';

    private int $sent = 0;

    /** Answers of Meta for the next requests to send, or null for a normal one. */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake([
            self::API.'111/messages*' => function ($request) {
                if (($request['status'] ?? null) === 'read') {
                    return Http::response(['success' => true]);
                }
                $answer = array_shift($this->answers);

                return $answer ? $answer() : Http::response(['messages' => [['id' => 'wamid.out'.++$this->sent]]]);
            },
            self::API.'111/media*' => Http::response(['id' => '9001']),
            self::API.'222/subscribed_apps*' => Http::response(['success' => true]),
            self::API.'111?*' => Http::response(['display_phone_number' => '+91 90000 00000']),
            self::API.'222/message_templates*' => Http::response(['data' => [
                ['id' => '1', 'name' => 'welcome', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'parameter_format' => 'NAMED', 'components' => [['type' => 'BODY', 'text' => 'Hello {{first_name}}, your move to {{drop_city}} is noted.']]],
                ['id' => '2', 'name' => 'quote', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'parameter_format' => 'POSITIONAL', 'components' => [['type' => 'BODY', 'text' => 'Quotation {{1}} for {{2}}'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Open', 'url' => 'https://packo.test/q/{{1}}']]]]],
                ['id' => '3', 'name' => 'offer', 'language' => 'en', 'status' => 'REJECTED', 'category' => 'MARKETING', 'rejected_reason' => 'INVALID_FORMAT', 'components' => [['type' => 'BODY', 'text' => 'Sale']]],
                ['id' => '4', 'name' => 'ready', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'parameter_format' => 'POSITIONAL', 'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}, your move from {{2}} to {{3}} costs {{4}}.']]],
            ]]),
        ]);
    }

    private function connect(): Connection
    {
        $this->post('/connections/whats-app', ['active' => true, 'config' => ['token' => 'tok', 'phone_id' => '111', 'business_id' => '222', 'app_secret' => 'shh', 'verify_token' => 'my-word']])->assertSessionHas('success');

        return Connection::for('whats-app');
    }

    private function hook(array $value, string $field = 'messages', string $secret = 'shh', string $phoneId = '111')
    {
        $c = Connection::withoutGlobalScopes()->where('provider', 'whats-app')->first();
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '222', 'changes' => [['field' => $field, 'value' => ['metadata' => ['phone_number_id' => $phoneId], ...$value]]]]]]);
        $user = auth()->user();
        auth()->logout();
        $r = $this->call('POST', parse_url($c->hookUrl(), PHP_URL_PATH), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body);
        $user && $this->on($user);

        return $r;
    }

    private function say(string $text, string $from = '919000000001', array $more = [])
    {
        static $n = 0;

        return $this->hook(['contacts' => [['profile' => ['name' => 'Asha N'], 'wa_id' => $from]], 'messages' => [['from' => $from, 'id' => 'wamid.in'.++$n, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text], ...$more]]])->assertOk();
    }

    private function open(?Lead $lead = null): WaChat
    {
        return WaChat::create(['phone' => '919000000001', 'lead_id' => ($lead ?? $this->lead())->id, 'last_in_at' => now(), 'last_message_at' => now()]);
    }

    public function test_the_address_answers_metas_check_and_refuses_calls_without_the_signature(): void
    {
        $url = parse_url($this->connect()->hookUrl(), PHP_URL_PATH);
        $this->get("{$url}?hub.mode=subscribe&hub.challenge=4711&hub.verify_token=my-word")->assertOk()->assertSee('4711');
        $this->get("{$url}?hub.mode=subscribe&hub.challenge=4711&hub.verify_token=wrong")->assertForbidden();
        $this->hook(['messages' => []], secret: 'other')->assertUnauthorized();
        $this->postJson($url, ['entry' => []])->assertUnauthorized();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'appsecret_proof='.hash_hmac('sha256', 'tok', 'shh')));
    }

    public function test_a_message_makes_one_lead_and_later_ones_join_it(): void
    {
        $this->connect();
        Event::fake([WhatsAppReceived::class]);
        $value = ['contacts' => [['profile' => ['name' => 'Ravi K'], 'wa_id' => '919000000055']], 'messages' => [['from' => '919000000055', 'id' => 'wamid.A', 'timestamp' => (string) now()->subMinute()->timestamp, 'type' => 'text', 'text' => ['body' => 'Need to move to Pune']]]];
        $this->hook($value)->assertOk();
        $this->hook($value)->assertOk();
        // The same message in a second event, as after a fault, changes nothing either.
        WhatsAppInbox::receive($value['messages'][0], $value['contacts'][0]);
        $this->say('Tomorrow', '919000000055');

        $lead = Lead::with('source')->sole();
        $this->assertSame(['Ravi K', '+919000000055', 'WhatsApp', $this->sales->id], [$lead->name, $lead->phone, $lead->source->name, $lead->owner_id]);
        $chat = WaChat::sole();
        $this->assertSame([$lead->id, 2, 'Tomorrow', true], [$chat->lead_id, $chat->unread, $chat->last_text, $chat->open()]);
        $this->assertSame(now()->subMinute()->format('H:i'), WaMessage::orderBy('id')->first()->created_at->format('H:i'));
        Event::assertDispatchedTimes(WhatsAppReceived::class, 2);
        // Another number of the same account is not ours.
        $this->hook($value, phoneId: '999')->assertOk();
        $this->assertSame(2, WaMessage::count());
    }

    public function test_a_known_number_joins_its_lead(): void
    {
        $this->connect();
        $lead = $this->lead();
        $this->say('Hi');
        $this->assertSame([1, $lead->id], [Lead::count(), WaChat::sole()->lead_id]);
    }

    public function test_someone_with_a_hidden_number_gets_a_chat_and_a_lead_once_they_share_it(): void
    {
        $this->connect();
        $from = ['from' => null, 'from_user_id' => 'IN.123abc'];
        $hidden = fn (array $m) => $this->hook(['contacts' => [['profile' => ['name' => 'Meera'], 'user_id' => 'IN.123abc']], 'messages' => [['from_user_id' => 'IN.123abc', 'timestamp' => (string) now()->timestamp, ...$m]]])->assertOk();
        $hidden(['id' => 'wamid.h1', 'type' => 'text', 'text' => ['body' => 'Hello']]);
        $chat = WaChat::sole();
        $this->assertSame([null, null, 0], [$chat->phone, $chat->lead_id, Lead::count()]);
        $this->post("/inbox/{$chat->id}/ask-number")->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => ($r['recipient'] ?? '') === 'IN.123abc' && $r['interactive']['type'] === 'request_contact_info');
        // Someone else's contact card is not their own number.
        $hidden(['id' => 'wamid.h2', 'type' => 'contacts', 'contacts' => [['origin' => 'other', 'phones' => [['phone' => '+919000000088', 'wa_id' => '919000000088']]]]]);
        $this->assertSame(0, Lead::count());
        $hidden(['id' => 'wamid.h3', 'type' => 'contacts', 'contacts' => [['origin' => 'contact_request', 'phones' => [['phone' => '+919000000077', 'wa_id' => '919000000077']]]]]);
        $this->assertSame(['919000000077', '+919000000077'], [WaChat::sole()->phone, Lead::sole()->phone]);
    }

    public function test_stop_blocks_every_sender_until_start(): void
    {
        $this->connect();
        $this->post('/campaigns/templates/sync');
        $lead = $this->lead();
        $this->say('Hello');
        $chat = WaChat::sole();
        $this->assertSame('sent', WhatsApp::text($chat, 'Hi')->fresh()->status);
        $this->say(' Stop! ');
        $chat->refresh();
        foreach (WhatsApp::SENDERS as $sender) {
            try {
                WhatsApp::text($chat, 'Hi', $sender);
                $this->fail("{$sender} could write after STOP");
            } catch (ValidationException $e) {
                $this->assertStringContainsString('STOP', $e->getMessage());
            }
            $this->assertNull(WhatsApp::template($lead, 'welcome', [], $sender));
        }
        $this->say('please do not stop writing');
        $this->assertNotNull($chat->fresh()->opted_out_at);
        $this->say('START');
        $this->assertNotNull(WhatsApp::template($lead, 'welcome'));

        $lead->update(['do_not_call' => true]);
        $this->assertNull(WhatsApp::template($lead, 'welcome'));
        // Numbered blanks are filled in where the words around them say what belongs there.
        $this->assertSame(['body_1' => 'first_name', 'body_2' => 'pickup_city', 'body_3' => 'drop_city'], array_map(fn ($m) => $m['field'], WaTemplate::named('ready')->map));
        $this->assertStringContainsString('not to be contacted', WhatsApp::blocked($chat->fresh()));
        $this->assertSame(2, $this->sent);
    }

    public function test_opting_out_after_a_message_was_queued_still_counts(): void
    {
        $this->connect();
        $chat = $this->open();
        Queue::fake();
        $m = WhatsApp::text($chat, 'Hi');
        $chat->update(['opted_out_at' => now()]);
        (new SendWhatsApp($m->id))->handle();
        $this->assertSame(['failed', 0], [$m->fresh()->status, $this->sent]);
    }

    public function test_free_text_needs_a_message_from_the_last_24_hours(): void
    {
        $this->connect();
        $this->post('/campaigns/templates/sync');
        $chat = $this->open();
        $chat->update(['last_in_at' => now()->subHours(25)]);
        $this->post("/inbox/{$chat->id}/messages", ['body' => 'Hi'])->assertSessionHasErrors('body');
        $this->post("/inbox/{$chat->id}/template", ['template_id' => WaTemplate::named('welcome')->id])->assertSessionHasNoErrors();
        $this->assertSame('Hello Asha, your move to Pune is noted.', WaMessage::sole()->body);
        Http::assertSent(fn ($r) => ($r['template'] ?? null) === ['name' => 'welcome', 'language' => ['code' => 'en'], 'components' => [['type' => 'body', 'parameters' => [
            ['type' => 'text', 'parameter_name' => 'first_name', 'text' => 'Asha'], ['type' => 'text', 'parameter_name' => 'drop_city', 'text' => 'Pune']]]]] && $r['to'] === '+919000000001');
    }

    public function test_template_values_links_and_missing_details(): void
    {
        $this->connect();
        $this->post('/campaigns/templates/sync')->assertSessionHas('success');
        $lead = $this->lead(['drop_city' => null]);
        $this->assertNull(WhatsApp::template($lead, 'welcome'));
        // Numbered blanks are filled in where the words around them say what belongs there.
        $this->assertSame(['body_1' => 'first_name', 'body_2' => 'pickup_city', 'body_3' => 'drop_city'], array_map(fn ($m) => $m['field'], WaTemplate::named('ready')->map));
        $quote = WaTemplate::named('quote');
        $this->post("/campaigns/templates/{$quote->id}", ['alias' => 'Quotation sent', 'map' => ['body_1' => ['field' => 'number'], 'body_2' => ['field' => 'first_name', 'fallback' => 'you'], 'button_0' => ['field' => 'link'], 'other' => ['field' => 'name']]])->assertSessionHasNoErrors();
        $this->assertSame(['body_1', 'body_2', 'button_0'], array_keys($quote->fresh()->map));
        $m = WhatsApp::template($lead, 'Quotation sent', ['number' => "QT/1\nA", 'link' => 'https://packo.test/q/abc def']);
        $this->assertSame('Quotation QT/1 A for Asha', $m->body);
        Http::assertSent(fn ($r) => ($r['template']['components'][1] ?? null) === ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => 'abc%20def']]]);
        $this->post("/leads/{$lead->id}/whatsapp", ['template_id' => WaTemplate::named('offer')->id])->assertSessionHasErrors('template');
        // Getting them again keeps the names and fields chosen here.
        $this->post('/campaigns/templates/sync');
        $this->assertSame('Quotation sent', $quote->fresh()->alias);
    }

    public function test_a_person_hears_about_it_when_the_answer_of_the_bot_does_not_arrive(): void
    {
        $this->connect();
        $chat = $this->open();
        $chat->update(['mode' => 'bot']);
        $this->answers = [fn () => Http::response(['error' => ['code' => 131026, 'message' => 'x']], 400)];
        WhatsApp::text($chat, 'Which city are you moving from?', 'bot');
        $this->assertSame('person', $chat->fresh()->mode);
        $this->assertStringContainsString('may not have received', \App\Models\Task::sole()->title);
        // A message that a person wrote shows its error in the chat; that is enough.
        $this->answers = [fn () => Http::response(['error' => ['code' => 131026, 'message' => 'x']], 400)];
        WhatsApp::text($chat, 'Hello');
        $this->assertSame(1, \App\Models\Task::count());
    }

    public function test_people_are_greeted_by_their_own_name(): void
    {
        $names = ['Asha Nair' => 'Asha', 'Mr Joseph Thomas' => 'Joseph', 'Dr. Mrs. Rao' => 'Rao', 'Mrinal Sen' => 'Mrinal', ' ' => '', '+919000033445' => '', 'श्रीमती राव' => 'श्रीमती'];
        $this->assertSame($names, array_combine(array_keys($names), array_map(WaTemplate::firstName(...), array_keys($names))));
        $this->connect();
        $this->post('/campaigns/templates/sync');
        $this->assertNull(WhatsApp::template($this->lead(['name' => '+919000000001']), 'welcome'), 'Nobody is greeted with a phone number.');
    }

    public function test_a_lost_answer_never_sends_the_message_twice(): void
    {
        $this->connect();
        $chat = $this->open();
        $this->answers = [fn () => throw new ConnectionException('cURL error 28: Operation timed out')];
        $m = WhatsApp::text($chat, 'Hi')->fresh();
        $this->assertSame(['failed', WhatsApp::UNSURE], [$m->status, $m->error_code]);
        $this->assertStringContainsString('may have arrived', $m->error);
        (new SendWhatsApp($m->id))->handle();
        $this->assertSame(0, $this->sent);

        // A worker that stopped halfway leaves "sending" behind. The next try does not send.
        Queue::fake();
        $m2 = WhatsApp::text($chat, 'Hello');
        DB::table('wa_messages')->where('id', $m2->id)->update(['status' => 'sending', 'updated_at' => now()->subMinutes(3)]);
        (new SendWhatsApp($m2->id))->handle();
        $this->assertSame(['failed', 0], [$m2->fresh()->status, $this->sent]);

        // The delivery report shows that it did leave.
        WhatsAppInbox::report(['id' => 'wamid.late', 'status' => 'delivered', 'biz_opaque_callback_data' => (string) $m2->id]);
        $this->assertSame(['delivered', 'wamid.late', null], [$m2->fresh()->status, $m2->fresh()->wa_id, $m2->fresh()->error]);
    }

    public function test_a_busy_service_is_tried_again_and_a_refusal_is_explained(): void
    {
        $this->connect();
        $chat = $this->open();
        $this->answers = [fn () => Http::response(['error' => ['code' => 130429, 'message' => '(#130429) Rate limit hit']], 429)];
        $m = WhatsApp::text($chat, 'Hi');
        $this->assertSame('queued', $m->fresh()->status);
        (new SendWhatsApp($m->id))->handle();
        $this->assertSame(['sent', 1], [$m->fresh()->status, $this->sent]);

        $this->answers = [fn () => Http::response(['error' => ['code' => 131026, 'message' => 'x']], 400)];
        $m = WhatsApp::text($chat, 'Again')->fresh();
        $this->assertStringContainsString('may not be on WhatsApp', $m->error);
        $this->post("/inbox/messages/{$m->id}/again")->assertSessionHasNoErrors();
        $this->assertSame(['sent', null], [$m->fresh()->status, $m->fresh()->error]);

        $this->answers = [fn () => Http::response(['error' => ['code' => 190, 'message' => 'x']], 401)];
        WhatsApp::text($chat, 'Token');
        $this->assertStringContainsString('access token', Connection::for('whats-app')->last_error);
    }

    private function report(string $id, string $status, array $more = []): void
    {
        $this->hook(['statuses' => [['id' => $id, 'status' => $status, 'timestamp' => (string) now()->timestamp, ...$more]]])->assertOk();
    }

    public function test_delivery_reports_only_move_forward(): void
    {
        $this->connect();
        $m = WhatsApp::text($this->open(), 'Hi');
        $this->report('wamid.out1', 'read', ['pricing' => ['type' => 'regular', 'category' => 'service']]);
        $this->report('wamid.out1', 'delivered');
        $this->report('wamid.out1', 'failed', ['errors' => [['code' => 131026]]]);
        $m->refresh();
        $this->assertSame(['read', true, 'service'], [$m->status, $m->billed, $m->price_group]);
        $m2 = WhatsApp::text($m->chat, 'Two');
        $this->report('wamid.out2', 'failed', ['errors' => [['code' => 131050, 'title' => 'x']]]);
        $this->assertSame('failed', $m2->fresh()->status);
        $this->assertNotNull($m->chat->fresh()->marketing_stopped_at);
    }

    public function test_reply_buttons_and_their_answers(): void
    {
        $this->connect();
        $chat = $this->open();
        WhatsApp::text($chat, 'When do you move?', 'bot', ['soon' => 'This month', 'later' => 'Later']);
        Http::assertSent(fn ($r) => ($r['interactive']['action']['buttons'][0] ?? null) === ['type' => 'reply', 'reply' => ['id' => 'soon', 'title' => 'This month']]);
        $this->say('', more: ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'soon', 'title' => 'This month']]]);
        $m = WaMessage::where('direction', 'in')->sole();
        $this->assertSame(['button', 'This month', 'soon'], [$m->type, $m->body, $m->meta['button']]);
        $this->expectException(ValidationException::class);
        WhatsApp::text($chat, 'x', 'bot', ['A', 'B', 'C', 'D']);
    }

    public function test_received_files_are_checked_and_kept_private(): void
    {
        $this->connect();
        $photo = UploadedFile::fake()->image('a.jpg', 40, 40)->getContent();
        Http::fake([
            self::API.'777?*' => Http::response(['url' => 'https://lookaside.fbsbx.com/a?mid=777', 'mime_type' => 'image/jpeg', 'file_size' => strlen($photo)]),
            self::API.'778?*' => Http::response(['url' => 'https://lookaside.fbsbx.com/b', 'mime_type' => 'image/jpeg', 'file_size' => 50]),
            self::API.'779?*' => Http::response(['url' => 'https://evil.test/c', 'mime_type' => 'image/jpeg', 'file_size' => 50]),
            self::API.'780?*' => Http::response(['url' => 'https://lookaside.fbsbx.com/d', 'mime_type' => 'video/mp4', 'file_size' => 90_000_000]),
            'https://lookaside.fbsbx.com/a*' => Http::response($photo),
            'https://lookaside.fbsbx.com/b' => Http::response('<html><script>alert(1)</script></html>'),
        ]);
        $this->lead();
        foreach (['777', '778', '779', '780'] as $id) {
            $this->say('', more: ['type' => 'image', 'image' => ['id' => $id, 'mime_type' => 'image/jpeg', 'caption' => "Sofa {$id}"]]);
        }
        [$good, $html, $evil, $big] = WaMessage::orderBy('id')->get();
        $this->assertSame(['image/jpeg', 'Sofa 777'], [$good->media_mime, $good->body]);
        $this->assertNull($html->media_path ?? $evil->media_path ?? $big->media_path);
        $this->assertStringContainsString('15 MB', $big->meta['media_error']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.test'));
        $this->get("/inbox/media/{$good->id}")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->on($this->user('sales', 'other@first.test'))->get("/inbox/media/{$good->id}")->assertForbidden();
    }

    public function test_sending_a_photo_uploads_it_first(): void
    {
        $this->connect();
        $chat = $this->open();
        $chat->update(['mode' => 'ai']);
        $this->post("/inbox/{$chat->id}/messages", ['body' => 'Our truck', 'file' => UploadedFile::fake()->image('truck.png', 50, 50)])->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => ($r['image'] ?? null) === ['id' => '9001', 'caption' => 'Our truck']);
        $this->assertSame(['person', 'sent'], [$chat->fresh()->mode, WaMessage::sole()->status]);
        $this->post("/inbox/{$chat->id}/messages", ['file' => UploadedFile::fake()->create('x.zip', 10, 'application/zip')])->assertSessionHasErrors('file');
    }

    private function quotation(Lead $lead): Quotation
    {
        $this->post("/leads/{$lead->id}/quotations", $this->document())->assertSessionHasNoErrors();

        return $lead->quotations()->latest('id')->first();
    }

    /** The link in the message opens the quotation. */
    private function opens(string $body, bool $yes = true): void
    {
        preg_match('~https?://\S+/q/\w+~', $body, $m);
        $r = $this->get(parse_url($m[0], PHP_URL_PATH));
        $yes ? $r->assertOk() : $r->assertNotFound();
    }

    public function test_a_quotation_goes_out_as_a_message_and_the_new_link_works(): void
    {
        $q = $this->quotation($lead = $this->lead());
        $this->get("/quotations/{$q->id}")->assertInertia(fn ($p) => $p->where('whatsapp', null));
        $this->post("/quotations/{$q->id}/whatsapp", ['body' => 'Hello'])->assertSessionHasErrors('body');
        $this->assertSame('draft', $q->fresh()->status);

        $this->connect();
        $chat = $this->open($lead);
        $chat->update(['mode' => 'ai']);
        $this->on($this->sales)->get("/quotations/{$q->id}")->assertInertia(fn ($p) => $p->where('whatsapp.free', true)->where('whatsapp.problem', null)->where('whatsapp.chat', $chat->id));
        $this->post("/quotations/{$q->id}/whatsapp", ['body' => 'Hello Asha, please see:'])->assertSessionHasNoErrors()->assertSessionHas('success', 'The quotation is on its way by WhatsApp.');
        $first = WaMessage::sole();
        $this->assertStringStartsWith("Hello Asha, please see:\n\nhttp", $first->body);
        $this->assertSame(['person', $this->sales->id, 'sent'], [$first->sender, $first->user_id, $first->status]);
        $this->assertSame(['sent', 'person'], [$q->fresh()->status, $chat->fresh()->mode]);
        $this->opens($first->body);
        // Sent once more: only the newest link counts.
        $this->post("/quotations/{$q->id}/whatsapp", ['body' => 'Again'])->assertSessionHas('success', 'The quotation is on its way by WhatsApp. The earlier link has stopped working.');
        $this->opens($first->body, false);
        $this->opens(WaMessage::latest('id')->first()->body);
    }

    public function test_a_quotation_uses_the_template_when_the_customer_has_not_written(): void
    {
        $this->connect();
        $q = $this->quotation($lead = $this->lead());
        $page = fn () => $this->get("/quotations/{$q->id}")->viewData('page')['props']['whatsapp'];
        $this->assertSame([false, null, null], [$page()['free'], $page()['problem'], $page()['template']]);
        $this->post("/quotations/{$q->id}/whatsapp")->assertSessionHasErrors('template');
        $this->assertSame('draft', $q->fresh()->status);

        WaTemplate::create(['meta_id' => '9', 'name' => 'quotation_link', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}, quotation {{2}} for {{3}}: {{4}} Thank you.']]]);
        $this->assertStringContainsString("Hello Asha, quotation {$q->label()} for ₹", $page()['template']);
        $this->post("/quotations/{$q->id}/whatsapp")->assertSessionHasNoErrors();
        $m = WaMessage::sole();
        $this->assertSame(['template', 'sent'], [$m->type, $m->status]);
        $this->opens($m->body);

        // Refused: the link that the customer already has keeps working.
        $chat = WhatsApp::chat($lead);
        $this->post("/quotations/{$q->id}/whatsapp", ['body' => 'Free text, but nobody wrote'])->assertSessionHasErrors('body');
        $chat->update(['opted_out_at' => now()]);
        $this->assertStringContainsString('STOP', $page()['problem']);
        $this->post("/quotations/{$q->id}/whatsapp")->assertSessionHasErrors('body');
        $this->assertSame(1, WaMessage::count());
        $this->opens($m->body);
    }

    public function test_a_quotation_does_not_go_into_the_chat_of_a_colleague(): void
    {
        $this->connect();
        $this->open($this->lead(['owner_id' => $this->admin->id]));
        // An older lead of the same customer, which belongs to someone else.
        $mine = $this->lead(['phone' => '9000000002']);
        $mine->forceFill(['phone' => '9000000001'])->saveQuietly();
        $q = $this->on($this->sales)->quotation($mine);
        $this->post("/quotations/{$q->id}/whatsapp", ['body' => 'Hello'])->assertSessionHasErrors('body');
        $this->assertSame([0, 'draft'], [WaMessage::count(), $q->fresh()->status]);

        $other = $this->on($this->admin)->quotation($this->lead(['phone' => '9000000003', 'owner_id' => $this->admin->id]));
        $this->on($this->sales)->post("/quotations/{$other->id}/whatsapp")->assertForbidden();
    }

    public function test_people_see_only_their_chats_and_companies_stay_apart(): void
    {
        $this->connect();
        $mine = $this->open();
        $other = $this->lead(['phone' => '9000000002', 'owner_id' => $this->admin->id]);
        $theirs = WaChat::create(['phone' => '919000000002', 'lead_id' => $other->id, 'last_in_at' => now(), 'last_message_at' => now(), 'unread' => 2]);
        $m = WaMessage::create(['chat_id' => $theirs->id, 'direction' => 'out', 'sender' => 'person', 'status' => 'failed', 'body' => 'x']);

        $this->get('/inbox?show=unread')->assertInertia(fn ($p) => $p->component('Inbox/Index', false)->where('chats.total', 1)->where('unread', 1));
        $this->on($this->sales)->get('/inbox')->assertInertia(fn ($p) => $p->where('chats.total', 1)->where('chats.data.0.id', $mine->id)->where('unread', 0));
        $this->get("/inbox/{$mine->id}")->assertInertia(fn ($p) => $p->where('chat.id', $mine->id)->where('chat.lead.open', true));
        foreach (["/inbox/{$theirs->id}", "/inbox/{$theirs->id}/older?before=9999", "/inbox/templates?chat={$theirs->id}", '/campaigns', '/campaigns/new', '/campaigns/templates'] as $url) {
            $this->get($url)->assertForbidden();
        }
        foreach (["/inbox/{$theirs->id}/messages" => ['body' => 'x'], "/inbox/{$theirs->id}/read" => [], "/inbox/{$theirs->id}/mode" => ['mode' => 'person'], "/inbox/messages/{$m->id}/again" => [], "/inbox/{$mine->id}/assign" => ['user_id' => $this->sales->id], "/leads/{$other->id}/whatsapp" => ['template_id' => 1],
            '/inbox/replies' => ['title' => 'a', 'body' => 'b'], '/campaigns' => [], '/campaigns/templates/sync' => []] as $url => $data) {
            $this->post($url, $data)->assertForbidden();
        }
        // Once a chat is given to someone, they can use it, but not open the lead itself.
        $this->on($this->admin)->post("/inbox/{$theirs->id}/assign", ['user_id' => $this->sales->id])->assertSessionHasNoErrors();
        $this->on($this->sales)->get("/inbox/{$theirs->id}")->assertInertia(fn ($p) => $p->where('chat.lead.open', false));

        $this->on($this->company('Second Movers', 'admin@second.test'));
        $this->get('/inbox')->assertInertia(fn ($p) => $p->where('chats.total', 0));
        $this->get("/inbox/{$mine->id}")->assertNotFound();
        $this->post("/inbox/{$mine->id}/messages", ['body' => 'x'])->assertNotFound();
        $this->assertFalse(WhatsApp::connected());
        $this->assertSame(0, WhatsApp::pulse());
    }

    public function test_reading_linking_ready_answers_and_the_lead_tab(): void
    {
        $this->connect();
        $this->say('Hello', '919000000099');
        $chat = WaChat::sole();
        $before = $this->getJson('/inbox/pulse')->json('pulse');
        $this->post("/inbox/{$chat->id}/read")->assertNoContent();
        $this->assertSame(0, $chat->fresh()->unread);
        $this->assertNotSame($before, $this->getJson('/inbox/pulse')->json('pulse'));
        Http::assertSent(fn ($r) => ($r['status'] ?? '') === 'read' && str_starts_with($r['message_id'], 'wamid.in'));

        $lead = $this->lead();
        $this->post("/inbox/{$chat->id}/link", ['lead_id' => $lead->id])->assertSessionHasNoErrors();
        $this->post("/inbox/{$chat->id}/link", ['name' => 'X', 'phone' => '9000000001'])->assertSessionHasErrors('phone');
        $this->post('/inbox/replies', ['title' => 'Price', 'body' => 'We send a quotation today.'])->assertSessionHasNoErrors();
        $this->get("/leads/{$lead->id}?tab=whatsapp")->assertOk()->assertInertia(fn ($p) => $p->where('extras.WhatsApp.chat.id', $chat->id)->has('extras.WhatsApp.replies', 1));
        $this->delete('/inbox/replies/'.WaReply::sole()->id)->assertSessionHasNoErrors();
        $this->on($this->sales)->get("/leads/{$lead->id}")->assertInertia(fn ($p) => $p->where('extras.WhatsApp.elsewhere', false));
    }

    public function test_the_report_counts_messages_and_reply_times_per_person(): void
    {
        $this->connect();
        $chat = $this->open();
        $add = fn (string $dir, string $sender, int $ago, ?int $user = null) => WaMessage::create(['chat_id' => $chat->id, 'direction' => $dir, 'sender' => $sender, 'user_id' => $user, 'status' => 'delivered', 'body' => 'x', 'created_at' => now()->subMinutes($ago)]);
        $add('in', 'customer', 60);
        $add('in', 'customer', 55);
        $add('out', 'person', 50, $this->sales->id); // 10 minutes after the first question
        $add('out', 'person', 49, $this->sales->id);
        $add('in', 'customer', 40);
        $add('out', 'bot', 39);
        $add('in', 'customer', 30);
        $add('out', 'person', 10, $this->admin->id);
        $this->get('/inbox/report')->assertInertia(fn ($p) => $p->component('Inbox/Report', false)->where('totals.received', 4)->where('people', function ($rows) {
            $rows = collect($rows)->keyBy('user_id');

            return $rows[$this->sales->id]['messages'] === 2 && $rows[$this->sales->id]['replies'] === 1 && $rows[$this->sales->id]['wait'] === 600 && $rows[$this->admin->id]['wait'] === 1200 && $rows[$this->admin->id]['fast'] === 0;
        }));
        $this->on($this->sales)->get('/inbox/report')->assertInertia(fn ($p) => $p->has('people', 1)->where('totals', null));
    }
}
