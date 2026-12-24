<?php

namespace Practice;

use App\Http\Controllers\HookController;
use App\Models\Connection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Calls Packo the way the real service would, with the right signature. */
class Hook
{
    public static function send(string $provider, array $data): Response
    {
        $c = Connection::for($provider) ?? abort(422, 'Connect the practice accounts first.');
        $body = json_encode($data);
        $sign = fn (string $key) => hash_hmac('sha256', $body, (string) $c->get($key));
        $server = ['CONTENT_TYPE' => 'application/json'] + match ($provider) {
            'whats-app', 'meta-leads' => ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.$sign('app_secret')],
            'razorpay' => ['HTTP_X_RAZORPAY_SIGNATURE' => $sign('webhook_secret'), 'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_'.uniqid()],
            default => [],
        };

        return app(HookController::class)(Request::create('/practice', 'POST', [], [], [], $server, $body), $provider, $c->hook_token);
    }

    public static function whatsApp(array $value): Response
    {
        return self::send('whats-app', ['entry' => [['changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => Connection::for('whats-app')?->get('phone_id')], ...$value]]]]]]);
    }
}
