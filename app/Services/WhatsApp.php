<?php

namespace App\Services;

use App\Jobs\SendWhatsApp;
use App\Models\Connection;
use App\Models\Lead;
use App\Models\WaCampaign;
use App\Models\WaChat;
use App\Models\WaMessage;
use App\Models\WaRecipient;
use App\Models\WaTemplate;
use App\Support\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** The only way to send WhatsApp messages. Every sender goes through here, so opt-outs and the 24-hour rule always hold. */
class WhatsApp
{
    /** Error code of a message for which no clear answer came. It is never sent again by itself. */
    public const UNSURE = -1;

    public const SENDERS = ['person', 'bot', 'ai', 'campaign', 'automation', 'system'];

    /** Types that WhatsApp accepts and Packo sends and keeps. */
    public const FILES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'video/mp4' => 'mp4', 'video/3gpp' => '3gp',
        'audio/aac' => 'aac', 'audio/amr' => 'amr', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/ogg' => 'ogg',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'application/msword' => 'doc', 'application/vnd.ms-excel' => 'xls', 'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    public const MAX_BYTES = 15 * 1024 * 1024;

    public static function connected(): bool
    {
        return Connection::for('whats-app') !== null;
    }

    /** Digits with country code, as WhatsApp wants them. Indian numbers may be saved without it. */
    public static function phone(?string $raw): ?string
    {
        $digits = ltrim(preg_replace('/\D/', '', (string) $raw), '0');
        $digits = strlen($digits) === 10 ? '91'.$digits : $digits;

        return strlen($digits) >= 11 && strlen($digits) <= 15 ? $digits : null;
    }

    /** The chat to use for this lead. A chat linked to the lead whose number WhatsApp hides counts too. */
    public static function chat(Lead $lead, bool $create = false): ?WaChat
    {
        $hidden = WaChat::where('lead_id', $lead->id)->whereNull('phone')->latest('id')->first();
        if ($hidden || ! ($phone = self::phone($lead->phone))) {
            return $hidden;
        }
        $chat = WaChat::where('phone', $phone)->first();
        if (! $chat && $create) {
            $chat = WaChat::createOrFirst(['phone' => $phone], ['lead_id' => $lead->id, 'name' => $lead->name]);
        } elseif ($chat && $create && ! $chat->lead_id) {
            $chat->update(['lead_id' => $lead->id]);
        }

        return $chat;
    }

    /** Why nobody may write to this customer now, in plain words, or null. */
    public static function blocked(WaChat $chat, ?Lead $lead = null): ?string
    {
        if (! self::connected()) {
            return 'WhatsApp is not connected yet. An admin can connect it on the Connections page.';
        }
        if ($chat->opted_out_at) {
            return 'This customer sent STOP. You can write again after they send START.';
        }
        $refused = Lead::where('do_not_call', true)->where(fn ($q) => $q->whereIn('id', array_filter([$lead?->id, $chat->lead_id]))->when($chat->phone, fn ($q, $p) => $q->orWhere('phone_key', Lead::phoneKey($p))))->first(['id', 'number']);

        return $refused ? "This customer asked not to be contacted (lead {$refused->number}). Remove \"Do not call\" from the lead if that has changed." : null;
    }

    private static function check(WaChat $chat, bool $free, ?Lead $lead = null): void
    {
        $reason = self::blocked($chat, $lead) ?? ($free && ! $chat->open() ? 'The customer last wrote more than 24 hours ago, so WhatsApp allows only a template now.' : null);
        if ($reason) {
            throw ValidationException::withMessages(['body' => $reason]);
        }
    }

