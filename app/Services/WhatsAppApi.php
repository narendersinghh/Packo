<?php

namespace App\Services;

use App\Models\Connection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** Requests to Meta's WhatsApp Cloud API. https://developers.facebook.com/documentation/business-messaging/whatsapp */
class WhatsAppApi
{
    private const BASE = 'https://graph.facebook.com/v27.0/';

    /** Meta is busy or the limit is reached for now. */
    private const LATER = [2, 4, 80007, 130429, 131016, 131056, 131057, 133004];

    /** The whole account or number is affected, so other messages will fail too. */
    public const ACCOUNT = [0, 3, 10, 190, 200, 33, 368, 130497, 131005, 131031, 131037, 131042, 131045, 131048, 131063, 131064, 133010, 134011];

    /** This template cannot be sent to anyone. */
    public const TEMPLATE = [132000, 132001, 132005, 132007, 132012, 132015, 132016, 132018, 132068, 134102];

    private static function reason(int $code, string $details): string
    {
        return match (true) {
            in_array($code, [0, 190, 200], true) => 'The WhatsApp access token no longer works. An admin must enter a new one on the Connections page.',
            in_array($code, [3, 10, 131005], true) => 'The WhatsApp access token does not have the needed permission. An admin must make a new one at Meta.',
            in_array($code, [368, 131031], true) => 'Meta has restricted this WhatsApp account. Open WhatsApp Manager to see why.',
            $code === 131042 => 'Meta could not charge for this message. Check the payment method in WhatsApp Manager.',
            in_array($code, [131048, 131064], true) => 'Meta has limited sending from this number, often because people blocked or reported it. Wait, and check the quality in WhatsApp Manager.',
            in_array($code, [4, 80007, 130429, 131056], true) => 'Too many messages were sent in a short time. Try again later.',
            in_array($code, [2, 131016, 131057, 133004], true) => 'WhatsApp was not available for a while. Try again later.',
            $code === 131026 => 'This number could not get the message. It may not be on WhatsApp, or the app is too old.',
            $code === 131047 => 'The customer last wrote more than 24 hours ago. Send a template instead.',
            $code === 131049 => 'Meta did not deliver this offer because the customer already gets many of them. Wait at least a day before trying again.',
            $code === 131050 => 'The customer has stopped offers from your company in WhatsApp.',
            $code === 130403 => 'Your company has blocked this customer in WhatsApp.',
            $code === 130472 => 'Meta did not deliver this offer because the customer is part of a Meta test.',
            $code === 131021 => 'This is your own WhatsApp number.',
            $code === 131030 => 'The test number can only write to people on its allowed list at Meta.',
            $code === 130497 => 'This account may not send messages to that country.',
            in_array($code, [33, 131045, 133010], true) => 'The WhatsApp number is not registered with Meta. An admin must check it in WhatsApp Manager.',
            in_array($code, [131051, 131053], true) => 'WhatsApp could not use this file. Try another file type or a smaller file.',
            in_array($code, [132000, 132012, 132018], true) => 'The details for this template do not fit. Get the templates from Meta again and check its variables.',
            $code === 132001 => 'Meta does not have this template in this language, or it is not approved.',
            in_array($code, [132015, 132016], true) => 'Meta stopped this template because customers gave it poor feedback.',
            default => 'WhatsApp refused this message'.($details !== '' ? ': '.rtrim($details, '.').'.' : '.'),
        };
    }

    /** An error object from an answer or from a delivery report. */
    public static function error(array $e): WhatsAppError
    {
        $code = (int) ($e['code'] ?? 131000);

        return new WhatsAppError(mb_substr(self::reason($code, (string) ($e['error_data']['details'] ?? $e['message'] ?? $e['title'] ?? '')), 0, 500), $code, in_array($code, self::LATER, true));
    }

