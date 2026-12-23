<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use App\Models\VehicleDocument;
use App\Models\Worker;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Tasks before vehicle papers and driving licences run out: 30 days before, 7 days before, and when they have. */
class OperationsReminders
{
    private const STEPS = [0, 7, 30];

    /** The person chosen on the Vehicles page, or else the first manager, or else an admin. */
    public static function person(): ?User
    {
        $chosen = app(Tenant::class)->company()->setting('operations.reminder_user_id');

        return User::inCompany()->where('active', true)->whereIn('role', ['admin', 'manager'])->orderByRaw('id = ? desc', [(int) $chosen])->orderByRaw("role = 'manager' desc")->orderBy('id')->first();
    }

    public static function run(): int
    {
        $who = self::person();
        if (! $who) {
            return 0;
        }
        $made = 0;
        $soon = today()->addDays(max(self::STEPS));
        VehicleDocument::whereNotNull('expires_on')->where('expires_on', '<=', $soon)->whereHas('vehicle', fn ($q) => $q->where('active', true))->with('vehicle')->chunkById(200, function ($docs) use ($who, &$made) {
            foreach ($docs as $doc) {
                $made += self::tell($doc, 'reminded', $doc->expires_on, VehicleDocument::KINDS[$doc->kind].' of '.$doc->vehicle->number, $who);
            }
        });
        Worker::whereNotNull('licence_expires_on')->where('licence_expires_on', '<=', $soon)->where('active', true)->chunkById(200, function ($workers) use ($who, &$made) {
            foreach ($workers as $w) {
                $made += self::tell($w, 'licence_reminded', $w->licence_expires_on, 'Driving licence of '.$w->name, $who);
            }
        });

        return $made;
    }

    private static function tell(Model $record, string $column, Carbon $end, string $what, User $who): int
    {
        $left = (int) round(today()->diffInDays($end->copy()->startOfDay()));
        $step = $left < 0 ? 0 : ($left <= 7 ? 7 : 30);
        $mark = $end->format('Y-m-d').':'.$step;
        if ($record->{$column} === $mark) {
            return 0;
        }

        return DB::transaction(function () use ($record, $column, $mark, $what, $end, $left, $who) {
            // Only one run can set the mark, so running twice never makes two tasks.
            $won = $record->newQuery()->whereKey($record->getKey())->where(fn ($q) => $q->whereNull($column)->orWhere($column, '!=', $mark))->toBase()->update([$column => $mark]);
            if ($won) {
                Task::create(['assignee_id' => $who->id, 'title' => mb_substr($what.($left < 0 ? ' expired on ' : ' ends on ').$end->format('j M Y'), 0, 160), 'type' => 'Other',
                    'priority' => $left <= 7 ? 'urgent' : 'medium', 'due_at' => today()->setTime(18, 0)]);
            }

            return $won;
        });
    }
}