    /**
     * Free text. Throws a ValidationException when the chat is closed, opted out or not connected.
     *
     * @param  array  $buttons  up to 3 titles, or [id => title]. The answer comes back as a message of type "button" with meta.button set to the id.
     */
    public static function text(WaChat $chat, string $body, string $sender = 'person', array $buttons = []): WaMessage
    {
        self::check($chat, true);
        $body = trim($body);
        $ready = [];
        foreach ($buttons as $id => $title) {
            $ready[] = ['id' => mb_substr(is_int($id) ? $title : $id, 0, 256), 'title' => trim($title)];
        }
        $error = match (true) {
            $body === '' => 'Write a message first.',
            mb_strlen($body) > ($ready ? 1024 : 4096) => 'This message is too long for WhatsApp.',
            count($ready) > 3 => 'WhatsApp allows at most 3 buttons.',
            collect($ready)->contains(fn ($b) => $b['title'] === '' || mb_strlen($b['title']) > 20) || count(array_unique(array_column($ready, 'title'))) < count($ready) => 'Each button needs its own text of at most 20 letters.',
            default => null,
        };
        if ($error) {
            throw ValidationException::withMessages(['body' => $error]);
        }

        return self::queue($chat, ['type' => 'text', 'body' => $body, 'meta' => $ready ? ['reply' => $ready, 'buttons' => array_column($ready, 'title')] : null], $sender);
    }

    /** A file from private storage, such as a photo or a PDF. The same rules as for text apply. */
    public static function media(WaChat $chat, string $path, string $mime, string $name, string $caption = '', string $sender = 'person'): WaMessage
    {
        self::check($chat, true);
        $type = self::kind($mime);
        $size = Storage::disk('local')->exists($path) ? Storage::disk('local')->size($path) : 0;
        if (! $type || ! $size || $size > ($type === 'image' ? 5 * 1024 * 1024 : self::MAX_BYTES)) {
            throw ValidationException::withMessages(['file' => ! $type || ! $size ? 'WhatsApp does not accept this kind of file.' : 'This file is too big for WhatsApp.']);
        }

        return self::queue($chat, ['type' => $type, 'body' => $type === 'audio' ? null : (mb_substr(trim($caption), 0, 1024) ?: null), 'media_path' => $path, 'media_mime' => $mime, 'media_name' => mb_substr($name, 0, 190)], $sender);
    }

    public static function kind(string $mime): ?string
    {
        return isset(self::FILES[$mime]) ? match (strtok($mime, '/')) {
            'image' => 'image', 'video' => 'video', 'audio' => 'audio', default => 'document'
        } : null;
    }

    /** Ask someone whose number WhatsApp hides to share it. */
    public static function askNumber(WaChat $chat): WaMessage
    {
        self::check($chat, true);

        return self::queue($chat, ['type' => 'text', 'body' => 'Please share your phone number, so that we can call you about your move.', 'meta' => ['ask_number' => true, 'buttons' => ['Share phone number']]], 'person');
    }

    /** An approved template, by its Packo name. Returns null, without an error, when it cannot be sent. */
    public static function template(WaChat|Lead $to, string $template, array $values = [], string $sender = 'system'): ?WaMessage
    {
        try {
            return self::sendTemplate($to, WaTemplate::named($template), $values, $sender);
        } catch (ValidationException) {
            return null;
        }
    }

    /** The same, but a ValidationException says why it cannot be sent. See WaTemplate::values for the values. */
    public static function sendTemplate(WaChat|Lead $to, ?WaTemplate $template, array $values = [], string $sender = 'person', int $delay = 0): WaMessage
    {
        $fail = fn (string $why) => throw ValidationException::withMessages(['template' => $why]);
        $lead = $to instanceof Lead ? $to : $to->loadMissing('lead')->lead;
        if (! self::connected()) {
            $fail('WhatsApp is not connected yet. An admin can connect it on the Connections page.');
        }
        if (! $template || ($problem = $template->problem())) {
            $fail($problem ?? 'There is no template with this name.');
        }
        $chat = $to instanceof WaChat ? $to : (self::chat($to, true) ?? $fail('The phone number of this lead does not work for WhatsApp.'));
        self::check($chat, false, $lead);
        if ($chat->marketing_stopped_at && $template->category === 'MARKETING') {
            $fail('The customer has stopped offers from your company in WhatsApp.');
        }
        ['values' => $filled, 'missing' => $missing] = $template->values($lead, $values);
        if ($missing) {
            $fail('This template needs: '.implode(', ', $missing).'.');
        }

        return self::queue($chat, ['type' => 'template', 'template' => mb_substr($template->alias ?? $template->name, 0, 120), 'body' => $template->text($filled),
            'meta' => ['template_id' => $template->id, 'values' => $filled, 'buttons' => $template->buttonLabels()]], $sender, $delay);
    }

