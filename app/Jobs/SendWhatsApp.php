<?php

namespace App\Jobs;

use App\Models\Connection;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Services\WhatsApp;
use App\Services\WhatsAppApi;
use App\Services\WhatsAppError;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends one message, at most once. The message is marked "sending" before the request leaves. If the answer is lost, the
 * message stops with a clear reason instead of being sent a second time; a later delivery report still corrects it.
 */
class SendWhatsApp extends CompanyJob
{
    public int $tries = 6;

    public int $timeout = 80;

    public function __construct(private int $messageId)
    {
        parent::__construct();
    }

    protected function run(): void
    {
        $m = WaMessage::with('chat')->find($this->messageId);
        if (! $m || $m->direction !== 'out') {
            return;
        }
        if ($m->status === 'sending') {
            // Another worker holds it, or stopped halfway. No worker runs longer than the time limit.
            $m->updated_at->gt(now()->subSeconds($this->timeout + 5)) ? $this->release($this->timeout + 10) : WhatsApp::fail($m, $this->lost());

            return;
        }
        if ($m->status !== 'queued' || ! WaMessage::whereKey($m->id)->where('status', 'queued')->update(['status' => 'sending'])) {
            return;
        }
        try {
            $c = Connection::for('whats-app');
            // Things may have changed since the message was written.
            if ($why = WhatsApp::blocked($m->chat) ?? ($m->type !== 'template' && ! $m->chat->open() ? 'The customer last wrote more than 24 hours ago, so WhatsApp allows only a template now.' : null)) {
                throw new WhatsAppError($why);
            }
            $content = $this->content($m, $c);
            $id = WhatsAppApi::send($c, $m->chat->phone ? ['to' => '+'.$m->chat->phone] : ['recipient' => $m->chat->wa_user], $content, $m->id);
        } catch (WhatsAppError $e) {
            if ($e->again && $this->attempts() < $this->tries) {
                WaMessage::whereKey($m->id)->where('status', 'sending')->update(['status' => 'queued']);
                $this->release([30, 60, 300, 900, 1800][$this->attempts() - 1] ?? 1800);

                return;
            }
            WhatsApp::fail($m, $e);

            return;
        } catch (Throwable $e) {
            if (! isset($content)) {
                // Nothing left yet, so the next try may start again.
                WaMessage::whereKey($m->id)->where('status', 'sending')->update(['status' => 'queued']);
            }
            throw $e;
        }
        // A delivery report can arrive before this line, so the status only moves forward.
        WaMessage::whereKey($m->id)->update(['wa_id' => $id, 'status' => DB::raw("if(status = 'sending', 'sent', status)")]);
        WhatsApp::changed();
        if ($c->last_error) {
            $c->worked();
        }
    }

    private function content(WaMessage $m, Connection $c): array
    {
        $meta = $m->meta ?? [];
        if ($m->type === 'template') {
            $t = WaTemplate::findOrFail($meta['template_id']);
            if ($problem = $t->problem()) {
                throw new WhatsAppError($problem);
            }

            return ['type' => 'template', 'template' => $t->payload($meta['values'] ?? [], $t->headerFormat() ? $this->header($t, $c) : null)];
        }
        if ($m->media_path) {
            $id = $meta['media_id'] ?? null;
            if (! $id) {
                $id = WhatsAppApi::upload($c, $m->media_path, $m->media_mime, $m->media_name ?? 'file');
                $m->update(['meta' => [...$meta, 'media_id' => $id]]);
            }

            return ['type' => $m->type, $m->type => array_filter(['id' => $id, 'caption' => $m->body, 'filename' => $m->type === 'document' ? $m->media_name : null])];
        }
        if ($meta['ask_number'] ?? false) {
            return ['type' => 'interactive', 'interactive' => ['type' => 'request_contact_info', 'body' => ['text' => $m->body], 'action' => ['name' => 'request_contact_info']]];
        }
        if ($meta['reply'] ?? []) {
            return ['type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => $m->body], 'action' => ['buttons' => array_map(fn ($b) => ['type' => 'reply', 'reply' => $b], $meta['reply'])]]];
        }

        return ['type' => 'text', 'text' => ['preview_url' => true, 'body' => $m->body]];
    }

    /** Meta keeps an uploaded file for 30 days, so one upload serves a whole campaign. */
    private function header(WaTemplate $t, Connection $c): string
    {
        if (! $t->header_media_id || ! $t->header_media_at?->gt(now()->subDays(25))) {
            $t->update(['header_media_id' => WhatsAppApi::upload($c, $t->header_path, $t->header_mime, $t->header_name), 'header_media_at' => now()]);
        }

        return $t->header_media_id;
    }

    private function lost(): WhatsAppError
    {
        return new WhatsAppError('WhatsApp did not confirm this message. It may have arrived, so check with the customer before sending it again.', null, false, true);
    }

    /** The job itself broke, for example because the server stopped. No company is set here. */
    public function failed(?Throwable $e): void
    {
        WaMessage::withoutGlobalScopes()->where(['company_id' => $this->companyId, 'id' => $this->messageId, 'status' => 'sending'])->update(['status' => 'failed', 'error' => $this->lost()->getMessage(), 'error_code' => WhatsApp::UNSURE]);
        WaMessage::withoutGlobalScopes()->where(['company_id' => $this->companyId, 'id' => $this->messageId, 'status' => 'queued'])->update(['status' => 'failed', 'error' => 'This message could not be sent because of a fault in Packo. Try again.']);
    }
}
