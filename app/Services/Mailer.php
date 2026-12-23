<?php

namespace App\Services;

use App\Jobs\SendEmail;
use App\Models\Connection;
use App\Models\Email;
use App\Models\Lead;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Sends email to customers from the company's own mailbox. */
class Mailer
{
    /** Free mail companies refuse more than about 20 MB, and files grow by a third on the way. */
    public const MAX_BYTES = 14 * 1024 * 1024;

    public static function connected(): bool
    {
        return Connection::for('email') !== null;
    }

    /** Returns false, without an error, when email is not connected or the lead has no address. Files are [name => contents]. */
    public static function send(Lead $lead, string $subject, string $body, array $files = []): bool
    {
        return self::queue($lead, $subject, $body, $files) !== null;
    }

    /**
     * Saves the email and sends it in the background. With a once key, the same email is never made twice:
     * the second call gives back the first one.
     */
    public static function queue(Lead $lead, string $subject, string $body, array $files = [], ?string $once = null, ?int $invoiceId = null): ?Email
    {
        if (! filter_var($lead->email, FILTER_VALIDATE_EMAIL) || ! self::connected() || array_sum(array_map('strlen', $files)) > self::MAX_BYTES) {
            return null;
        }
        $data = ['lead_id' => $lead->id, 'user_id' => auth()->id(), 'invoice_id' => $invoiceId, 'to' => $lead->email, 'subject' => mb_substr(trim(preg_replace('/\s+/u', ' ', $subject)), 0, 200), 'body' => $body];

        return DB::transaction(function () use ($data, $files, $once) {
            $email = $once ? Email::firstOrCreate(['once_key' => $once], $data) : Email::create($data);
            if ($email->wasRecentlyCreated) {
                $saved = [];
                foreach ($files as $name => $contents) {
                    $path = "emails/{$email->company_id}/{$email->id}-".count($saved);
                    Storage::disk('local')->put($path, $contents);
                    $saved[] = ['name' => (string) $name, 'path' => $path];
                }
                $email->update(['files' => $saved ?: null]);
                SendEmail::dispatch($email->id);
            }

            return $email;
        });
    }

    /** Staff press "Send again" after a failure. */
    public static function again(Email $email): bool
    {
        if (! Email::whereKey($email->id)->where('status', 'failed')->update(['status' => 'queued', 'attempts' => 0, 'error' => null])) {
            return false;
        }
        SendEmail::dispatch($email->id);

        return true;
    }

    /** Emails whose worker stopped halfway. Runs every ten minutes. */
    public static function tidy(): void
    {
        foreach (Email::where('status', 'sending')->where('updated_at', '<', now()->subMinutes(15))->with('lead')->get() as $email) {
            if (Email::whereKey($email->id)->where('status', 'sending')->update(['status' => 'failed', 'error' => SendEmail::UNSURE])) {
                $email->lead?->log('email', "Email \"{$email->subject}\": ".SendEmail::UNSURE);
            }
        }
        // The delay between tries is at most an hour, so anything older was lost on the way. Starting it twice is safe.
        Email::where('status', 'queued')->where('updated_at', '<', now()->subMinutes(75))->limit(200)->pluck('id')->each(fn ($id) => SendEmail::dispatch($id));
        // Copies of attachments for emails that never went out.
        Email::whereIn('status', ['failed', 'dropped'])->whereNotNull('files')->where('updated_at', '<', now()->subDays(30))->limit(200)->get()->each(fn ($e) => self::dropFiles($e));
    }

    /** The PDF can be made again at any time, so its copy is not kept. The names stay for the record. */
    public static function dropFiles(Email $email): void
    {
        Storage::disk('local')->delete(array_filter(array_column($email->files ?? [], 'path')));
        $email->update(['files' => $email->files ? array_map(fn ($f) => ['name' => $f['name']], $email->files) : null]);
    }
}
