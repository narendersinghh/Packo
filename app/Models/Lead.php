<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Lead extends Record
{
    use Audited, SoftDeletes;

    protected $casts = [
        'tags' => 'array', 'custom' => 'array', 'do_not_call' => 'boolean', 'no_reminders' => 'boolean',
        'move_date' => 'date:Y-m-d', 'move_date_to' => 'date:Y-m-d',
        'pickup_lift' => 'boolean', 'drop_lift' => 'boolean', 'pickup_truck_access' => 'boolean', 'drop_truck_access' => 'boolean',
        'next_follow_up_at' => 'datetime', 'booked_at' => 'datetime', 'closed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        parent::booted();
        // A new lead belongs to the branch of its owner, or of the person who adds it.
        static::creating(fn (self $l) => $l->branch_id ??= ($l->owner_id ? User::inCompany()->whereKey($l->owner_id)->value('branch_id') : null) ?? auth()->user()?->branch_id);
    }

    public static function phoneKey(string $phone): string
    {
        return substr(preg_replace('/\D/', '', $phone), -10);
    }

    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->seesAll()) {
            $query->where($query->getModel()->qualifyColumn('owner_id'), $user->id);
        }
    }

    public function address(string $end): string
    {
        return implode(', ', array_filter([$this->{$end.'_address'}, $this->{$end.'_city'}, $this->{$end.'_pincode'}]));
    }

    public function log(string $type, string $body, ?int $userId = null): void
    {
        Activity::create(['lead_id' => $this->id, 'type' => $type, 'body' => $body, 'user_id' => $userId ?? auth()->id()]);
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class);
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function lostReason(): BelongsTo
    {
        return $this->belongsTo(LostReason::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    public function stageChanges(): HasMany
    {
        return $this->hasMany(LeadStageChange::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function calls(): HasMany
    {
        return $this->hasMany(Call::class);
    }

    public function surveys(): HasMany
    {
        return $this->hasMany(Survey::class);
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class);
    }

    public function moves(): HasMany
    {
        return $this->hasMany(Move::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }
}
