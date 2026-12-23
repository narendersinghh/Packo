<?php

namespace App\Services;

use App\Events\WhatsAppReceived;
use App\Jobs\FetchWhatsAppFile;
use App\Models\Lead;
use App\Models\Source;
use App\Models\WaChat;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Handles what Meta sends: messages from customers, delivery reports and template changes. Safe to run twice for the same event. */
class WhatsAppInbox
{
    private const STOP = ['stop', 'stop all', 'unsubscribe', 'opt out', 'optout', 'stop promotions', 'stop messages', 'बंद करो', 'बंद करें', 'band karo', 'stop karo'];

    private const START = ['start', 'unstop', 'subscribe', 'opt in', 'optin', 'शुरू करो', 'शुरू करें', 'shuru karo'];

    private const RANK = ['queued' => 0, 'sending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    private static function time(mixed $seconds): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $at = is_numeric($seconds) ? CarbonImmutable::createFromTimestamp((int) $seconds, config('app.timezone')) : $now;

        return $at->gt($now) ? $now : $at;
    }

    private static function word(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{M}\p{N}\s]/u', '', $text))));
    }

    /** @return int|null the lead */
    public static function receive(array $msg, array $contact = []): ?int
    {
        $phone = WhatsApp::phone($msg['from'] ?? $contact['wa_id'] ?? null);
        $user = mb_substr((string) ($msg['from_user_id'] ?? $contact['user_id'] ?? ''), 0, 150) ?: null;
        $type = $msg['type'] ?? 'unknown';
        if (isset($msg['group_id']) || (! $phone && ! $user)) {
            return null;
        }
        if (in_array($type, ['reaction', 'edit', 'revoke'], true)) {
            return self::amend($type, $msg);
        }
        if ($type === 'system') {
            return self::moved($phone, $msg['system'] ?? []);
        }
        // Only a tap on "Share phone number" proves that the number is the customer's own.
        if ($type === 'contacts' && ! $phone && ($msg['contacts'][0]['origin'] ?? '') === 'contact_request') {
            $phone = WhatsApp::phone($msg['contacts'][0]['phones'][0]['wa_id'] ?? $msg['contacts'][0]['phones'][0]['phone'] ?? null);
        }

        $id = self::find($phone, $user, $contact['profile']['name'] ?? null);
        $at = self::time($msg['timestamp'] ?? null);
        [$chat, $m] = DB::transaction(function () use ($id, $msg, $type, $at, $contact) {
            // One message at a time for each chat, so two first messages cannot make two leads.
            $chat = WaChat::lockForUpdate()->findOrFail($id);
            if ($m = WaMessage::where('wa_id', $msg['id'])->first()) {
                return [$chat, $m];
            }
            $data = self::read($type, $msg);
            $m = WaMessage::create([...$data, 'chat_id' => $chat->id, 'direction' => 'in', 'sender' => 'customer', 'wa_id' => $msg['id'], 'status' => 'new', 'created_at' => $at]);
            $word = self::word((string) $m->body);
            $chat->fill([
                'name' => mb_substr(trim((string) ($contact['profile']['name'] ?? '')), 0, 120) ?: $chat->name,
                'last_text' => $m->summary(), 'unread' => $chat->unread + 1,
                'last_in_at' => max($chat->last_in_at?->toImmutable(), $at), 'last_message_at' => max($chat->last_message_at?->toImmutable(), $at),
            ]);
            if (in_array($word, self::STOP, true)) {
                $chat->opted_out_at ??= now();
            } elseif (in_array($word, self::START, true)) {
                $chat->fill(['opted_out_at' => null, 'marketing_stopped_at' => null]);
            }
            $chat->lead_id = self::lead($chat, $m, $msg['referral'] ?? null);
            $chat->save();

            return [$chat, $m];
        });

        // Only one run may announce the message, even if this event is handled again after a fault.
        if (WaMessage::whereKey($m->id)->where('status', 'new')->update(['status' => 'received'])) {
            WhatsApp::changed();
            $m->refresh();
            $lead = $chat->load('lead')->lead;
            if (isset($m->meta['media_id'])) {
                FetchWhatsAppFile::dispatch($m->id);
            }
            try {
                event(new WhatsAppReceived($chat, $m));
            } catch (Throwable $e) {
                report($e);
            }
            if ($lead) {
                Automations::fire('whatsapp_received', $lead, ['chat_id' => $chat->id, 'message_id' => $m->id, 'text' => (string) $m->body]);
            }
        }

        return $chat->lead_id;
    }

    /** The chat for this person. When someone with a hidden number shares it, both chats become one. */
    private static function find(?string $phone, ?string $user, ?string $name): int
    {
        $byPhone = $phone ? WaChat::where('phone', $phone)->first() : null;
        $byUser = $user ? WaChat::where('wa_user', $user)->first() : null;
        if ($byPhone && $byUser && $byPhone->isNot($byUser)) {
            DB::transaction(function () use ($byPhone, $byUser, $user) {
                WaMessage::where('chat_id', $byUser->id)->update(['chat_id' => $byPhone->id]);
                $more = ['wa_user' => $user, 'unread' => $byPhone->unread + $byUser->unread];
                foreach (['lead_id', 'assignee_id', 'opted_out_at', 'marketing_stopped_at'] as $key) {
                    $more[$key] = $byPhone->$key ?? $byUser->$key;
                }
                $byUser->delete();
                $byPhone->update($more);
            });

            return $byPhone->id;
        }
        if ($chat = $byPhone ?? $byUser) {
            $chat->update(array_filter(['phone' => $chat->phone ?? $phone, 'wa_user' => $user ?? $chat->wa_user]));

            return $chat->id;
        }

        return WaChat::createOrFirst($phone ? ['phone' => $phone] : ['wa_user' => $user], ['wa_user' => $user, 'name' => mb_substr(trim((string) $name), 0, 120) ?: null])->id;
    }

    /** The lead with this number, or a new one with the usual owner rotation. Without a number there is no lead yet. */
    private static function lead(WaChat $chat, WaMessage $m, ?array $ad): ?int
    {
        if ($chat->lead_id && Lead::whereKey($chat->lead_id)->exists()) {
            return $chat->lead_id;
        }
        if (! $chat->phone) {
            return null;
        }
        $lead = Lead::where('phone_key', Lead::phoneKey($chat->phone))->orderByRaw('closed_at is not null')->latest('id')->first();
        if (! $lead) {
            $lead = Leads::create(['name' => $chat->name ?: '+'.$chat->phone, 'phone' => '+'.$chat->phone, 'source_id' => Source::firstOrCreate(['name' => 'WhatsApp'])->id,
                'requirements' => $m->type === 'text' ? mb_substr((string) $m->body, 0, 1000) : null]);
            if ($title = trim((string) ($ad['headline'] ?? $ad['body'] ?? ''))) {
                $lead->log('system', 'Came from the ad: '.mb_substr($title, 0, 200));
            }
        }

        return $lead->id;
    }

    /** Turn one message from Meta into our columns. */
    private static function read(string $type, array $msg): array
    {
        $part = is_array($msg[$type] ?? null) ? $msg[$type] : [];
        $meta = array_filter(['ad' => isset($msg['referral']) ? array_intersect_key($msg['referral'], array_flip(['source_id', 'source_url', 'headline', 'ctwa_clid'])) : null, 'context' => $msg['context']['id'] ?? null]);
        $row = match ($type) {
            'text' => ['type' => 'text', 'body' => $part['body'] ?? ''],
            'image', 'video', 'audio', 'document', 'sticker' => ['type' => $type === 'sticker' ? 'image' : $type, 'body' => $part['caption'] ?? null, 'media_name' => isset($part['filename']) ? mb_substr(basename(str_replace('\\', '/', $part['filename'])), 0, 190) : null],
            'button' => ['type' => 'button', 'body' => $part['text'] ?? ''],
            'interactive' => ['type' => 'button', 'body' => $part['button_reply']['title'] ?? $part['list_reply']['title'] ?? $part['nfm_reply']['body'] ?? 'Answer to a menu'],
            'location' => ['type' => 'location', 'body' => implode(', ', array_filter([$part['name'] ?? null, $part['address'] ?? null])) ?: null],
            'contacts' => ['type' => 'other', 'body' => 'Contact: '.collect($part)->map(fn ($c) => trim(($c['name']['formatted_name'] ?? '').' '.implode(', ', array_column($c['phones'] ?? [], 'phone'))))->implode('; ')],
            default => ['type' => 'other', 'body' => 'The customer sent something that WhatsApp does not pass on, such as a poll. Ask them to write it as text or send a photo.'],
        };
        if (isset($part['id']) && in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true)) {
            $meta['media_id'] = (string) $part['id'];
        }
        if ($type === 'location' && is_numeric($part['latitude'] ?? null) && is_numeric($part['longitude'] ?? null)) {
            $meta['location'] = [(float) $part['latitude'], (float) $part['longitude']];
        }
        if ($row['type'] === 'button') {
            $meta['button'] = $part['payload'] ?? $part['button_reply']['id'] ?? $part['list_reply']['id'] ?? null;
        }

        return [...$row, 'meta' => $meta ?: null];
    }

    /** A reaction, a correction or a deletion changes a message that is already here. */
    private static function amend(string $type, array $msg): ?int
    {
        $id = $msg['reaction']['message_id'] ?? $msg['edit']['original_message_id'] ?? $msg['revoke']['original_message_id'] ?? null;
        $m = $id ? WaMessage::with('chat')->where('wa_id', $id)->first() : null;
        if (! $m) {
            return null;
        }
        $new = $msg['edit']['message'] ?? [];
        $m->update(match ($type) {
            'reaction' => ['meta' => [...($m->meta ?? []), 'reaction' => mb_substr((string) ($msg['reaction']['emoji'] ?? ''), 0, 10) ?: null]],
            'edit' => ['body' => $new['text']['body'] ?? $new[$new['type'] ?? '']['caption'] ?? $m->body, 'meta' => [...($m->meta ?? []), 'edited' => true]],
            'revoke' => ['meta' => [...($m->meta ?? []), 'removed' => true]],
        });

        return $m->chat->lead_id;
    }

    /** The customer changed their number. */
    private static function moved(?string $old, array $system): ?int
    {
        $chat = ($old ? WaChat::where('phone', $old)->first() : null) ?? (isset($system['previous_user_id']) ? WaChat::where('wa_user', $system['previous_user_id'])->first() : null);
        $new = WhatsApp::phone($system['wa_id'] ?? null);
        if (! $chat) {
            return null;
        }
        if ($new && $new !== $chat->phone && ! WaChat::where('phone', $new)->exists()) {
            $chat->loadMissing('lead')->lead?->log('system', "The customer's WhatsApp number changed from +{$chat->phone} to +{$new}");
            $chat->phone = $new;
        }
        if (! empty($system['user_id']) && ! WaChat::where('wa_user', $system['user_id'])->whereKeyNot($chat->id)->exists()) {
            $chat->wa_user = $system['user_id'];
        }
        $chat->save();

        return $chat->lead_id;
    }

    /** A delivery report. Reports can come late or in the wrong order, so a status only moves forward. */
    public static function report(array $s): ?int
    {
        $status = ['played' => 'read'][$s['status'] ?? ''] ?? $s['status'] ?? '';
        $m = WaMessage::where('wa_id', $s['id'] ?? '')->first();
        $ours = $s['biz_opaque_callback_data'] ?? '';
        // The report can be faster than the answer to our own request, or the only sign that a message left.
        $m ??= ctype_digit((string) $ours) ? WaMessage::where(['id' => $ours, 'direction' => 'out'])->whereNull('wa_id')->first() : null;
        if (! $m) {
            return null;
        }
        $lead = WaChat::whereKey($m->chat_id)->value('lead_id');
        if ($status === 'failed') {
            WaMessage::whereKey($m->id)->whereNull('wa_id')->update(['wa_id' => $s['id']]);
            WhatsApp::fail($m, WhatsAppApi::error($s['errors'][0] ?? []));

            return $lead;
        }
        if (! isset(self::RANK[$status])) {
            return $lead;
        }
        DB::transaction(function () use ($m, $s, $status) {
            $m = WaMessage::lockForUpdate()->find($m->id);
            if (! $m) {
                return;
            }
            $price = $s['pricing'] ?? null;
            $m->fill(['wa_id' => $s['id'], ...($price ? ['billed' => ($price['type'] ?? null) ? $price['type'] === 'regular' : (bool) ($price['billable'] ?? false), 'price_group' => mb_substr((string) ($price['category'] ?? ''), 0, 40) ?: null] : [])]);
            if ($m->status === 'failed' || self::RANK[$status] > (self::RANK[$m->status] ?? 9)) {
                $m->fill(['status' => $status, 'error' => null, 'error_code' => null]);
            }
            $m->save();
        });

        return $lead;
    }

    /** The customer stopped or allowed offers in WhatsApp's own menu. */
    public static function preference(array $p): ?int
    {
        $chat = (($phone = WhatsApp::phone($p['wa_id'] ?? null)) ? WaChat::where('phone', $phone)->first() : null) ?? (isset($p['user_id']) ? WaChat::where('wa_user', $p['user_id'])->first() : null);
        if ($chat && ($p['category'] ?? '') === 'marketing_messages') {
            $chat->update(['marketing_stopped_at' => ($p['value'] ?? '') === 'stop' ? now() : null]);
        }

        return $chat?->lead_id;
    }

    public static function templateChanged(array $v): void
    {
        $status = ['REINSTATED' => 'APPROVED', 'FLAGGED' => 'APPROVED'][$v['event'] ?? ''] ?? (string) ($v['event'] ?? '');
        if (in_array($status, ['APPROVED', 'REJECTED', 'PENDING', 'PAUSED', 'DISABLED', 'IN_APPEAL', 'ARCHIVED'], true)) {
            WaTemplate::where('meta_id', (string) ($v['message_template_id'] ?? ''))->first()?->update(['status' => $status]);
        }
    }
}
