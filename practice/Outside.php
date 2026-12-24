<?php

namespace Practice;

use App\Support\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** The answers that the real services would give. */
class Outside
{
    /** @return mixed null when nobody knows the address; Laravel then refuses the request */
    public static function answer(Request $r): mixed
    {
        $path = trim((string) parse_url($r->url(), PHP_URL_PATH), '/');
        $path = preg_replace('~^v[\d.]+/~', '', $path);

        return match (parse_url($r->url(), PHP_URL_HOST)) {
            'graph.facebook.com' => self::meta($r, $path),
            'lookaside.fbsbx.com' => Http::response(self::photo(), 200, ['Content-Type' => 'image/png']),
            'api.razorpay.com' => self::razorpay($r, $path),
            'api.anthropic.com' => self::claude($r, $path),
            'mapi.indiamart.com' => Http::response(['CODE' => 200, 'STATUS' => 'SUCCESS', 'RESPONSE' => []]),
            default => null,
        };
    }

    private static function meta(Request $r, string $path): mixed
    {
        [$id, $part] = [...explode('/', $path), ''];
        if ($part === 'messages') {
            $m = $r->data();
            if (($m['status'] ?? '') === 'read') {
                return Http::response(['success' => true]);
            }
            $to = ltrim((string) ($m['to'] ?? $m['recipient'] ?? ''), '+');
            // Numbers that end with 0000 act as people without WhatsApp, to see how a failure looks.
            if (str_ends_with($to, '0000')) {
                return Http::response(['error' => ['code' => 131026, 'message' => 'Message undeliverable']], 400);
            }
            $wamid = 'wamid.PRACTICE'.Str::random(24);
            foreach (['sent' => 1, 'delivered' => 3, 'read' => 8] as $status => $seconds) {
                Report::dispatch(app(Tenant::class)->id(), $wamid, $to, $status)->delay(now()->addSeconds($seconds));
            }

            return Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['input' => $to, 'wa_id' => $to]], 'messages' => [['id' => $wamid]]]);
        }
        if ($part === 'message_templates') {
            return Http::response(['data' => self::templates()]);
        }
        if ($part === 'media') {
            return Http::response(['id' => '88'.random_int(1000000, 9999999)]);
        }
        if ($part === 'subscribed_apps') {
            return Http::response(['success' => true]);
        }
        if ($lead = Cache::get("practice:lead:{$id}")) {
            return Http::response($lead);
        }
        if (str_starts_with($id, '77')) {
            return Http::response(['id' => $id, 'url' => "https://lookaside.fbsbx.com/practice/{$id}", 'mime_type' => 'image/png', 'file_size' => strlen(self::photo())]);
        }

        return Http::response(['id' => $id, 'name' => $id === '6001' ? 'Moving quote form' : 'Family with boxes', 'campaign' => ['id' => '5001', 'name' => 'House shifting offer'], 'display_phone_number' => '+91 90000 00000', 'verified_name' => 'Practice']);
    }

    /** @return array<int, array> */
    private static function templates(): array
    {
        $t = fn (string $id, string $name, string $category, string $text, array $example, array $more = []) => ['id' => $id, 'name' => $name, 'language' => 'en', 'status' => 'APPROVED', 'category' => $category, 'parameter_format' => 'POSITIONAL',
            'components' => [['type' => 'BODY', 'text' => $text, 'example' => ['body_text' => [$example]]], ...$more]];

        return [
            $t('9001', 'quotation_ready', 'UTILITY', 'Hello {{1}}, your quotation for the move from {{2}} to {{3}} is ready.', ['Asha', 'Delhi', 'Pune']),
            $t('9002', 'payment_link', 'UTILITY', 'Hello {{1}}, here is your link for {{2}}. Amount: {{3}}. Pay here: {{4}} Thank you.', ['Asha', 'the advance', '₹5,000', 'https://example.com']),
            $t('9005', 'quotation_link', 'UTILITY', 'Hello {{1}}, your moving quotation {{2}} for {{3}} is ready. Read and accept it here: {{4}} Thank you.', ['Asha', 'QT/1', '₹25,000', 'https://example.com']),
            $t('9003', 'payment_reminder', 'UTILITY', 'Hello {{1}}, invoice {{2}} has {{3}} still to pay, due on {{4}}. Thank you.', ['Asha', 'INV/1', '₹5,000', '5 Jan 2027']),
            $t('9004', 'festival_offer', 'MARKETING', 'Hello {{1}}, get free packing of your kitchen on moves booked this month.', ['Asha'], [['type' => 'FOOTER', 'text' => 'Reply STOP to get no more offers'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'I am interested']]]]),
        ];
    }

    private static function razorpay(Request $r, string $path): mixed
    {
        if ($path === 'payments') {
            return Http::response(['count' => 0, 'items' => []]);
        }
        if ($path === 'payment_links') {
            $id = 'plink_'.Str::random(14);
            $link = [...$r->data(), 'id' => $id, 'order_id' => null, 'status' => 'created', 'amount_paid' => 0, 'payments' => [], 'short_url' => url("/practice/pay/{$id}"), 'company' => app(Tenant::class)->id()];
            Cache::forever("practice:pay:{$id}", $link);

            return Http::response($link);
        }
        [, $id, $what] = [...explode('/', $path), '', ''];
        $link = Cache::get("practice:pay:{$id}");
        if (! $link) {
            return Http::response(['error' => ['description' => 'The id provided does not exist']], 400);
        }
        if ($what === 'cancel') {
            if ($link['status'] !== 'created') {
                return Http::response(['error' => ['description' => "Payment link is already {$link['status']}"]], 400);
            }
            Cache::forever("practice:pay:{$id}", $link = [...$link, 'status' => 'cancelled']);
        }

        return Http::response($link);
    }

    /** Simple fixed rules, only to see how the screens work. The real AI understands far more. */
    private static function claude(Request $r, string $path): mixed
    {
        if ($path !== 'messages') {
            return Http::response(['id' => 'practice', 'type' => 'model']);
        }
        $in = $r->data();
        $text = fn (string $t) => [['type' => 'text', 'text' => $t]];
        $last = end($in['messages']);
        $parts = $last['content'];
        $said = is_string($parts) ? $parts : implode("\n", array_column($parts, 'text'));
        $stop = 'end_turn';
        if (isset($in['output_config']['format']['schema']['properties']['reply'])) {
            $content = $text(json_encode(self::agent(json_decode($said, true) ?: [])));
        } elseif (isset($in['output_config']['format'])) {
            $content = $text(json_encode(['summary' => 'Practice summary: the customer asked for a move and waits for the next step. The real AI writes this from the whole history.', 'next_step' => 'Call the customer and confirm the moving date.']));
        } elseif (is_array($parts) && ($parts[0]['type'] ?? '') === 'tool_result') {
            $content = $text(self::told((string) $parts[0]['content']));
        } else {
            $stop = 'tool_use';
            [$tool, $given] = self::tool($said);
            $schema = collect($in['tools'])->firstWhere('name', $tool)['input_schema']['properties'];
            $content = [['type' => 'tool_use', 'id' => 'toolu_'.Str::random(16), 'name' => $tool, 'input' => [...array_map(fn () => null, $schema), ...$given]]];
        }

        return Http::response(['id' => 'msg_practice', 'type' => 'message', 'role' => 'assistant', 'model' => $in['model'], 'content' => $content, 'stop_reason' => $stop,
            'usage' => ['input_tokens' => intdiv(strlen($r->body()), 4), 'output_tokens' => 120, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]);
    }

    private static function tool(string $q): array
    {
        if (preg_match('/(note|remind|task|follow).*?lead\D{0,3}(\d+)/i', $q, $m)) {
            $note = strtolower($m[1]) === 'note';

            return ['propose_action', ['lead_id' => \App\Models\Lead::where('number', $m[2])->value('id') ?? (int) $m[2], 'action' => $note ? 'note' : 'task', 'text' => 'Practice: '.Str::limit(trim(Str::afterLast($q, "\n")), 80), 'when' => $note ? null : now()->addDay()->format('Y-m-d').' 11:00']];
        }

        return match (true) {
            (bool) preg_match('/invoice|owe|unpaid|due/i', $q) => ['find_invoices', ['status' => 'unpaid']],
            (bool) preg_match('/payment|received|collected/i', $q) => ['find_payments', []],
            (bool) preg_match('/quot/i', $q) => ['find_quotations', []],
            (bool) preg_match('/job|move|loading/i', $q) => ['find_jobs', []],
            (bool) preg_match('/task/i', $q) => ['my_tasks', []],
            default => ['find_leads', []],
        };
    }

    private static function told(string $json): string
    {
        $d = json_decode($json, true) ?: [];
        if (isset($d['ok'])) {
            return 'I prepared this for you. Press the button below if it is right.';
        }
        if (isset($d['error'])) {
            return 'That did not work: '.$d['error'];
        }
        $rows = collect($d)->first(fn ($v) => is_array($v) && array_is_list($v)) ?? [];
        $lines = array_map(function ($x) {
            $name = $x['name'] ?? $x['number'] ?? $x['title'] ?? 'Record';

            return '- '.(isset($x['link']) ? "[{$name}]({$x['link']})" : $name).(isset($x['amount']) ? ", {$x['amount']}" : '').(isset($x['status']) ? ", {$x['status']}" : '');
        }, array_slice($rows, 0, 6));

        if (! $rows) {
            return 'I found nothing for this.';
        }

        return 'I found '.($d['total_found'] ?? count($rows)).(isset($d['total_amount']) ? " with a total of {$d['total_amount']}" : '').". The first ones:\n\n".implode("\n", $lines);
    }

    private static function agent(array $s): array
    {
        $known = $s['known_details'] ?? [];
        $said = implode("\n", array_column(array_filter($s['conversation'] ?? [], fn ($m) => $m['from'] === 'customer'), 'text'));
        $end = fn ($e) => array_fill_keys(["{$e}_address", "{$e}_city", "{$e}_pincode", "{$e}_floor", "{$e}_lift"], null);
        $d = [...$end('pickup'), ...$end('drop'), 'home_size' => null, 'move_date' => null, 'special_items' => null];
        if (preg_match('/from\s+([a-z]+)\s+to\s+([a-z]+)/i', $said, $m)) {
            [$d['pickup_city'], $d['drop_city']] = [ucfirst(strtolower($m[1])), ucfirst(strtolower($m[2]))];
        }
        if (preg_match('/(\d)\s*(bhk|rk)/i', $said, $m)) {
            $d['home_size'] = "{$m[1]} ".strtoupper($m[2]);
        }
        if (preg_match('/\b(\d{1,2})\s+(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*/i', $said, $m)) {
            $day = \Carbon\Carbon::parse("{$m[1]} {$m[2]}");
            $d['move_date'] = ($day->isPast() ? $day->addYear() : $day)->toDateString();
        }
        $has = fn ($k) => ! empty($d[$k]) || ! empty($known[$k]);
        $handover = preg_match('/broken|damage|complain/i', $said) ? 'complaint' : 'none';

        return ['details' => $d, 'handover' => $handover, 'reply' => $handover !== 'none' ? '' : match (true) {
            ! $has('pickup_city') || ! $has('drop_city') => 'Thank you for writing. From which city to which city are you moving?',
            ! $has('home_size') => 'Thank you. How big is your home, for example 1 BHK or 2 BHK?',
            ! $has('move_date') => 'Thank you. On which day would you like to move?',
            default => 'Thank you, I have noted your details. Our team will get back to you.',
        }];
    }

    private static function photo(): string
    {
        $i = imagecreatetruecolor(480, 320);
        imagefill($i, 0, 0, imagecolorallocate($i, 243, 226, 208));
        imagefilledrectangle($i, 140, 90, 340, 250, imagecolorallocate($i, 140, 90, 50));
        imagefilledrectangle($i, 225, 90, 255, 250, imagecolorallocate($i, 255, 194, 26));
        imagestring($i, 5, 165, 270, 'Practice photo', imagecolorallocate($i, 43, 24, 16));
        ob_start();
        imagepng($i);

        return ob_get_clean();
    }
}
