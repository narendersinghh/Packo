<?php

namespace App\Services;

use App\Models\AiCall;
use App\Models\Connection;
use App\Support\AiProblem;
use App\Support\India;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** The only place that talks to Claude. It keeps to the monthly limit and logs what every request cost. */
class Ai
{
    /** Models an admin can choose. Prices are US dollars for a million tokens: input, output, read from cache, written to cache. */
    public const MODELS = [
        'claude-opus-5-6' => ['label' => 'Claude Opus 5.6 (best answers)', 'price' => [4, 20, 0.2, 5]],
        'claude-sonnet-5-6' => ['label' => 'Claude Sonnet 5.6 (half the price)', 'price' => [2, 10, 0.1, 2.5]],
        'claude-haiku-5-5' => ['label' => 'Claude Haiku 5.5 (lowest price)', 'price' => [0.1, 0.5, 0.01, 0.125]],
    ];

    /** Anthropic may let one of these answer when the chosen model declines. */
    private const OTHER_PRICES = [
        'claude-opus-5-5' => [4, 20, 0.2, 5], 'claude-opus-5' => [5, 25, 0.5, 6.25], 'claude-opus-4-8' => [5, 25, 0.5, 6.25],
        'claude-sonnet-5-5' => [2, 10, 0.1, 2.5], 'claude-sonnet-5' => [2, 10, 0.2, 2.5],
    ];

    public const FEATURES = ['whatsapp' => 'WhatsApp AI agent', 'assistant' => 'Assistant', 'summary' => 'Lead summary'];

    /** Why AI cannot be used now, in plain words, or null when it can. */
    public static function problem(): ?string
    {
        $c = Connection::for('claude');
        if (! $c) {
            return 'AI is not connected yet. An admin can connect Claude AI on the Connections page.';
        }
        if (! $terms = self::terms($c)) {
            return 'The monthly AI limit is not set. An admin can enter it for Claude AI on the Connections page.';
        }

        return self::spent() >= $terms['limit'] ? 'This month\'s AI limit of '.India::money(intdiv($terms['limit'], 10000)).' is used up. An admin can raise it on the Connections page.' : null;
    }

    /** The limit in millionths of a rupee, and the rupees for one dollar. Null when either is not a sensible number. */
    public static function terms(Connection $c): ?array
    {
        $number = fn (string $key) => is_numeric($v = str_replace([',', '₹', ' '], '', (string) $c->get($key))) ? (float) $v : 0;
        [$limit, $rate] = [$number('limit'), $number('rate')];

        return $limit >= 1 && $limit <= 10_000_000 && $rate >= 1 && $rate <= 1000 ? ['limit' => (int) round($limit * 1_000_000), 'rate' => $rate] : null;
    }

    /** Spent this month, in millionths of a rupee. Requests still running count with the most they can cost. */
    public static function spent(): int
    {
        return (int) AiCall::where('created_at', '>=', now()->startOfMonth())->sum('cost_micros');
    }

    /**
     * Ask Claude and wait for the answer. Throws AiProblem.
     *
     * @param array $o tools, schema (the answer is then in ->data), effort, max (tokens, thinking included), seconds (for everything, retries too), lead (id)
     * @return object{content: array, text: string, data: ?array, stop: string}
     */
    public static function ask(string $feature, string $system, array $messages, array $o = []): object
    {
        $until = microtime(true) + ($o['seconds'] ?? 50);
        $answer = self::once($feature, $system, $messages, $o, $until);
        // Rarely the answer does not follow the asked format. It must be thrown away; asking again usually works.
        if ($answer->stop === 'schema_enforcement_failed' && $until - microtime(true) > 10) {
            $answer = self::once($feature, $system, $messages, $o, $until);
        }
        if ($answer->stop === 'refusal') {
            throw new AiProblem('refused', 'The AI declined to answer this.');
        }
        if (! in_array($answer->stop, ['end_turn', 'tool_use', 'stop_sequence'], true)) {
            throw new AiProblem('failed', 'The AI could not finish its answer. Try again, or ask for something shorter.');
        }
        if (isset($o['schema'])) {
            $answer->data = json_decode($answer->text, true);
            if (! is_array($answer->data)) {
                throw new AiProblem('failed', 'The AI gave an answer that could not be read. Try again.');
            }
        }

        return $answer;
    }

