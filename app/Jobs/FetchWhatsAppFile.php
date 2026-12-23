<?php

namespace App\Jobs;

use App\Models\Connection;
use App\Models\WaMessage;
use App\Services\WhatsApp;
use App\Services\WhatsAppApi;
use App\Services\WhatsAppError;
use App\Support\Tenant;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Brings a customer's photo, voice message or document from Meta into private storage. Meta keeps it for 7 days only. */
class FetchWhatsAppFile extends CompanyJob
{
    public int $timeout = 80;

    public function __construct(private int $messageId)
    {
        parent::__construct();
    }

    protected function run(): void
    {
        $m = WaMessage::find($this->messageId);
        $c = Connection::for('whats-app');
        if (! $m || $m->media_path || ! $c || ! ($id = $m->meta['media_id'] ?? null)) {
            return;
        }
        $file = tempnam(sys_get_temp_dir(), 'wa');
        try {
            $info = WhatsAppApi::get($c, $id, ['phone_number_id' => $c->get('phone_id')]);
            if ((int) ($info['file_size'] ?? 0) > WhatsApp::MAX_BYTES) {
                throw new WhatsAppError('This file is bigger than 15 MB, so Packo did not keep it. Ask the customer for a smaller one.');
            }
            WhatsAppApi::download($c, (string) ($info['url'] ?? ''), $file, WhatsApp::MAX_BYTES);
            // The type comes from the contents. What the sender claims is only used to tell sound from video.
            $mime = $this->type($file, strtolower(trim(strtok((string) ($info['mime_type'] ?? ''), ';'))));
            if (! $mime || ! filesize($file) || filesize($file) > WhatsApp::MAX_BYTES) {
                throw new WhatsAppError('Packo does not keep this kind of file. Ask the customer for a photo or a PDF.');
            }
            $path = 'companies/'.app(Tenant::class)->id().'/whatsapp/'.now()->format('Y-m').'/'.Str::random(40).'.'.WhatsApp::FILES[$mime];
            $in = fopen($file, 'r');
            Storage::disk('local')->put($path, $in);
            is_resource($in) && fclose($in);
            $m->update(['media_path' => $path, 'media_mime' => $mime, 'media_name' => $m->media_name ?? ucfirst($m->type).' '.$m->created_at->format('Y-m-d H.i').'.'.WhatsApp::FILES[$mime]]);
        } catch (WhatsAppError $e) {
            if ($e->again && $this->attempts() < $this->tries) {
                $this->release([20, 120, 900, 3600][$this->attempts() - 1] ?? 3600);

                return;
            }
            $m->update(['meta' => [...$m->meta, 'media_error' => $e->getMessage()]]);
        } finally {
            @unlink($file);
        }
    }

    private function type(string $file, string $claimed): ?string
    {
        $found = (new \finfo(FILEINFO_MIME_TYPE))->file($file) ?: '';
        $found = ['audio/x-m4a' => 'audio/mp4', 'audio/x-hx-aac-adts' => 'audio/aac', 'application/ogg' => 'audio/ogg', 'video/ogg' => 'audio/ogg', 'audio/mp3' => 'audio/mpeg'][$found] ?? $found;
        $office = array_filter(array_keys(WhatsApp::FILES), fn ($t) => str_contains($t, 'officedocument') || str_contains($t, 'ms'));
        if (in_array($found, ['application/zip', 'application/octet-stream', 'application/CDFV2', 'application/x-ole-storage'], true) && in_array($claimed, $office, true)) {
            $found = $claimed; // Office files are zip files inside. They are only ever offered as downloads.
        }
        if ($found === 'video/mp4' && $claimed === 'audio/mp4') {
            $found = 'audio/mp4';
        }

        return isset(WhatsApp::FILES[$found]) ? $found : null;
    }
}
