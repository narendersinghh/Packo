<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use App\Models\Lead;

/** Writes creations, edits and deletions of this model to the audit log. */
trait Audited
{
    /** The name shown in the activity log. */
    public function auditName(): ?string
    {
        return $this->name ?? $this->number ?? $this->title ?? $this->label ?? ($this->lead_id ? Lead::withTrashed()->whereKey($this->lead_id)->value('name') : null);
    }

    public static function bootAudited(): void
    {
        static::created(fn ($m) => AuditLog::record('created', $m));
        static::deleted(fn ($m) => AuditLog::record('deleted', $m));
        static::updated(function ($m) {
            $hidden = [...$m->getHidden(), 'updated_at', 'last_assigned_at', 'bank_details', 'token_hash', 'viewed_at'];
            $changes = [];
            foreach (array_keys($m->getChanges()) as $key) {
                if ($key === 'bank_details') {
                    // Customers pay into this account, so a change must be seen, but the numbers stay out of the log.
                    $changes[$key] = ['(hidden)', '(changed)'];
                }
                if (! in_array($key, $hidden, true)) {
                    $changes[$key] = [$m->getRawOriginal($key), $m->getAttributes()[$key] ?? null];
                }
            }
            if ($changes) {
                AuditLog::record('updated', $m, $changes);
            }
        });
    }
}
