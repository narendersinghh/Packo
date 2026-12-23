<?php

namespace App\Connections;

use App\Models\Connection;
use App\Services\Ai;
use Illuminate\Http\Client\ConnectionException;

/** Anthropic's Claude, used for the WhatsApp AI agent, the staff assistant and lead summaries. */
class Claude extends Provider
{
    public function label(): string
    {
        return 'Claude AI';
    }

    public function group(): string
    {
        return 'AI';
    }

    public function about(): string
    {
        return 'Answers customers on WhatsApp, helps staff find records, and summarises leads. You pay Anthropic for what is used, up to your own monthly limit.';
    }

    public function fields(): array
    {
        return [
            'key' => ['label' => 'API key', 'secret' => true, 'required' => true, 'hint' => 'Starts with sk-ant-'],
            'model' => ['label' => 'Model', 'required' => true, 'options' => array_map(fn ($m) => $m['label'], Ai::MODELS),
                'hint' => 'Opus gives the best answers. Anthropic keeps the text sent to Opus 5.6 for 30 days. Sonnet and Haiku cost less.'],
            'limit' => ['label' => 'Most to spend in a month (₹)', 'required' => true, 'hint' => 'Packo stops using AI when this amount is reached, until the next month starts.'],
            'rate' => ['label' => 'Rupees for one US dollar', 'required' => true, 'hint' => 'Anthropic charges in dollars. Enter the rate your bank uses, with its charges and tax if you want them counted.'],
        ];
    }

    public function steps(): array
    {
        return [
            'Open platform.claude.com, make an account for your company and add credit under Billing.',
            'Under API keys, create a key for Packo and paste it below.',
            'Set a spending limit there too. It protects you if the key is ever used outside Packo.',
        ];
    }

    /** Looks up the model. This request is free. */
    public function check(Connection $c): void
    {
        if (! Ai::terms($c)) {
            throw new \RuntimeException('Enter the monthly limit and the rupees for one US dollar as plain numbers, such as 2000 and 90.');
        }
        try {
            $r = Ai::http($c, 15)->get('https://api.anthropic.com/v1/models/'.$c->get('model'));
        } catch (ConnectionException) {
            throw new \RuntimeException('Anthropic did not answer. Try again in a few minutes.');
        }
        if (! $r->successful()) {
            throw new \RuntimeException(Ai::explain($r->status()));
        }
    }
}