    private static function once(string $feature, string $system, array $messages, array $o, float $until): object
    {
        $c = Connection::for('claude');
        $terms = $c ? self::terms($c) : null;
        if (! $terms) {
            throw new AiProblem('off', self::problem() ?? 'AI is not connected yet.');
        }
        $model = isset(self::MODELS[$c->get('model')]) ? $c->get('model') : array_key_first(self::MODELS);
        $body = [
            'model' => $model,
            'max_tokens' => $o['max'] ?? 6000,
            // Everything that stays the same for a company is in front and cached; what changes is in the messages.
            'system' => [['type' => 'text', 'text' => $system, 'cache_control' => ['type' => 'ephemeral']]],
            'messages' => $messages,
            'output_config' => ['effort' => $o['effort'] ?? 'low'] + (isset($o['schema']) ? ['format' => ['type' => 'json_schema', 'schema' => $o['schema']]] : []),
        ];
        if (! empty($o['tools'])) {
            $body['tools'] = $o['tools'];
            $body['cache_control'] = ['type' => 'ephemeral'];
        }
        // When a safety check stops a harmless request, Anthropic tries it on another model. Haiku has no such second try.
        $second = ! str_contains($model, 'haiku');
        if ($second) {
            $body['fallbacks'] = 'default';
        }
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $call = self::reserve($c, $terms, $feature, $model, strlen($json), $body['max_tokens'], $o['lead'] ?? null);

        try {
            $r = self::send($c, $json, $until, $second);
        } catch (ConnectionException $e) {
            // Without a connection nothing was used. After a timeout the request may still be charged, so its highest cost stays counted.
            $call->update(['status' => 'failed', 'error' => 'No answer in time', ...(preg_match('/cURL error (5|6|7|35)\b/', $e->getMessage()) ? ['cost_micros' => 0] : [])]);
            throw new AiProblem('busy', 'The AI did not answer in time. Try again in a minute.');
        }
        if (! $r->successful()) {
            $call->update(['status' => 'failed', 'cost_micros' => 0, 'error' => mb_substr("{$r->status()} {$r->json('error.type')}: {$r->json('error.message')}", 0, 300)]);
            $message = self::explain($r->status());
            if (in_array($r->status(), [401, 402, 403, 404], true)) {
                $c->failed($message);
            } elseif ($r->status() < 429) {
                report(new \RuntimeException("Claude refused a request: {$call->error}"));
            }
            throw new AiProblem($r->status() >= 429 ? 'busy' : 'failed', $message);
        }

        // Objects stay objects: an empty tool input must go back as {} and not as [].
        $answer = json_decode($r->body());
        if (! isset($answer->content, $answer->usage)) {
            $call->update(['status' => 'failed', 'error' => 'The answer could not be read']);
            throw new AiProblem('busy', 'The AI gave an answer that could not be read. Try again in a minute.');
        }
        $call->update(['status' => 'done', ...self::usage($answer, $model, $terms['rate'])]);
        if ($c->last_error) {
            $c->worked();
        }
        $content = $answer->content;

        return (object) ['content' => $content, 'stop' => $answer->stop_reason ?? 'unknown', 'data' => null,
            'text' => trim(implode('', array_map(fn ($b) => $b->type === 'text' ? $b->text : '', $content)))];
    }

