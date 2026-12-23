<?php

namespace App\Jobs;

use App\Models\Connection;
use App\Models\Email;
use App\Models\Invoice;
use App\Services\Mailer;
use App\Services\Smtp;
use App\Support\Tenant;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email as Message;

/**
 * Sends one email, once. A failure before the mail server has the message is tried again after 1, 10 and 60 minutes.
 * When the line drops at the very end nobody can know whether it arrived, so then a person decides.
 */
class SendEmail extends CompanyJob
{
    public const UNSURE = 'The connection broke while sending. It may have arrived. Ask the customer before you send it again.';

    private const WAIT = [1 => 1, 2 => 10, 3 => 60];

    public function __construct(private int $emailId)
    {
        parent::__construct();
    }

    protected function run(): void
    {
        // Only one worker gets past this line, even when the job was started twice.
        if (! Email::whereKey($this->emailId)->where('status', 'queued')->update(['status' => 'sending'])) {
            return;
        }
        $email = Email::with('lead')->findOrFail($this->emailId);
        if (! $email->lead) {
            $this->end($email, 'dropped', 'The lead was deleted.');

            return;
        }
        if ($email->invoice_id && (int) Invoice::whereKey($email->invoice_id)->value('balance_paise') <= 0) {
            $this->end($email, 'dropped', 'Not sent, because the invoice is paid.');

            return;
        }
        $c = Connection::for('email');
        if (! $c) {
            $this->end($email, 'failed', 'Email is not connected.');

            return;
        }
        try {
            $message = $this->message($email, $c);
            $transport = app(Smtp::class)->open($c);
            $transport->start();
        } catch (TransportExceptionInterface $e) {
            $c->failed(Smtp::reason($e));
            $this->retry($email, Smtp::reason($e));

            return;
        } catch (\RuntimeException|\LogicException $e) {
            $this->end($email, 'failed', Smtp::reason($e));

            return;
        }
        try {
            $transport->send($message);
        } catch (UnexpectedResponseException $e) {
            // The server answered, so it does not have the message. Codes from 500 up are final.
            $e->getCode() >= 500 ? $this->end($email, 'failed', Smtp::reason($e)) : $this->retry($email, Smtp::reason($e));

            return;
        } catch (TransportExceptionInterface) {
            $this->end($email, 'failed', self::UNSURE);

            return;
        } catch (\LogicException $e) {
            $this->end($email, 'failed', 'This email address cannot be used: '.$e->getMessage());

            return;
        }
        $email->update(['status' => 'sent', 'sent_at' => now(), 'attempts' => $email->attempts + 1, 'error' => null]);
        $c->worked();
        $names = implode(', ', array_column($email->files ?? [], 'name'));
        $email->lead->log('email', "Email sent to {$email->to}: {$email->subject}".($names ? "\nWith {$names}" : ''), $email->user_id);
        Mailer::dropFiles($email);
        rescue(fn () => $transport->stop());
    }

    private function message(Email $email, Connection $c): Message
    {
        $message = (new Message)->from(new Address((string) $c->get('from_email'), (string) $c->get('from_name', app(Tenant::class)->company()->name)))->to($email->to)
            ->subject($email->subject)->text($email->body)
            ->html('<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.5">'.preg_replace('~https?://[^\s<]+[^\s<.,)]~', '<a href="$0">$0</a>', nl2br(e($email->body))).'</div>');
        if ($c->get('reply_to')) {
            $message->replyTo((string) $c->get('reply_to'));
        }
        foreach ($email->files ?? [] as $file) {
            $contents = isset($file['path']) ? Storage::disk('local')->get($file['path']) : null;
            if ($contents === null) {
                throw new \RuntimeException("The file {$file['name']} is no longer here. Write the email again.");
            }
            $message->attach($contents, $file['name'], str_ends_with($file['name'], '.pdf') ? 'application/pdf' : null);
        }

        return $message;
    }

    private function retry(Email $email, string $why): void
    {
        $tries = $email->attempts + 1;
        if (! isset(self::WAIT[$tries])) {
            $this->end($email, 'failed', $why);

            return;
        }
        $email->update(['status' => 'queued', 'attempts' => $tries, 'error' => $why]);
        self::dispatch($email->id)->delay(now()->addMinutes(self::WAIT[$tries]));
    }

    private function end(Email $email, string $status, string $why): void
    {
        $email->update(['status' => $status, 'attempts' => $email->attempts + 1, 'error' => mb_substr($why, 0, 500)]);
        $email->lead?->log('email', "Email \"{$email->subject}\" was not sent: {$why}", $email->user_id);
    }
}
