<?php

namespace Tests\Support;

use App\Events\WhatsAppReceived;
use App\Models\AiAgent;
use App\Models\Connection;
use App\Models\Lead;
use App\Models\WaChat;
use App\Models\WaMessage;
use App\Services\Sender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** A made-up Claude and a made-up WhatsApp. Nothing leaves the computer. */
trait WithAi
{
    protected object $sender;

    protected function connectAi(array $config = []): Connection
    {
        return Connection::updateOrCreate(['provider' => 'claude'], ['active' => true, 'config' => ['key' => 'sk-ant-test-only', 'model' => 'claude-opus-5-6', 'limit' => '1000', 'rate' => '90', ...$config]]);
    }

    /** Each answer is a string, an array for a structured answer, or a full message. */
    protected function claudeSays(mixed ...$answers): void
    {
        $sequence = Http::sequence();
        foreach ($answers as $a) {
            $sequence->push(is_array($a) && isset($a['content']) ? $a + self::message('') : self::message(is_array($a) ? json_encode($a) : $a));
        }
        Http::fake(['api.anthropic.com/v1/messages' => $sequence]);
        Http::preventStrayRequests();
    }

    protected static function message(string $text, string $stop = 'end_turn'): array
    {
        return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => $stop,
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 100, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]];
    }

    protected static function agentSays(string $reply, array $details = [], string $handover = 'none'): array
    {
        return ['reply' => $reply, 'details' => $details, 'handover' => $handover];
    }

    protected function agent(array $data = []): AiAgent
    {
        return AiAgent::create(['active' => true, 'mode' => 'auto', 'facts' => 'We serve all of India. Office phone 98100 00001.', ...$data]);
    }

    /** Record what would be sent on WhatsApp. */
    protected function fakeWhatsApp(): void
    {
        $this->sender = new class extends Sender
        {
            public array $sent = [];

            public ?\Throwable $fail = null;

            public function text(WaChat $chat, string $body, string $sender, array $buttons = []): WaMessage
            {
                if ($this->fail) {
                    throw $this->fail;
                }
                $this->sent[] = ['text' => $body, 'by' => $sender, 'buttons' => $buttons];

                return WaMessage::create(['chat_id' => $chat->id, 'direction' => 'out', 'sender' => $sender, 'body' => $body, 'status' => 'sent']);
            }
        };
        $this->app->instance(Sender::class, $this->sender);
    }

    protected function chat(?Lead $lead = null, array $data = []): WaChat
    {
        return WaChat::create(['lead_id' => $lead?->id, 'phone' => '919000000001', 'name' => 'Asha', 'last_in_at' => now(), ...$data])->fresh();
    }

    protected function customerWrites(WaChat $chat, string $text): WaMessage
    {
        $m = WaMessage::create(['chat_id' => $chat->id, 'direction' => 'in', 'sender' => 'customer', 'body' => $text, 'status' => 'received']);
        $chat->update(['last_in_at' => now()]);
        event(new WhatsAppReceived($chat->fresh(), $m));
        $chat->refresh();

        return $m;
    }

    protected function texts(): array
    {
        return array_column($this->sender->sent, 'text');
    }

    protected function lastPrompt(): array
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/messages'))->last()[0]->data();
    }
}
