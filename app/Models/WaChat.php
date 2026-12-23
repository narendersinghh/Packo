<?php

namespace App\Models;

use App\Services\WhatsApp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WaChat extends Record
{
    protected $casts = ['bot_state' => 'array', 'last_in_at' => 'datetime', 'last_message_at' => 'datetime', 'opted_out_at' => 'datetime', 'marketing_stopped_at' => 'datetime'];

    protected static function booted(): void
    {
        parent::booted();
        static::saved(fn () => WhatsApp::changed());
    }

    /** The name shown in the activity log. */
    public function auditName(): ?string
    {
        return $this->name ?? $this->phone;
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WaMessage::class, 'chat_id');
    }

    /** WhatsApp allows free text only within 24 hours of the customer's last message. */
    public function open(): bool
    {
        return ! $this->opted_out_at && $this->last_in_at?->gt(now()->subDay()) === true;
    }

    /** Sales staff see chats of their own leads and chats given to them. */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->seesAll()) {
            $query->where(fn ($q) => $q->where('assignee_id', $user->id)->orWhereIn('lead_id', Lead::visibleTo($user)->select('id')));
        }
    }
}
