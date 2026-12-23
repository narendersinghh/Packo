<?php

namespace App\Models;

use App\Services\WhatsApp;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaMessage extends Record
{
    protected $casts = ['meta' => 'array', 'billed' => 'boolean'];

    protected $hidden = ['media_path'];

    protected static function booted(): void
    {
        parent::booted();
        static::saved(fn () => WhatsApp::changed());
    }

    public function chat(): BelongsTo
    {
        return $this->belongsTo(WaChat::class, 'chat_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** One line for lists. */
    public function summary(): string
    {
        $kind = ['image' => 'Photo', 'video' => 'Video', 'audio' => 'Voice message', 'document' => 'Document', 'location' => 'Location'][$this->type] ?? 'Message';

        return mb_substr(preg_replace('/\s+/u', ' ', $this->body ?: ($this->media_name ? "{$kind}: {$this->media_name}" : $kind)), 0, 200);
    }

    /** What the screens show. */
    public function toScreen(): array
    {
        $meta = $this->meta ?? [];

        return [
            ...$this->only('id', 'direction', 'sender', 'type', 'body', 'template', 'status', 'error', 'created_at'), 'by' => $this->user?->name,
            'media' => $this->media_path ? ['url' => "/inbox/media/{$this->id}", 'mime' => $this->media_mime, 'name' => $this->media_name] : null,
            'media_note' => $this->media_path || $this->direction === 'out' ? null : ($meta['media_error'] ?? (isset($meta['media_id']) ? 'Downloading the file' : null)),
            'buttons' => $meta['buttons'] ?? null, 'reaction' => $meta['reaction'] ?? null, 'removed' => $meta['removed'] ?? false, 'edited' => $meta['edited'] ?? false,
            'location' => $meta['location'] ?? null, 'unsure' => $this->error_code === WhatsApp::UNSURE,
        ];
    }
}
