<?php

namespace Practice;

use App\Models\Connection;
use App\Services\Smtp;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\RawMessage;

/** Keeps each email on this computer instead of sending it. */
class Mailbox extends Smtp
{
    public function open(Connection $c): SmtpTransport
    {
        return new class extends EsmtpTransport
        {
            public function start(): void {}

            public function stop(): void {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $id = now()->format('YmdHisv').'-'.random_int(100, 999);
                $files = [];
                foreach ($message->getAttachments() as $i => $a) {
                    Storage::disk('local')->put("practice/mail/{$id}.{$i}", $a->getBody());
                    $files[] = ['name' => $a->getFilename() ?? 'file', 'type' => $a->getMediaType().'/'.$a->getMediaSubtype()];
                }
                Storage::disk('local')->put("practice/mail/{$id}.json", json_encode(['id' => $id, 'at' => now()->toDateTimeString(), 'from' => $message->getFrom()[0]->toString(),
                    'to' => implode(', ', array_map(fn ($t) => $t->toString(), $message->getTo())), 'subject' => $message->getSubject(), 'text' => $message->getTextBody(), 'files' => $files]));

                return null;
            }

            public function __toString(): string
            {
                return 'practice';
            }

            public function __destruct() {}
        };
    }

    /** @return array<int, array> the newest first */
    public static function all(): array
    {
        $files = array_filter(Storage::disk('local')->files('practice/mail'), fn ($f) => str_ends_with($f, '.json'));
        rsort($files);

        return array_map(fn ($f) => json_decode(Storage::disk('local')->get($f), true), array_slice($files, 0, 25));
    }
}
