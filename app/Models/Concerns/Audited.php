<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;

/** Writes creations, edits and deletions of this model to the audit log. */
trait Audited
{
    public static function bootAudited(): void
    {
        static::created(fn ($m) => AuditLog::record('created', $m));
        static::deleted(fn ($m) => AuditLog::record('deleted', $m));
        static::updated(function ($m) {
            $hidden = [...$m->getHidden(), 'updated_at', 'last_assigned_at', 'bank_details', 'token_hash', 'viewed_at'];
            $changes = [];
            foreach (array_keys($m->getChanges()) as $key) {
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