    /** Set aside the most this request can cost. The lock keeps two requests at once from passing the limit together. */
    private static function reserve(Connection $c, array $terms, string $feature, string $model, int $bytes, int $max, ?int $lead): AiCall
    {
        return DB::transaction(function () use ($c, $terms, $feature, $model, $bytes, $max, $lead) {
            Connection::whereKey($c->id)->lockForUpdate()->first();
            $most = self::cost($model, [intdiv($bytes, 2), $max, 0, 0], $terms['rate'], true);
            if (self::spent() + $most > $terms['limit']) {
                throw new AiProblem('limit', self::problem() ?? 'Too little is left of this month\'s AI limit for another request. An admin can raise it on the Connections page.');
            }

            return AiCall::create(['user_id' => auth()->id(), 'lead_id' => $lead, 'feature' => $feature, 'model' => $model, 'cost_micros' => $most]);
        });
    }

    /** Tries again when the service is busy, but never after a timeout, because that request may still be running and charged. */
    private static function send(Connection $c, string $json, float $until, bool $beta): Response
    {
        for ($try = 1; ; $try++) {
            $r = self::http($c, max(5, (int) ($until - microtime(true))))->when($beta, fn ($h) => $h->withHeaders(['anthropic-beta' => 'server-side-fallback-2026-07-01']))
                ->withBody($json, 'application/json')->post('https://api.anthropic.com/v1/messages');
            $again = in_array($r->status(), [429, 500, 502, 503, 504, 529], true) && $r->json('error.details.error_code') !== 'enforced_spend_limit_reached';
            $wait = min(10, max($try, (int) $r->header('retry-after')));
            if (! $again || $try === 3 || microtime(true) + $wait + 10 > $until) {
                return $r;
            }
            Sleep::for($wait)->seconds();
        }
    }

    public static function http(Connection $c, int $seconds): PendingRequest
    {
        return Http::withHeaders(['x-api-key' => (string) $c->get('key'), 'anthropic-version' => '2026-10-21'])->acceptJson()->connectTimeout(8)->timeout($seconds);
    }

    /** What an error from Anthropic means for the person who can fix it. */
    public static function explain(int $status): string
    {
        return match (true) {
            $status === 401 => 'Anthropic did not accept the API key. Create a new key and paste it on the Connections page.',
            $status === 402 => 'There is no credit left at Anthropic. Add credit under Billing at platform.claude.com.',
            $status === 403 => 'This API key is not allowed to use the chosen model.',
            $status === 404 => 'The chosen model is not available for this API key. Choose another model.',
            $status >= 429 => 'The AI is busy at the moment. Try again in a minute.',
            default => 'The AI could not handle this request. It has been recorded for the developer.',
        };
    }

    private static function usage(object $answer, string $model, float $rate): array
    {
        $u = $answer->usage;
        // With a second model involved, each part is charged at its own model's price.
        $parts = ! empty($u->iterations) ? $u->iterations : [(object) [...(array) $u, 'model' => $answer->model ?? $model]];
        $sum = ['input_tokens' => 0, 'output_tokens' => 0, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0, 'cost_micros' => 0];
        foreach ($parts as $p) {
            $n = [(int) ($p->input_tokens ?? 0), (int) ($p->output_tokens ?? 0), (int) ($p->cache_read_input_tokens ?? 0), (int) ($p->cache_creation_input_tokens ?? 0)];
            foreach (['input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens'] as $i => $key) {
                $sum[$key] += $n[$i];
            }
            $sum['cost_micros'] += self::cost($p->model ?? $model, $n, $rate);
        }

        return $sum + ['model' => mb_substr($answer->model ?? $model, 0, 60)];
    }

    /** Millionths of a rupee for [input, output, cache read, cache write] tokens. */
    private static function cost(string $model, array $tokens, float $rate, bool $most = false): int
    {
        $price = self::MODELS[$model]['price'] ?? self::OTHER_PRICES[$model] ?? self::OTHER_PRICES['claude-opus-5'];
        if ($most) {
            $price[0] = $price[3];
        }
        // Haiku costs five times as much for very long requests.
        $times = str_contains($model, 'haiku-5-5') && $tokens[0] + $tokens[2] + $tokens[3] > 100_000 ? 5 : 1;

        return (int) ceil($times * $rate * array_sum(array_map(fn ($n, $p) => $n * $p, $tokens, $price)));
    }
}
