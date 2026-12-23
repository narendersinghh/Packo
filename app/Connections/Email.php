<?php

namespace App\Connections;

use App\Models\Connection;
use App\Services\Smtp;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class Email extends Provider
{
    public function label(): string
    {
        return 'Email';
    }

    public function group(): string
    {
        return 'Email';
    }

    public function about(): string
    {
        return 'Sends quotations, invoices and messages from your own email address. Packo only sends: replies arrive in your normal mailbox.';
    }

    public function fields(): array
    {
        return [
            'host' => ['label' => 'Mail server (SMTP)', 'required' => true, 'hint' => 'For example smtp.gmail.com, smtp.zoho.in or smtp.hostinger.com'],
            'port' => ['label' => 'Port', 'required' => true, 'options' => ['587' => '587 (STARTTLS)', '465' => '465 (SSL)', '2525' => '2525 (STARTTLS)']],
            'username' => ['label' => 'User name', 'required' => true, 'hint' => 'Usually the full email address'],
            'password' => ['label' => 'Password', 'secret' => true, 'required' => true, 'hint' => 'Gmail needs an app password, not your normal one'],
            'from_email' => ['label' => 'Send from (email)', 'required' => true],
            'from_name' => ['label' => 'Sender name', 'hint' => 'Your company name is used when this is empty'],
            'reply_to' => ['label' => 'Replies go to (email)', 'hint' => 'Leave empty to use the sending address'],
        ];
    }

    public function steps(): array
    {
        return ['Ask your email company for the SMTP details, or find them in its help pages.', 'With Gmail or Google Workspace, switch on two-step login and make an app password for Packo.',
            'Ask whoever looks after your domain to set up SPF and DKIM, so that your emails do not land in spam.'];
    }

    /** Signs in to the mail server and leaves again. Nothing is sent. */
    public function check(Connection $c): void
    {
        foreach (['from_email' => 'sending', 'reply_to' => 'reply'] as $key => $name) {
            if (($key === 'from_email' || $c->get($key)) && ! filter_var($c->get($key), FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException("The {$name} address is not a correct email address.");
            }
        }
        $transport = app(Smtp::class)->open($c);
        try {
            $transport->start();
            $transport->stop();
        } catch (TransportExceptionInterface $e) {
            throw new RuntimeException(Smtp::reason($e));
        }
    }
}
