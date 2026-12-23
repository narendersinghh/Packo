<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\CustomField;
use App\Models\LostReason;
use App\Models\Source;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Small lists used by almost every screen, cached per company and cleared when any of them changes. */
class Lookups
{
    private static function key(int $companyId): string
    {
        return "lookups:{$companyId}";
    }

    public static function all(): array
    {
        $tenant = app(Tenant::class);

        return Cache::remember(self::key($tenant->id()), 3600, fn () => [
            'stages' => Stage::orderBy('position')->get(['id', 'name', 'color', 'kind', 'is_initial'])->toArray(),
            'sources' => Source::orderBy('name')->get(['id', 'name'])->toArray(),
            'lostReasons' => LostReason::orderBy('name')->get(['id', 'name'])->toArray(),
            'fields' => CustomField::where('active', true)->orderBy('position')->get(['id', 'label', 'type', 'options', 'required'])->toArray(),
            'users' => User::inCompany()->orderBy('name')->get(['id', 'name', 'role', 'active'])->toArray(),
            'branches' => Branch::orderBy('name')->get(['id', 'name', 'state_code', 'active'])->toArray(),
            'taskTypes' => $tenant->company()->setting('task_types'),
        ]);
    }

    public static function forget(?int $companyId): void
    {
        if ($companyId) {
            Cache::forget(self::key($companyId));
            // Once more when the change is really saved: until then, another request would keep the old list again.
            DB::afterCommit(fn () => Cache::forget(self::key($companyId)));
        }
    }
}