    private static function queue(WaChat $chat, array $message, string $sender, int $delay = 0): WaMessage
    {
        if (! in_array($sender, self::SENDERS, true)) {
            throw new \InvalidArgumentException("Unknown WhatsApp sender {$sender}.");
        }

        return DB::transaction(function () use ($chat, $message, $sender, $delay) {
            $m = WaMessage::create([...$message, 'chat_id' => $chat->id, 'direction' => 'out', 'sender' => $sender, 'status' => 'queued', 'user_id' => $sender === 'person' ? auth()->id() : null]);
            // A campaign must not push real conversations down the list. Its chats appear when the customer answers.
            if ($sender !== 'campaign') {
                $chat->update(['last_text' => $m->summary(), 'last_message_at' => now(), ...($sender === 'person' ? ['unread' => 0] : [])]);
            }
            SendWhatsApp::dispatch($m->id)->delay($delay ?: null);

            return $m;
        });
    }

    /** Try a failed message once more. The person who presses the button has checked the reason. */
    public static function again(WaMessage $m): void
    {
        $m->loadMissing('chat');
        self::check($m->chat, $m->type !== 'template');
        if ($m->direction === 'out' && WaMessage::whereKey($m->id)->where('status', 'failed')->update(['status' => 'queued', 'error' => null, 'error_code' => null, 'wa_id' => null])) {
            self::changed();
            SendWhatsApp::dispatch($m->id);
        }
    }

    /** Record why a message was not sent or not delivered, and stop what would fail in the same way. */
    public static function fail(WaMessage $m, WhatsAppError $e): void
    {
        $code = $e->unsure ? self::UNSURE : $e->metaCode;
        // A message that reached the phone cannot fail any more.
        if (! WaMessage::whereKey($m->id)->whereIn('status', ['queued', 'sending', 'sent'])->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'error_code' => $code])) {
            return;
        }
        self::changed();
        if ($code === 131050) {
            WaChat::whereKey($m->chat_id)->whereNull('marketing_stopped_at')->update(['marketing_stopped_at' => now()]);
        }
        // The customer waits for an answer that never came, so the bot or AI stops and a person hears about it.
        if (in_array($m->sender, ['bot', 'ai'], true) && ($chat = WaChat::find($m->chat_id)) && $chat->mode !== 'person') {
            Handover::to($chat, 'failed');
        }
        $account = in_array($code, WhatsAppApi::ACCOUNT, true);
        if ($account) {
            Connection::for('whats-app')?->failed($e->getMessage());
        }
        if ($m->sender === 'campaign' && ($account || in_array($code, WhatsAppApi::TEMPLATE, true)) && ($id = WaRecipient::where('message_id', $m->id)->value('campaign_id'))) {
            self::pause(WaCampaign::findOrFail($id), $e->getMessage());
        }
    }

    /** Stop a campaign and take back what has not left yet. */
    public static function pause(WaCampaign $campaign, ?string $note = null, string $status = 'paused'): void
    {
        DB::transaction(function () use ($campaign, $note, $status) {
            $c = WaCampaign::lockForUpdate()->findOrFail($campaign->id);
            if (! in_array($c->status, ['scheduled', 'running', 'paused'], true)) {
                return;
            }
            $c->update(['status' => $status, 'note' => $note, ...($status === 'stopped' ? ['finished_at' => now()] : [])]);
            foreach ($c->recipients()->where('status', 'sent')->whereHas('message', fn ($q) => $q->where('status', 'queued'))->get() as $r) {
                if (WaMessage::whereKey($r->message_id)->where('status', 'queued')->delete()) {
                    $r->update(['status' => 'waiting', 'message_id' => null]);
                }
            }
        });
    }

    private static function pulseKey(): string
    {
        return 'wa-pulse:'.app(Tenant::class)->id();
    }

    /** Open inboxes ask for this number every few seconds and load the chats again only when it has changed. */
    public static function pulse(): int
    {
        return (int) Cache::get(self::pulseKey(), 0);
    }

    public static function changed(): void
    {
        DB::afterCommit(function () {
            if (app(Tenant::class)->id()) {
                Cache::add(self::pulseKey(), time(), now()->addDays(30));
                Cache::increment(self::pulseKey());
            }
        });
    }
}
