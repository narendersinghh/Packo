<?php

namespace App\Connections;

use App\Models\Connection;
use App\Models\HookEvent;
use App\Services\WhatsAppApi;
use App\Services\WhatsAppError;
use App\Services\WhatsAppInbox;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsApp extends Provider
{
    public function label(): string
    {
        return 'WhatsApp';
    }

    public function group(): string
    {
        return 'WhatsApp';
    }

    public function about(): string
    {
        return 'Answer customers from one shared inbox, send approved templates and run campaigns, through Meta\'s official WhatsApp Cloud API.';
    }

    public function fields(): array
    {
        return [
            'token' => ['label' => 'Access token', 'secret' => true, 'required' => true, 'hint' => 'A system user token that does not expire, with whatsapp_business_messaging and whatsapp_business_management.'],
            'phone_id' => ['label' => 'Phone number ID', 'required' => true, 'hint' => 'A long number from Meta. This is not the phone number itself.'],
            'business_id' => ['label' => 'WhatsApp Business Account ID', 'required' => true],
            'app_secret' => ['label' => 'App secret', 'secret' => true, 'required' => true, 'hint' => 'In the Meta app: App settings, Basic. It proves that messages truly come from Meta.'],
            'verify_token' => ['label' => 'Verify token', 'required' => true, 'hint' => 'Make up a word of your own, and type the same one at Meta.'],
        ];
    }

    public function steps(): array
    {
        return [
            'At developers.facebook.com, make an app for your business and add WhatsApp to it.',
            'In WhatsApp Manager, add and verify your business phone number, and add a payment method.',
            'In Business settings, make a system user, give it the app and the WhatsApp account, and create an access token.',
            'Fill in the details below and press "Save and test". Packo then shows an address.',
            'In the app, open WhatsApp, Configuration. Paste the address as Callback URL and type the same verify token.',
            'Below it, switch on the webhook fields messages, message_template_status_update and user_preferences.',
        ];
    }

    public function hasHook(): bool
    {
        return true;
    }

    public function check(Connection $c): void
    {
        foreach (['phone_id' => 'Phone number ID', 'business_id' => 'WhatsApp Business Account ID'] as $key => $label) {
            if (! ctype_digit((string) $c->get($key))) {
                throw new \RuntimeException("The {$label} contains only digits. Copy it again from Meta.");
            }
        }
        $this->ask('The phone number ID, the access token or the app secret is not right.', fn () => WhatsAppApi::get($c, $c->get('phone_id'), ['fields' => 'display_phone_number,verified_name']));
        // Without this subscription Meta accepts everything but never sends the customers' messages.
        $this->ask('The WhatsApp Business Account ID is not right, or the token may not manage that account.', fn () => WhatsAppApi::post($c, $c->get('business_id').'/subscribed_apps'));
    }

    private function ask(string $hint, callable $request): void
    {
        try {
            $request();
        } catch (WhatsAppError $e) {
            throw in_array($e->metaCode, [100, 104, 803], true) ? new \RuntimeException($hint) : $e;
        }
    }

    public function challenge(Request $request, Connection $c): Response
    {
        // PHP turns the dots in hub.mode into underscores.
        $token = $request->query('hub_verify_token');
        $given = $request->query('hub_challenge');

        return $request->query('hub_mode') === 'subscribe' && is_string($token) && is_string($given) && $c->get('verify_token') && hash_equals((string) $c->get('verify_token'), $token)
            ? response($given, 200, ['Content-Type' => 'text/plain']) : response('', 403);
    }

    public function authentic(Request $request, Connection $c): bool
    {
        $secret = (string) $c->get('app_secret');

        return $secret !== '' && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), (string) $request->header('X-Hub-Signature-256'));
    }

    /** One call can hold up to a thousand messages and reports, also for other numbers of the same account. */
    public function events(Request $request, Connection $c): array
    {
        $events = [];
        // Meta's ids differ in capitals only, which the database would treat as the same. Hence the hash.
        $add = function (string $kind, ?string $id, array $data) use (&$events) {
            $events[] = [$id === null ? null : $kind.':'.hash('sha256', $id), ['kind' => $kind, ...$data]];
        };
        foreach ((array) $request->json('entry', []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $v = $change['value'] ?? [];
                $field = $change['field'] ?? '';
                if ($field === 'message_template_status_update') {
                    $add('template', null, ['value' => array_intersect_key($v, array_flip(['event', 'message_template_id', 'reason']))]);

                    continue;
                }
                if (! in_array($field, ['messages', 'user_preferences'], true) || ($v['metadata']['phone_number_id'] ?? null) !== $c->get('phone_id')) {
                    continue;
                }
                foreach ($v['messages'] ?? [] as $i => $m) {
                    if (is_string($m['id'] ?? null)) {
                        $contact = collect($v['contacts'] ?? [])->first(fn ($x) => (isset($m['from'], $x['wa_id']) && $m['from'] === $x['wa_id']) || (isset($m['from_user_id'], $x['user_id']) && $m['from_user_id'] === $x['user_id']));
                        $add('message', $m['id'], ['message' => $m, 'contact' => $contact ?? $v['contacts'][$i] ?? []]);
                    }
                }
                foreach ($v['statuses'] ?? [] as $s) {
                    if (is_string($s['id'] ?? null)) {
                        $add('status', $s['id'].'|'.($s['status'] ?? ''), ['status' => $s]);
                    }
                }
                foreach ($v['user_preferences'] ?? [] as $p) {
                    $add('preference', null, ['value' => $p]);
                }
                foreach ($v['errors'] ?? [] as $e) {
                    $add('error', null, ['value' => $e]);
                }
            }
        }

        return $events;
    }

    public function handle(HookEvent $event, Connection $c): ?int
    {
        $p = $event->payload;

        return match ($p['kind'] ?? '') {
            'message' => WhatsAppInbox::receive($p['message'], $p['contact'] ?? []),
            'status' => WhatsAppInbox::report($p['status']),
            'preference' => WhatsAppInbox::preference($p['value']),
            'template' => WhatsAppInbox::templateChanged($p['value']),
            'error' => $c->failed(WhatsAppApi::error($p['value'])->getMessage()),
            default => null,
        };
    }
}