    private static function http(Connection $c, string $path): PendingRequest
    {
        // Ids come from settings and from incoming calls. One that is a whole address would send the token there, or call a server inside our network.
        if (! preg_match('~^\w+(/[a-z_]+)?$~D', $path)) {
            throw new WhatsAppError('An ID from Meta has signs that do not belong in it. Check the IDs on the Connections page.');
        }

        // The proof shows that the request comes from the owner of the app, not from someone who copied the token.
        return Http::baseUrl(self::BASE)->withToken((string) $c->get('token'))->acceptJson()->connectTimeout(8)->timeout(20)
            ->withQueryParameters(['appsecret_proof' => hash_hmac('sha256', (string) $c->get('token'), (string) $c->get('app_secret'))]);
    }

    /** @param bool $sends a lost answer may mean that the message was sent */
    private static function read(callable $request, bool $sends = false): array
    {
        try {
            /** @var Response $r */
            $r = $request();
        } catch (ConnectionException $e) {
            // cURL 6 and 7: no connection was made, so nothing was sent.
            $lost = $sends && ! preg_match('/cURL error (6|7):/', $e->getMessage());

            throw new WhatsAppError($lost ? 'WhatsApp did not confirm this message. It may have arrived, so check with the customer before sending it again.' : 'WhatsApp could not be reached. Try again later.', null, ! $lost, $lost);
        }
        if ($r->successful() && is_array($r->json())) {
            return $r->json();
        }
        if (is_array($error = $r->json('error'))) {
            throw self::error($error);
        }
        $lost = $sends && ($r->serverError() || $r->successful());

        throw new WhatsAppError($lost ? 'WhatsApp did not confirm this message. It may have arrived, so check with the customer before sending it again.' : 'WhatsApp did not answer properly. Try again later.', null, ! $lost && ($r->serverError() || $r->status() === 429), $lost);
    }

    public static function get(Connection $c, string $path, array $query = []): array
    {
        return self::read(fn () => self::http($c, $path)->get($path, $query));
    }

    public static function post(Connection $c, string $path, array $data = []): array
    {
        return self::read(fn () => self::http($c, $path)->post($path, $data));
    }

    /** Send a message and return WhatsApp's id for it. Our own id comes back in every delivery report. */
    public static function send(Connection $c, array $to, array $message, int $ourId): string
    {
        $path = $c->get('phone_id').'/messages';
        $r = self::read(fn () => self::http($c, $path)->post($path, ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', ...$to, ...$message, 'biz_opaque_callback_data' => (string) $ourId]), true);

        return $r['messages'][0]['id'] ?? throw new WhatsAppError('WhatsApp did not confirm this message. It may have arrived, so check with the customer before sending it again.', null, false, true);
    }

    /** Give a private file to Meta and return its id there. */
    public static function upload(Connection $c, string $path, string $mime, string $name): string
    {
        $r = self::read(function () use ($c, $path, $mime, $name) {
            $file = Storage::disk('local')->readStream($path) ?? throw new WhatsAppError('The file is no longer on the server. Add it again.');
            $to = $c->get('phone_id').'/media';

            return self::http($c, $to)->timeout(45)->attach('file', $file, $name, ['Content-Type' => $mime])->post($to, ['messaging_product' => 'whatsapp', 'type' => $mime]);
        });

        return (string) ($r['id'] ?? throw new WhatsAppError('WhatsApp did not accept the file. Try again later.', null, true));
    }

    /** Download a file that a customer sent into a local file. The access token goes to Meta's own servers only. */
    public static function download(Connection $c, string $url, string $file, int $max): void
    {
        if (! preg_match('~^https://([a-z0-9-]+\.)*(fbsbx\.com|fbcdn\.net|facebook\.com|whatsapp\.net)/~i', $url)) {
            throw new WhatsAppError('The file has an unknown address, so it was not downloaded.');
        }
        try {
            $r = Http::withToken((string) $c->get('token'))->connectTimeout(8)->timeout(60)
                ->withOptions(['sink' => $file, 'allow_redirects' => ['max' => 3, 'protocols' => ['https']], 'progress' => function ($total, $done) use ($max) {
                    if ($total > $max || $done > $max) {
                        throw new WhatsAppError('This file is too big for Packo.');
                    }
                }])->get($url);
        } catch (ConnectionException) {
            throw new WhatsAppError('The file could not be downloaded.', null, true);
        }
        if ($r->status() !== 200) {
            throw new WhatsAppError('The file could not be downloaded.', null, true);
        }
    }
}
