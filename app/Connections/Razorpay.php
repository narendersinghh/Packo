<?php

namespace App\Connections;

use App\Models\Connection;
use App\Models\HookEvent;
use App\Services\PayLinks;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Payment links. Checked against razorpay.com/docs in December 2026: api/payments/payment-links and webhooks.
 * Packo never asks for part payments on one link, because Razorpay does not allow a partly paid link to be cancelled.
 */
class Razorpay extends Provider
{
    public function label(): string
    {
        return 'Razorpay';
    }

    public function group(): string
    {
        return 'Money';
    }

    public function about(): string
    {
        return 'Customers pay advances and invoices online. Each payment is matched to the invoice by itself. Payments made with test keys are shown, but never added to your books.';
    }

    public function fields(): array
    {
        return [
            'mode' => ['label' => 'Mode', 'required' => true, 'options' => ['test' => 'Test: no real money', 'live' => 'Live: real payments'], 'hint' => 'Start with test keys. Change to live when a test payment has worked.'],
            'key_id' => ['label' => 'Key ID', 'required' => true, 'hint' => 'Starts with rzp_test_ or rzp_live_'],
            'key_secret' => ['label' => 'Key secret', 'secret' => true, 'required' => true],
            'webhook_secret' => ['label' => 'Webhook secret', 'secret' => true, 'required' => true, 'hint' => 'A long password that you make up. Type the same one in Razorpay.'],
        ];
    }

    public function steps(): array
    {
        return [
            'In the Razorpay dashboard, choose Test Mode or Live Mode. Each has its own keys and its own webhook.',
            'Open Account & Settings, API Keys, and make a key. Copy the key ID and the secret here.',
            'Save here, then open Account & Settings, Webhooks in Razorpay and add the address shown on this page, with the same webhook secret.',
            'Choose these events: payment_link.paid, payment_link.cancelled, payment_link.expired, payment.captured, payment.failed, refund.created, refund.processed, refund.failed.',
        ];
    }

    public function hasHook(): bool
    {
        return true;
    }

    public static function test(Connection $c): bool
    {
        return ! str_starts_with((string) $c->get('key_id'), 'rzp_live_');
    }

    public static function api(Connection $c): PendingRequest
    {
        return Http::baseUrl('https://api.razorpay.com/v1')->withBasicAuth((string) $c->get('key_id'), (string) $c->get('key_secret'))->acceptJson()->asJson()->connectTimeout(5)->timeout(20);
    }

    public function check(Connection $c): void
    {
        $mode = $c->get('mode');
        if (! preg_match('/^rzp_(test|live)_\w+$/', (string) $c->get('key_id'), $m)) {
            throw new RuntimeException('The key ID should start with rzp_test_ or rzp_live_.');
        }
        if ($m[1] !== $mode) {
            throw new RuntimeException("This is a {$m[1]} key, but the mode is set to {$mode}. Change one of them.");
        }
        $response = self::api($c)->get('/payments', ['count' => 1]);
        if ($response->status() === 401) {
            throw new RuntimeException('Razorpay did not accept this key ID and secret.');
        }
        $response->throw();
    }

    public function authentic(Request $request, Connection $c): bool
    {
        $secret = (string) $c->get('webhook_secret');

        return $secret !== '' && hash_equals(hash_hmac('sha256', $request->getContent(), $secret), (string) $request->header('X-Razorpay-Signature'));
    }

    /** Keeps only what the books need. Card, UPI and contact details in the call are never saved. */
    public function events(Request $request, Connection $c): array
    {
        $body = json_decode($request->getContent(), true) ?: [];
        $part = fn (string $name, array $keys) => ($entity = data_get($body, "payload.{$name}.entity")) ? array_intersect_key($entity, array_flip($keys)) : null;

        return [[$request->header('X-Razorpay-Event-Id'), [
            'event' => (string) ($body['event'] ?? ''),
            'link' => $part('payment_link', ['id', 'order_id', 'reference_id', 'status', 'amount', 'amount_paid']),
            'payment' => $part('payment', ['id', 'order_id', 'amount', 'currency', 'status', 'captured', 'method', 'error_description', 'created_at']),
            'refund' => $part('refund', ['id', 'payment_id', 'amount', 'status', 'created_at']),
        ]]];
    }

    public function handle(HookEvent $event, Connection $c): ?int
    {
        return PayLinks::fromHook($event->payload, $c);
    }
}
