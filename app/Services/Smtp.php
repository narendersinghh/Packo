<?php

namespace App\Services;

use App\Models\Connection;
use App\Support\SafeHost;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

/** Opens a company's own mail server. Always encrypted, and never inside the server's own network. */
class Smtp
{
    /** @throws \RuntimeException when the mail server is not allowed or not found */
    public function open(Connection $c): SmtpTransport
    {
        $host = strtolower(trim((string) $c->get('host')));
        $port = (int) $c->get('port');
        if (! in_array($port, [465, 587, 2525], true)) {
            throw new \RuntimeException('Choose port 587, 465 or 2525.');
        }
        $ip = SafeHost::address($host);
        $transport = new EsmtpTransport(str_contains($ip, ':') ? "[{$ip}]" : $ip, $port, $port === 465);
        // Connect to the address that was checked, and still insist on the certificate of the name.
        $transport->getStream()->setTimeout(15)->setStreamOptions(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true, 'verify_peer' => true, 'verify_peer_name' => true]]);
        $transport->setRequireTls($port !== 465);
        $transport->setUsername((string) $c->get('username'))->setPassword((string) $c->get('password'));
        $domain = parse_url((string) config('app.url'), PHP_URL_HOST);
        if ($domain) {
            $transport->setLocalDomain($domain);
        }

        return $transport;
    }

    /** A short reason in plain words, without the sign-in details. */
    public static function reason(\Throwable $e): string
    {
        $text = $e->getMessage();

        return match (true) {
            ! $e instanceof TransportExceptionInterface => mb_substr($text, 0, 300),
            str_contains($text, 'Failed to authenticate') => 'The mail server did not accept the user name or password.',
            str_contains($text, 'Connection could not be established') => 'The mail server did not answer. Check the server name and port.',
            str_contains($text, 'STARTTLS') || str_contains($text, 'TLS') => 'The mail server does not offer a safe (encrypted) connection on this port. Try port 465.',
            default => mb_substr(preg_replace('/\s+/', ' ', $text), 0, 300),
        };
    }
}
