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
            'stages' => self::stages(),
            'sources' => Source::orderBy('name')->get(['id', 'name'])->toArray(),
            'lostReasons' => LostReason::orderBy('name')->get(['id', 'name'])->toArray(),
            'fields' => CustomField::where('active', true)->orderBy('position')->get(['id', 'label', 'type', 'options', 'required'])->toArray(),
            'users' => User::inCompany()->orderBy('name')->get(['id', 'name', 'role', 'active'])->toArray(),
            'branches' => Branch::orderBy('name')->get(['id', 'name', 'state_code', 'active'])->toArray(),
            'taskTypes' => $tenant->company()->setting('task_types'),
        ]);
    }

    /** The colour says how far a lead is: from chocolate at the start to Packo's yellow when it is won. Lost leads are grey-brown. */
    private static function stages(): array
    {
        $range = ['#7a3e1d', '#94522a', '#ab6830', '#c07a3e', '#d18b45', '#e5a533', '#ffc21a'];
        $stages = Stage::orderBy('position')->get(['id', 'name', 'kind', 'is_initial'])->toArray();
        $last = max(1, count(array_filter($stages, fn ($s) => $s['kind'] !== 'lost')) - 1);
        $i = 0;

        foreach ($stages as &$s) {
            $s['color'] = $s['kind'] === 'lost' ? '#a39184' : $range[(int) round(min($i++, $last) / $last * 6)];
        }

        return $stages;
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
