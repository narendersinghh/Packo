<?php

namespace App\Models;

use App\Connections\Provider;
use Illuminate\Support\Str;

class Connection extends Record
{
    protected $casts = ['config' => 'encrypted:array', 'hook_token' => 'encrypted', 'active' => 'boolean', 'last_ok_at' => 'datetime', 'last_event_at' => 'datetime'];

    protected $hidden = ['config', 'hook_token', 'hook_hash'];

    protected static function booted(): void
    {
        parent::booted();
        static::creating(function (self $c) {
            $c->hook_token ??= Str::random(48);
            $c->hook_hash = hash('sha256', $c->hook_token);
            $c->config ??= [];
        });
    }

    /** The current company's working connection, or null when it is switched off or was never set up. */
    public static function for(string $provider): ?self
    {
        return self::where(['provider' => $provider, 'active' => true])->first();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return ($this->config[$key] ?? null) ?: $default;
    }

    public function provider(): Provider
    {
        return Provider::find($this->provider);
    }

    public function hookUrl(): string
    {
        return url("/hooks/{$this->provider}/{$this->hook_token}");
    }

    /** Shown to the admin on the Connections page. */
    public function failed(string $message): void
    {
        $this->update(['last_error' => mb_substr($message, 0, 500)]);
    }

    public function worked(): void
    {
        $this->update(['last_ok_at' => now(), 'last_error' => null]);
    }
}
