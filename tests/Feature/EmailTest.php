<?php

namespace Tests\Feature;

use App\Jobs\SendEmail;
use App\Models\Connection;
use App\Models\Email;
use App\Models\EmailTemplate;
use App\Services\Mailer;
use App\Services\Smtp;
use App\Support\SafeHost;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

class EmailTest extends TestCase
{
    private object $server;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        SafeHost::$lookup = fn ($host) => ['smtp.example.com' => ['93.184.215.14'], 'inside.example.com' => ['10.0.0.5'], 'mixed.example.com' => ['93.184.215.14', '127.0.0.1']][$host] ?? [];
        $this->server = new class extends SmtpTransport
        {
            public array $sent = [];

            public ?\Throwable $onStart = null;

            public ?\Throwable $onSend = null;

            public function start(): void
            {
                $this->onStart && throw $this->onStart;
            }

            public function stop(): void {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->onSend && throw $this->onSend;
                $this->sent[] = $message;

                return null;
            }
        };
        $server = $this->server;
        $this->app->bind(Smtp::class, fn () => new class($server) extends Smtp
        {
            public function __construct(private object $server) {}

            public function open(Connection $c): SmtpTransport
            {
                parent::open($c);

                return $this->server;
            }
        });
    }

    protected function tearDown(): void
    {
        SafeHost::$lookup = null;
        parent::tearDown();
    }

    private function connect(string $host = 'smtp.example.com')
    {
        return $this->post('/connections/email', ['active' => true, 'config' => ['host' => $host, 'port' => '587', 'username' => 'me@example.com', 'password' => 'pass-word', 'from_email' => 'me@example.com']]);
    }

    public function test_mail_servers_inside_the_network_are_refused(): void
    {
        foreach (['inside.example.com', 'mixed.example.com'] as $host) {
            $this->connect($host)->assertSessionHas('error', 'This mail server is on a private network, so Packo does not connect to it.');
        }
        foreach (['localhost', '127.0.0.1', '127.1', '2130706433', '[::1]', '0x7f000001', 'a b.com', 'x@y.com'] as $host) {
            $this->connect($host)->assertSessionHas('error', 'Type the mail server as a name, such as smtp.example.com.');
        }
        foreach (['127.0.0.1', '10.1.2.3', '172.20.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '255.255.255.255', '::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '64:ff9b::7f00:1', 'fe80::1', 'fd00::1', '2002:7f00:1::', '::'] as $ip) {
            $this->assertFalse(SafeHost::isPublic($ip), $ip);
        }
        $this->assertTrue(SafeHost::isPublic('93.184.215.14'));
        $this->assertTrue(SafeHost::isPublic('2606:4700::1111'));
        $this->connect()->assertSessionHas('success');
    }

    public function test_the_checked_address_is_used_and_the_certificate_name_is_kept(): void
    {
        $this->connect();
        $stream = (new Smtp)->open(Connection::for('email'))->getStream();
        $this->assertSame('93.184.215.14', $stream->getHost());
        $this->assertSame('smtp.example.com', $stream->getStreamOptions()['ssl']['peer_name']);
    }

    public function test_an_email_with_a_quotation_goes_out_once_and_is_on_the_timeline(): void
    {
        $this->connect();
        $lead = $this->lead(['email' => 'asha@example.com']);
        $this->post("/leads/{$lead->id}/quotations", $this->document());
        $q = $lead->quotations()->first();
        // Sales people cannot open the templates page, so the lead makes the first templates as well.
        $this->on($this->sales)->get("/leads/{$lead->id}?tab=email")->assertOk()->assertInertia(fn ($p) => $p->has('extras.Emails.templates', 3));
        $this->on($this->admin)->get('/email-templates')->assertOk();
        $this->assertSame(3, EmailTemplate::count());
        $mail = ['subject' => 'Your move', 'body' => "Hello {customer},\nsee the file. <b>", 'attach' => ["quotation:{$q->id}"], 'once' => 'b2b6b7a0-6f0e-4c62-9c3b-0f4a5b1c2d3e'];
        $this->on($this->sales)->post("/leads/{$lead->id}/emails", $mail)->assertSessionHas('success');
        $this->post("/leads/{$lead->id}/emails", $mail)->assertSessionHas('success');
        SendEmail::dispatchSync(Email::first()->id);

        $this->assertCount(1, $this->server->sent);
        $message = $this->server->sent[0];
        $this->assertStringContainsString('Hello Asha Nair', $message->getTextBody());
        $this->assertStringContainsString('&lt;b&gt;', $message->getHtmlBody());
        $this->assertStringStartsWith('%PDF', $message->getAttachments()[0]->getBody());
        $this->assertSame('sent', Email::first()->status);
        $this->assertStringContainsString('Email sent to asha@example.com', $lead->activities()->where('type', 'email')->value('body'));
        $this->assertSame([], Storage::disk('local')->allFiles('emails'));
        $this->get("/leads/{$lead->id}?tab=email")->assertOk()->assertInertia(fn ($p) => $p->where('extras.Emails.emails.0.status', 'sent'));
    }

    public function test_failures_are_tried_again_only_when_that_is_safe(): void
    {
        $this->connect();
        $lead = $this->lead(['email' => 'asha@example.com']);
        Queue::fake();
        $run = fn (Email $e) => (new SendEmail($e->id))->handle();

        $this->assertTrue(Mailer::send($lead, 'One', 'Text'));
        $one = Email::latest('id')->first();
        $this->server->onStart = new TransportException('Connection could not be established with host');
        foreach (['queued', 'queued', 'queued', 'failed'] as $status) {
            $run($one);
            $this->assertSame($status, $one->fresh()->status);
        }
        $this->server->onStart = null;
        $this->post("/emails/{$one->id}/again")->assertSessionHas('success');
        $run($one);
        $this->assertSame('sent', $one->fresh()->status);

        // The line dropped at the end: nobody knows, so nothing is sent again without a person.
        Mailer::send($lead, 'Two', 'Text');
        $two = Email::latest('id')->first();
        $this->server->onSend = new TransportException('timed out');
        $run($two);
        $run($two);
        $this->assertSame(['failed', SendEmail::UNSURE], [$two->fresh()->status, $two->fresh()->error]);

        Mailer::send($lead, 'Three', 'Text');
        $three = Email::latest('id')->first();
        $this->server->onSend = new UnexpectedResponseException('550 no such user', 550);
        $run($three);
        $this->assertSame('failed', $three->fresh()->status);
        $this->assertCount(1, $this->server->sent);

        // A worker that stopped halfway.
        $three->forceFill(['status' => 'sending', 'updated_at' => now()->subHour()])->saveQuietly();
        Email::whereKey($three->id)->toBase()->update(['updated_at' => now()->subHour()]);
        Mailer::tidy();
        $this->assertSame(SendEmail::UNSURE, $three->fresh()->error);
    }

    public function test_without_a_mailbox_or_an_address_nothing_happens(): void
    {
        $this->assertFalse(Mailer::send($this->lead(['email' => 'a@example.com']), 'Hi', 'Text'));
        $this->connect();
        $this->assertFalse(Mailer::send($this->lead(['phone' => '9000000002']), 'Hi', 'Text'));
        $this->assertSame(0, Email::count());
    }

    public function test_permissions_companies_and_unknown_names(): void
    {
        $this->connect();
        $lead = $this->lead(['email' => 'asha@example.com']);
        $theirs = $this->lead(['phone' => '9000000002', 'owner_id' => $this->admin->id]);
        $this->post("/leads/{$theirs->id}/quotations", $this->document());
        $mail = ['subject' => 'Hi', 'body' => 'Text'];
        // A file of another lead cannot be attached.
        $this->on($this->sales)->post("/leads/{$lead->id}/emails", [...$mail, 'attach' => ['quotation:'.$theirs->quotations()->value('id')]])->assertNotFound();
        $this->post("/leads/{$theirs->id}/emails", $mail)->assertForbidden();
        $this->post("/leads/{$lead->id}/emails", [...$mail, 'body' => 'Hello {nmae}'])->assertSessionHasErrors('body');
        $this->get('/email-templates')->assertForbidden();
        $this->on($this->admin)->post('/email-templates', ['name' => 'A', 'subject' => 'S', 'body' => '{nmae}'])->assertSessionHasErrors('body');
        $this->post('/email-templates', ['name' => 'A', 'subject' => 'S', 'body' => '{customer}'])->assertSessionHasNoErrors();
        $id = EmailTemplate::where('name', 'A')->value('id');
        $this->on($this->company('Second Movers', 'admin@second.test'))->delete("/email-templates/{$id}")->assertNotFound();
        $this->post("/leads/{$lead->id}/emails", $mail)->assertNotFound();
        $this->assertFalse(Mailer::connected());
    }
}
