<?php

namespace App\Models;

use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Record
{
    protected $casts = ['changes' => 'array'];

    public static function record(string $action, ?Model $subject = null, ?array $changes = null, ?string $summary = null): void
    {
        if (app(Tenant::class)->id() === null) {
            return;
        }
        self::create([
            'user_id' => auth()->id(), 'action' => $action, 'changes' => $changes,
            'summary' => $summary ?? ($subject && method_exists($subject, 'auditName') ? $subject->auditName() : null),
            'subject_type' => $subject ? class_basename($subject) : null, 'subject_id' => $subject?->getKey(),
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
